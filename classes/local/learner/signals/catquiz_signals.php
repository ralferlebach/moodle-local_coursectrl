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
 * Learning needs from adaptive tests of CATQuiz (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner\signals;

use local_coursectrl\local\contract\learner_signal_provider;

/**
 * Results per scale of the learner's last finished adaptive test in this course. A scale becomes a need
 * when the ability is below the threshold even one standard error higher; it counts as certain when that
 * also holds for 1.645 standard errors (90 %). Activities with a tag like the name of the scale are suggested.
 *
 * CATQuiz itself decides what is usable: results it marks as hidden, not reported or measured too
 * imprecisely are left out, as are results without a standard error.
 */
final class catquiz_signals implements learner_signal_provider {
    /** @var string[] Remarks of CATQuiz (scale_result::REASON_*) that do not speak against a result: not the main scale. */
    private const HARMLESS = ['', 'not_primary'];

    /** @var string Class of CATQuiz that stores results per scale; the plugin is optional. */
    private const REPOSITORY = '\\local_catquiz\\local\\result\\attemptscale_repository';

    /** @var float Standard errors for a certain need (90 %). */
    private const Z = 1.645;

    /**
     * Whether a CATQuiz with results per scale is installed.
     *
     * @return bool
     */
    public static function is_available(): bool {
        global $CFG;
        return !empty($CFG->usetags) && class_exists(self::REPOSITORY);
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
        global $DB;
        $activities = topic_map::activities($cmids);
        if (!$activities) {
            return [];
        }
        $attempts = $DB->get_records_select(
            'local_catquiz_attempts',
            'userid = :userid AND courseid = :courseid AND endtime > 0 AND endtime <= :now',
            ['userid' => $userid, 'courseid' => $courseid, 'now' => $now],
            'endtime, id',
            'id, scaleid, component, instanceid'
        );
        $visible = $this->visible_tests($courseid, $userid, $cmids);
        // The last test of every main scale; a later result of a scale replaces an earlier one.
        $last = [];
        foreach ($attempts as $attempt) {
            if (isset($visible[(int) $attempt->instanceid])) {
                $last[(int) $attempt->scaleid] = (int) $attempt->id;
            }
        }
        if (!$last) {
            return [];
        }
        // The rows of attemptscale_repository::get_for_attempt(), read once for all main scales.
        $results = [];
        foreach ($DB->get_records_list('local_catquiz_attemptscale', 'catattemptid', $last, 'catattemptid, id') as $row) {
            $results[(int) $row->catscaleid] = $row;
        }
        if (!$results) {
            return [];
        }
        $threshold = (float) get_config('local_coursectrl', 'catquizthreshold');
        $signals = [];
        foreach ($DB->get_records_list('local_catquiz_catscales', 'id', array_keys($results), '', 'id, name') as $scale) {
            $need = self::need($results[(int) $scale->id], $threshold);
            foreach ($need ? $activities[topic_map::key((string) $scale->name)] ?? [] : [] as $cmid) {
                $signals[] = ['cmid' => $cmid, 'type' => self::TYPE_NEED, 'label' => (string) $scale->name] + $need;
            }
        }
        return $signals;
    }

    /**
     * Need of one result, null when there is none or the result does not allow a statement.
     *
     * @param \stdClass $row Result: score, standarderror, validationstatus.
     * @param float $threshold Ability from which no need is seen.
     * @return array|null value, confidence.
     */
    public static function need(\stdClass $row, float $threshold): ?array {
        $error = (float) $row->standarderror;
        if (
            !is_numeric($row->score) || $error <= 0
            || array_diff(array_map('trim', explode(',', (string) $row->validationstatus)), self::HARMLESS)
            || (float) $row->score + $error >= $threshold
        ) {
            return null;
        }
        $distance = $threshold - (float) $row->score;
        // Probability that a question of the difficulty of the threshold is not solved (Rasch model).
        return ['value' => 1 / (1 + exp(-$distance)), 'confidence' => $distance > self::Z * $error ? 'high' : 'low'];
    }

    /**
     * Adaptive tests the learner can see in this course.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities the learner can see.
     * @return true[] Instance id => true.
     */
    private function visible_tests(int $courseid, int $userid, array $cmids): array {
        $tests = [];
        foreach (get_fast_modinfo($courseid, $userid)->get_instances_of('adaptivequiz') as $cm) {
            if (in_array((int) $cm->id, $cmids, true)) {
                $tests[(int) $cm->instance] = true;
            }
        }
        return $tests;
    }
}
