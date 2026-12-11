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

namespace local_coursectrl\local\simulation;

/**
 * Versioned state model for one simulated activity: completion, pass and grade.
 *
 * This class is the single rule implementation for the simulation form (issue #68). The AMD
 * module local_coursectrl/simulation_state implements exactly the same contract; both are
 * verified against tests/fixtures/simulation_state_vectors.json.
 *
 * State per activity:
 *   completed (bool)   Simulated activity completion.
 *   passed (bool)      Simulated pass status; only meaningful with a pass grade.
 *   grade (float|null) Grade in percent 0..100. null means "no grade yet", which is not 0.
 *
 * Two operations with different authority:
 *   apply_action() - client side, one deliberate user action. The action always takes effect;
 *                    linked fields follow and every follow-up change is returned with a rule
 *                    code so the UI can show it.
 *   normalise()    - server side, the final submitted state, order unknown. Idempotent. A
 *                    contradiction cannot be resolved by "last action", so it is resolved by a
 *                    fixed priority (explicit checkboxes before the grade, the less advanced
 *                    completion state on checkbox conflicts) and reported as a conflict. It
 *                    never re-enables a checkbox the user left unchecked.
 *
 * Meta per activity:
 *   completion_enabled (bool) Completion tracking is configured.
 *   grade_enabled (bool)      A grade item with a positive maximum exists.
 *   has_pass_grade (bool)     The grade item has a pass grade.
 *   gradepass_pct (float)     Pass grade in percent of the maximum grade.
 *   requires_pass (bool)      Completion requires a passing grade (completionpassgrade).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class simulation_state_model {
    /** @var int Contract version shared with the AMD module and the scenario format. */
    public const VERSION = 2;

    /** @var string Rule: a pass grade was set because the activity was marked as passed. */
    public const RULE_PASS_SETS_GRADE = 'pass_sets_grade';

    /** @var string Rule: the grade was removed because the activity was marked as not passed. */
    public const RULE_UNPASS_CLEARS_GRADE = 'unpass_clears_grade';

    /** @var string Rule: the grade decides the pass status. */
    public const RULE_GRADE_SETS_PASS = 'grade_sets_pass';

    /** @var string Rule: completion requires a pass, so it followed the pass status. */
    public const RULE_COMPLETION_FOLLOWS_PASS = 'completion_follows_pass';

    /** @var string Rule: completion requires a pass, so marking it complete marked it passed. */
    public const RULE_COMPLETION_IMPLIES_PASS = 'completion_implies_pass';

    /** @var string Conflict: passed, but the grade is below the pass grade. */
    public const CONFLICT_PASSED_GRADE_BELOW = 'passed_grade_below_threshold';

    /** @var string Conflict: passed, but no grade given. */
    public const CONFLICT_PASSED_WITHOUT_GRADE = 'passed_without_grade';

    /** @var string Conflict: not passed, but the grade reaches the pass grade. */
    public const CONFLICT_UNPASSED_GRADE_ABOVE = 'unpassed_grade_above_threshold';

    /** @var string Conflict: completion requires a pass, but the activity is not passed. */
    public const CONFLICT_COMPLETION_REQUIRES_PASS = 'completion_requires_pass';

    /** @var string Conflict: a value was given for a field that is not configured. */
    public const CONFLICT_FIELD_NOT_CONFIGURED = 'field_not_configured';

    /**
     * Default state: nothing done, no grade.
     *
     * @return array{completed: bool, passed: bool, grade: float|null}
     */
    public static function empty_state(): array {
        return ['completed' => false, 'passed' => false, 'grade' => null];
    }

    /**
     * Fill missing meta keys with safe defaults.
     *
     * @param array $meta Raw meta.
     * @return array Complete meta.
     */
    public static function meta(array $meta): array {
        $haspass = !empty($meta['has_pass_grade']) && (float) ($meta['gradepass_pct'] ?? 0) > 0.0;
        return [
            'completion_enabled' => !empty($meta['completion_enabled']),
            'grade_enabled' => !empty($meta['grade_enabled']),
            'has_pass_grade' => $haspass,
            'gradepass_pct' => $haspass ? round((float) $meta['gradepass_pct'], 1) : 0.0,
            'requires_pass' => $haspass && !empty($meta['completion_enabled']) && !empty($meta['requires_pass']),
        ];
    }

    /**
     * Parse a raw grade input.
     *
     * Accepts "", "0", "0.0", "12.5" and "12,5". Empty means no grade (null), never 0.
     * Values outside 0..100 are clamped and reported; anything else is invalid.
     *
     * @param mixed $raw Raw input.
     * @return array{valid: bool, value: float|null, clamped: bool}
     */
    public static function parse_grade($raw): array {
        if ($raw === null) {
            return ['valid' => true, 'value' => null, 'clamped' => false];
        }
        if (is_int($raw) || is_float($raw)) {
            $str = (string) $raw;
        } else if (is_string($raw)) {
            $str = str_replace(',', '.', trim($raw));
        } else {
            return ['valid' => false, 'value' => null, 'clamped' => false];
        }
        if ($str === '') {
            return ['valid' => true, 'value' => null, 'clamped' => false];
        }
        if (!preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)$/', $str)) {
            return ['valid' => false, 'value' => null, 'clamped' => false];
        }
        $value = (float) $str;
        if (!is_finite($value)) {
            return ['valid' => false, 'value' => null, 'clamped' => false];
        }
        $clampedvalue = max(0.0, min(100.0, $value));
        return [
            'valid' => true,
            'value' => round($clampedvalue, 1),
            'clamped' => $clampedvalue !== $value,
        ];
    }

    /**
     * Apply one deliberate user action and derive the linked fields.
     *
     * @param array $state Current state.
     * @param string $field 'completed', 'passed' or 'grade'.
     * @param mixed $value New value: bool for the checkboxes, float|null for the grade.
     * @param array $meta Activity meta.
     * @return array{state: array, changes: array[]} New state and rule-driven follow-up changes.
     */
    public static function apply_action(array $state, string $field, $value, array $meta): array {
        $meta = self::meta($meta);
        $state = self::coerce($state);
        $changes = [];
        $pass = $meta['gradepass_pct'];

        if ($field === 'grade') {
            if (!$meta['grade_enabled']) {
                return ['state' => $state, 'changes' => []];
            }
            $state['grade'] = $value === null ? null : round(max(0.0, min(100.0, (float) $value)), 1);
            if ($meta['has_pass_grade']) {
                $newpassed = $state['grade'] !== null && $state['grade'] >= $pass;
                self::set($state, $changes, 'passed', $newpassed, self::RULE_GRADE_SETS_PASS);
                if ($meta['requires_pass'] && !$newpassed) {
                    self::set($state, $changes, 'completed', false, self::RULE_COMPLETION_FOLLOWS_PASS);
                }
            }
        } else if ($field === 'passed') {
            if (!$meta['has_pass_grade']) {
                return ['state' => $state, 'changes' => []];
            }
            $state['passed'] = (bool) $value;
            self::follow_pass($state, $changes, $meta);
        } else if ($field === 'completed') {
            if (!$meta['completion_enabled']) {
                return ['state' => $state, 'changes' => []];
            }
            $state['completed'] = (bool) $value;
            // Passed without completion stays possible: completion may need further criteria.
            if ($meta['requires_pass'] && $state['completed'] && !$state['passed']) {
                self::set($state, $changes, 'passed', true, self::RULE_COMPLETION_IMPLIES_PASS);
                self::follow_pass($state, $changes, $meta, false);
            }
        }
        return ['state' => $state, 'changes' => $changes];
    }

    /**
     * Normalise a final submitted state (server authority, idempotent).
     *
     * @param array $state Submitted state.
     * @param array $meta Activity meta.
     * @return array{state: array, conflicts: array[]} Consistent state and the resolved conflicts.
     */
    public static function normalise(array $state, array $meta): array {
        $meta = self::meta($meta);
        $state = self::coerce($state);
        $conflicts = [];
        $pass = $meta['gradepass_pct'];

        if (!$meta['completion_enabled'] && $state['completed']) {
            self::set($state, $conflicts, 'completed', false, self::CONFLICT_FIELD_NOT_CONFIGURED);
        }
        if (!$meta['has_pass_grade'] && $state['passed']) {
            self::set($state, $conflicts, 'passed', false, self::CONFLICT_FIELD_NOT_CONFIGURED);
        }
        if (!$meta['grade_enabled'] && $state['grade'] !== null) {
            self::set($state, $conflicts, 'grade', null, self::CONFLICT_FIELD_NOT_CONFIGURED);
        }
        if ($meta['requires_pass'] && $state['completed'] && !$state['passed']) {
            // Checkbox against checkbox: keep the less advanced state, never invent a pass.
            self::set($state, $conflicts, 'completed', false, self::CONFLICT_COMPLETION_REQUIRES_PASS);
        }
        if ($meta['has_pass_grade'] && $meta['grade_enabled']) {
            if ($state['passed'] && $state['grade'] === null) {
                self::set($state, $conflicts, 'grade', $pass, self::CONFLICT_PASSED_WITHOUT_GRADE);
            } else if ($state['passed'] && $state['grade'] < $pass) {
                self::set($state, $conflicts, 'grade', $pass, self::CONFLICT_PASSED_GRADE_BELOW);
            } else if (!$state['passed'] && $state['grade'] !== null && $state['grade'] >= $pass) {
                self::set($state, $conflicts, 'grade', null, self::CONFLICT_UNPASSED_GRADE_ABOVE);
            }
        }
        return ['state' => $state, 'conflicts' => $conflicts];
    }

    /**
     * Map a normalised state to a Moodle completion state for the rule engine.
     *
     * 0 incomplete, 1 complete, 2 complete and passed, 3 complete and failed (graded below pass).
     *
     * @param array $state Normalised state.
     * @param array $meta Activity meta.
     * @return int|null Completion state, or null when completion is not tracked.
     */
    public static function completion_state(array $state, array $meta): ?int {
        $meta = self::meta($meta);
        $state = self::coerce($state);
        if (!$meta['completion_enabled']) {
            return null;
        }
        if (!$state['completed']) {
            return 0;
        }
        if (!$meta['has_pass_grade']) {
            return 1;
        }
        if ($state['passed']) {
            return 2;
        }
        return $state['grade'] !== null ? 3 : 1;
    }

    /**
     * Bring a state into canonical types.
     *
     * @param array $state Raw state.
     * @return array{completed: bool, passed: bool, grade: float|null}
     */
    public static function coerce(array $state): array {
        $grade = $state['grade'] ?? null;
        return [
            'completed' => !empty($state['completed']),
            'passed' => !empty($state['passed']),
            'grade' => $grade === null ? null : round(max(0.0, min(100.0, (float) $grade)), 1),
        ];
    }

    /**
     * Let completion and grade follow a changed pass status.
     *
     * @param array $state State, modified in place.
     * @param array $changes Change list, modified in place.
     * @param array $meta Normalised meta.
     * @param bool $completion Whether completion follows as well.
     */
    private static function follow_pass(array &$state, array &$changes, array $meta, bool $completion = true): void {
        $pass = $meta['gradepass_pct'];
        if ($state['passed']) {
            if ($meta['grade_enabled'] && ($state['grade'] === null || $state['grade'] < $pass)) {
                self::set($state, $changes, 'grade', $pass, self::RULE_PASS_SETS_GRADE);
            }
        } else {
            if ($state['grade'] !== null && $state['grade'] >= $pass) {
                self::set($state, $changes, 'grade', null, self::RULE_UNPASS_CLEARS_GRADE);
            }
            if ($completion && $meta['requires_pass'] && $state['completed']) {
                self::set($state, $changes, 'completed', false, self::RULE_COMPLETION_FOLLOWS_PASS);
            }
        }
    }

    /**
     * Set a field and record the change when the value actually differs.
     *
     * @param array $state State, modified in place.
     * @param array $log Change or conflict list, modified in place.
     * @param string $field Field name.
     * @param mixed $value New value.
     * @param string $rule Rule or conflict code.
     */
    private static function set(array &$state, array &$log, string $field, $value, string $rule): void {
        if ($state[$field] === $value) {
            return;
        }
        $log[] = ['field' => $field, 'from' => $state[$field], 'to' => $value, 'rule' => $rule];
        $state[$field] = $value;
    }
}
