<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Learning needs from the learner's own answers in quizzes, e.g. STACK questions (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner\signals;

use local_coursectrl\local\contract\learner_signal_provider;

/**
 * Answers in the last finished attempt of every quiz of the course, grouped by the tags of the questions.
 * A topic becomes a need when the share of points is low even at the upper end of the uncertainty
 * (Wilson interval, 90 %). Activities with the same tag are suggested.
 *
 * Only what the learner can see at this moment counts: finished attempts, whose review shows whether the
 * answers are right, in quizzes whose grade is not hidden. Answers not yet graded are left out, clicks
 * and time spent are not used.
 */
final class question_signals implements learner_signal_provider {
    /** @var float Share of points from which a topic is regarded as mastered. */
    public const ENOUGH = 0.6;

    /** @var int Fewer answers say nothing about a topic. */
    public const MIN_ANSWERS = 3;

    /** @var int From this number on the need counts as certain. */
    public const CERTAIN_ANSWERS = 8;

    /** @var float Quantile for the 90 % interval. */
    private const Z = 1.645;

    /**
     * Whether tags are enabled and quizzes are there.
     *
     * @return bool
     */
    public static function is_available(): bool {
        global $CFG;
        return !empty($CFG->usetags) && \core_component::get_component_directory('mod_quiz') !== null;
    }

    /**
     * Need signals.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities the learner can see.
     * @param int $now Time base.
     * @return array[]
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array {
        $activities = topic_map::activities($cmids);
        $attempts = $activities ? $this->attempts($courseid, $userid, $cmids, $now) : [];
        if (!$attempts) {
            return [];
        }
        $answers = $this->answers(array_keys($attempts));
        $topics = topic_map::questions(array_values(array_unique(array_column($answers, 'questionid'))));
        $results = [];
        foreach ($answers as $answer) {
            foreach ($topics[(int) $answer->questionid] ?? [] as $key => $name) {
                if (isset($activities[$key])) {
                    $results[$key]['name'] = $name;
                    $results[$key]['fractions'][] = max(0.0, min(1.0, (float) $answer->fraction));
                    $results[$key]['sources'][$attempts[(int) $answer->questionusageid]] = true;
                }
            }
        }
        $signals = [];
        foreach ($results as $key => $result) {
            $count = count($result['fractions']);
            $share = array_sum($result['fractions']) / $count;
            if ($count < self::MIN_ANSWERS || self::upper($share, $count) >= self::ENOUGH) {
                continue;
            }
            foreach ($activities[$key] as $cmid) {
                // The quiz the answers come from is a matter of "try again", not of practising.
                if (!isset($result['sources'][$cmid])) {
                    $signals[] = ['cmid' => $cmid, 'type' => self::TYPE_NEED, 'label' => $result['name'], 'value' => 1 - $share,
                        'confidence' => $count >= self::CERTAIN_ANSWERS ? 'high' : 'low'];
                }
            }
        }
        return $signals;
    }

    /**
     * Upper end of the Wilson interval for a share.
     *
     * @param float $share Share of points, 0 to 1.
     * @param int $count Number of answers.
     * @return float
     */
    public static function upper(float $share, int $count): float {
        $z = self::Z * self::Z / $count;
        return ($share + $z / 2 + self::Z * sqrt($share * (1 - $share) / $count + $z / (4 * $count))) / (1 + $z);
    }

    /**
     * Last finished attempt of each quiz, when its review shows the learner what was right.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities the learner can see.
     * @param int $now Time base.
     * @return int[] Question usage => cmid of the quiz.
     */
    private function attempts(int $courseid, int $userid, array $cmids, int $now): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/gradelib.php');
        $rows = $DB->get_records_sql(
            "SELECT a.*, cm.id AS cmid
               FROM {quiz_attempts} a
               JOIN {quiz} q ON q.id = a.quiz
               JOIN {course_modules} cm ON cm.instance = q.id AND cm.course = q.course
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
              WHERE q.course = :courseid AND a.userid = :userid AND a.preview = 0 AND a.state = :finished
           ORDER BY a.timefinish, a.id",
            ['courseid' => $courseid, 'userid' => $userid, 'finished' => \mod_quiz\quiz_attempt::FINISHED]
        );
        $last = [];
        foreach ($rows as $row) {
            if (in_array((int) $row->cmid, $cmids, true)) {
                $last[(int) $row->quiz] = $row;
            }
        }
        $usages = [];
        foreach ($last as $quizid => $attempt) {
            $quiz = quiz_update_effective_access($DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST), $userid);
            $options = \mod_quiz\question\display_options::make_from_quiz($quiz, quiz_attempt_state($quiz, $attempt));
            $item = \grade_item::fetch(['itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quizid,
                'itemnumber' => 0, 'courseid' => $courseid]);
            $grade = $item ? $item->get_grade($userid, false) : null;
            $hidden = $item && ($item->is_hidden() || ($grade && $grade->is_hidden()));
            if ($options->attempt && $options->correctness && !$hidden) {
                $usages[(int) $attempt->uniqueid] = (int) $attempt->cmid;
            }
        }
        return $usages;
    }

    /**
     * Graded answers of attempts.
     *
     * @param int[] $usages Question usages.
     * @return \stdClass[] questionusageid, questionid, fraction.
     */
    private function answers(array $usages): array {
        global $CFG;
        require_once($CFG->libdir . '/questionlib.php');
        $steps = (new \question_engine_data_mapper())->load_questions_usages_latest_steps(new \qubaid_list($usages));
        return array_filter($steps, fn ($step) => $step->fraction !== null && (float) $step->maxmark > 0
            && \question_state::get($step->state)->is_graded());
    }
}
