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
 * Deprecated adapter for the old raw-parameter normaliser.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\simulation;

/**
 * Old entry point, kept for callers outside this plugin.
 *
 * It delegates to simulation_state_model::normalise(). The previous rules re-derived
 * "passed" and "completed" from a leftover grade, which re-checked boxes the user had just
 * cleared (issue #68). The model gives checkboxes priority and reports the grade instead.
 *
 * @deprecated since 1.3.0 (2026101800) - use simulation_state_model and simulation_scenario.
 * Removal is planned for 1.5.0.
 */
class simulation_state_normalizer {
    /**
     * Normalise completion, passed and grade arrays.
     *
     * @param array $rawcomplete Submitted sim_complete values by cmid (0 or 1).
     * @param array $rawpassed Submitted sim_passed values by cmid (0 or 1).
     * @param array $rawgrade Submitted sim_grade values by cmid (raw text or number).
     * @param array $cmmeta Per-CM meta: either the simulation_state_model meta or the old keys
     *                      completion_requires_pass, gradepass_pct, completion_enabled, has_pass_grade.
     * @param int[] $validcmids Whitelist of cmids belonging to the course.
     * @return array{completions: array, grades: array} Completion states (0-3) and grades.
     */
    public static function normalise(
        array $rawcomplete,
        array $rawpassed,
        array $rawgrade,
        array $cmmeta,
        array $validcmids
    ): array {
        $validset = array_flip(array_map('intval', $validcmids));
        $completions = [];
        $grades = [];
        $allkeys = array_unique(array_merge(array_keys($rawcomplete), array_keys($rawpassed), array_keys($rawgrade)));
        foreach ($allkeys as $key) {
            $cmid = (int) $key;
            if (!isset($validset[$cmid])) {
                continue;
            }
            $meta = self::meta($cmmeta[$cmid] ?? []);
            $parsed = simulation_state_model::parse_grade($rawgrade[$key] ?? null);
            $state = simulation_state_model::normalise([
                'completed' => !empty($rawcomplete[$key]),
                'passed' => !empty($rawpassed[$key]),
                'grade' => $parsed['valid'] ? $parsed['value'] : null,
            ], $meta)['state'];
            $completion = simulation_state_model::completion_state($state, $meta);
            if ($completion !== null) {
                $completions[$cmid] = $completion;
            }
            if ($state['grade'] !== null) {
                $grades[$cmid] = $state['grade'];
            }
        }
        return ['completions' => $completions, 'grades' => $grades];
    }

    /**
     * Accept both the new meta and the old key names.
     *
     * @param array $meta Meta.
     * @return array simulation_state_model meta.
     */
    private static function meta(array $meta): array {
        if (array_key_exists('requires_pass', $meta) || array_key_exists('grade_enabled', $meta)) {
            return simulation_state_model::meta($meta);
        }
        $haspass = !empty($meta['has_pass_grade']);
        return simulation_state_model::meta([
            'completion_enabled' => !empty($meta['completion_enabled']),
            'grade_enabled' => true,
            'has_pass_grade' => $haspass,
            'gradepass_pct' => (float) ($meta['gradepass_pct'] ?? 0.0),
            'requires_pass' => $haspass && !empty($meta['completion_requires_pass']),
        ]);
    }
}
