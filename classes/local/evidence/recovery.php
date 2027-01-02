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

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\contract\recovery_facts;
use local_coursectrl\local\contract\recovery_provider;
use local_coursectrl\manager\registry;

/**
 * Question 4b of the evidence graph: can an open activity still be completed or improved?
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class recovery {
    /** @var string Nothing to recover: no grade or pass requirement. */
    public const NOT_APPLICABLE = 'not_applicable';

    /** @var string Already passed or completed without pass requirement. */
    public const NOT_NEEDED = 'not_needed';

    /** @var string The learner can (re)try. */
    public const POSSIBLE = 'possible';

    /** @var string The learner can try again, but not before a known time. */
    public const POSSIBLE_LATER = 'possible_later';

    /** @var string Only a teacher can grant another attempt. */
    public const TEACHER_DEPENDENT = 'teacher_dependent';

    /** @var string No attempt left and no reopening. */
    public const EXHAUSTED = 'exhausted';

    /** @var string The module's rules are not known. */
    public const UNKNOWN = 'unknown';

    /**
     * Providers of module types; types without one are missing.
     *
     * @param string[] $modnames Module names.
     * @return recovery_provider[] Module name => provider.
     */
    public static function providers(array $modnames): array {
        $registry = new registry();
        $providers = [];
        foreach (array_unique($modnames) as $modname) {
            $adapter = $registry->get_for_component('mod_' . $modname);
            if ($adapter instanceof recovery_provider) {
                $providers[$modname] = $adapter;
            }
        }
        return $providers;
    }

    /**
     * Assess recovery of one activity.
     *
     * Order: nothing to recover, hidden result, locked grade, no provider, closed window, running attempt, no rule known,
     * grade that later attempts cannot change, attempts used up, reopening by a teacher, waiting time.
     *
     * @param array $meta State meta (simulation_state_model::meta()).
     * @param int|null $completionstate Completion state (null without tracking).
     * @param float|null $grade Grade percentage.
     * @param bool $hidden Whether the grade is hidden from the learner.
     * @param bool|null $gradepassed Whether the grade reaches the pass grade (null: no grade or pass grade).
     * @param array|null $facts Facts of the provider (recovery_facts::make()), null without provider.
     * @param string|null $source Class of the provider.
     * @param bool $locked Whether the visible grade is locked in the gradebook.
     * @return array status, attempts_used, attempts_allowed, reopen, grade_method, opens, open_task, source
     */
    public static function assess(
        array $meta,
        ?int $completionstate,
        ?float $grade,
        bool $hidden,
        ?bool $gradepassed,
        ?array $facts,
        ?string $source,
        bool $locked = false
    ): array {
        $result = ['status' => self::UNKNOWN, 'attempts_used' => null, 'attempts_allowed' => null, 'reopen' => null,
            'grade_method' => null, 'opens' => null, 'open_task' => !empty($facts['open_task']), 'source' => null];
        if (empty($meta['grade_enabled']) && empty($meta['requires_pass'])) {
            $result['status'] = ($completionstate !== null && $completionstate > 0) ? self::NOT_NEEDED : self::NOT_APPLICABLE;
            return $result;
        }
        $passed = $completionstate === 2 || $gradepassed === true;
        if ($passed || (empty($meta['has_pass_grade']) && $completionstate !== null && $completionstate > 0)) {
            $result['status'] = self::NOT_NEEDED;
            return $result;
        }
        if ($hidden) {
            // Attempts or a reopened submission would tell something about the hidden result (#47).
            return $result;
        }
        $failed = $completionstate === 3 || ($grade !== null && !empty($meta['has_pass_grade']));
        if ($locked && ($failed || !empty($meta['requires_pass']))) {
            // The gradebook refuses a new grade until a teacher unlocks it.
            $result['status'] = self::TEACHER_DEPENDENT;
            return $result;
        }
        if ($facts === null) {
            $result['status'] = $failed ? self::UNKNOWN : self::POSSIBLE;
            return $result;
        }
        $allowed = $facts['attempts_allowed'];
        $used = $facts['attempts_used'];
        $result = array_merge($result, ['attempts_used' => $used, 'attempts_allowed' => $allowed,
            'reopen' => $facts['reopen'], 'grade_method' => $facts['grade_method'], 'source' => $source]);
        $usedup = $used !== null && $allowed !== null && $allowed > 0 && $used >= $allowed;
        if ($facts['window'] === recovery_facts::WINDOW_CLOSED) {
            $result['status'] = self::TEACHER_DEPENDENT;
        } else if ($facts['can_continue']) {
            $result['status'] = $facts['window'] === recovery_facts::WINDOW_LATER ? self::POSSIBLE_LATER : self::POSSIBLE;
        } else if ($allowed === null) {
            $result['status'] = self::UNKNOWN;
        } else if ($failed && $facts['grade_method'] === 'first' && (int) $used > 0) {
            // Only the first attempt counts, and it is made.
            $result['status'] = self::EXHAUSTED;
        } else if ($usedup) {
            $result['status'] = $facts['reopen'] === recovery_provider::REOPEN_MANUAL ? self::TEACHER_DEPENDENT
                : ($facts['final_when_used'] ? self::EXHAUSTED : self::UNKNOWN);
        } else if ($failed && $facts['reopen'] === recovery_provider::REOPEN_MANUAL) {
            $result['status'] = self::TEACHER_DEPENDENT;
        } else if ($failed && $used === null && $allowed > 0) {
            $result['status'] = self::UNKNOWN;
        } else {
            $result['status'] = $facts['window'] === recovery_facts::WINDOW_LATER ? self::POSSIBLE_LATER : self::POSSIBLE;
        }
        if ($result['status'] === self::POSSIBLE_LATER) {
            $result['opens'] = $facts['opens'];
        }
        return $result;
    }
}
