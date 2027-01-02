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
use local_coursectrl\local\contract\recovery_facts;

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
        // Everything below is read once for all quizzes: more quizzes cost no further queries.
        $quizids = array_keys($last);
        $quizzes = $quizids ? $DB->get_records_list('quiz', 'id', $quizids) : [];
        $overrides = recovery_facts::overrides('quiz_overrides', 'quiz', $quizids, $courseid, $userid);
        $hidden = $this->hidden_grades($courseid, $userid, $quizids);
        $usages = [];
        foreach ($last as $quizid => $attempt) {
            $quiz = $quizzes[$quizid];
            // The review depends on whether the quiz is closed for this learner, as in quiz_update_effective_access().
            $quiz->timeclose = recovery_facts::effective($overrides[$quizid] ?? [], 'timeclose', (int) $quiz->timeclose);
            $options = \mod_quiz\question\display_options::make_from_quiz($quiz, quiz_attempt_state($quiz, $attempt));
            if ($options->attempt && $options->correctness && !isset($hidden[$quizid])) {
                $usages[(int) $attempt->uniqueid] = (int) $attempt->cmid;
            }
        }
        return $usages;
    }

    /**
     * Quizzes whose grade is hidden from the learner, for everyone or for this learner only.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $quizids Quizzes.
     * @return true[] Quiz id => true.
     */
    private function hidden_grades(int $courseid, int $userid, array $quizids): array {
        global $DB;
        $items = $quizids ? \grade_item::fetch_all(['itemtype' => 'mod', 'itemmodule' => 'quiz', 'itemnumber' => 0,
            'courseid' => $courseid]) : [];
        $items = array_filter($items ?: [], fn ($item) => in_array((int) $item->iteminstance, $quizids, true));
        if (!$items) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($items), SQL_PARAMS_NAMED);
        $grades = $DB->get_records_select(
            'grade_grades',
            "userid = :userid AND itemid $insql",
            $params + ['userid' => $userid],
            '',
            'itemid, hidden'
        );
        $hidden = [];
        foreach ($items as $id => $item) {
            // As grade_grade::is_hidden(): 1 = hidden, a time = hidden until then.
            $own = (int) ($grades[$id]->hidden ?? 0);
            if ($item->is_hidden() || $own === 1 || $own > time()) {
                $hidden[(int) $item->iteminstance] = true;
            }
        }
        return $hidden;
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
