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

    /** @var string Only a teacher can grant another attempt. */
    public const TEACHER_DEPENDENT = 'teacher_dependent';

    /** @var string No attempt left and no reopening. */
    public const EXHAUSTED = 'exhausted';

    /** @var string The module's rules are not known. */
    public const UNKNOWN = 'unknown';

    /** @var registry|null Adapter registry (lazy). */
    private static ?registry $registry = null;

    /** @var array<int, recovery_provider|false> Provider cache per cmid. */
    private static array $providers = [];

    /**
     * Recovery provider of an activity, if its adapter implements one.
     *
     * @param int $cmid Course module id.
     * @return recovery_provider|null
     */
    public static function provider_for_cmid(int $cmid): ?recovery_provider {
        if (!array_key_exists($cmid, self::$providers)) {
            self::$registry = self::$registry ?? new registry();
            $adapter = self::$registry->get_for_cmid($cmid);
            self::$providers[$cmid] = $adapter instanceof recovery_provider ? $adapter : false;
        }
        return self::$providers[$cmid] ?: null;
    }

    /**
     * Resolve providers by module name for many activities at once (no per-activity DB lookups).
     *
     * @param string[] $modnames cmid => module name.
     * @return void
     */
    public static function prime(array $modnames): void {
        self::$registry = self::$registry ?? new registry();
        foreach ($modnames as $cmid => $modname) {
            if (array_key_exists((int) $cmid, self::$providers)) {
                continue;
            }
            $adapter = self::$registry->get_for_component('mod_' . $modname);
            self::$providers[(int) $cmid] = $adapter instanceof recovery_provider ? $adapter : false;
        }
    }

    /**
     * Reset caches (tests).
     */
    public static function reset_caches(): void {
        self::$registry = null;
        self::$providers = [];
    }

    /**
     * Assess recovery of one activity.
     *
     * @param int $cmid Course module id.
     * @param array $meta State meta (simulation_state_model::meta()).
     * @param int|null $completionstate Completion state (null without tracking).
     * @param float|null $grade Grade percentage.
     * @param learner_context $context Learner context.
     * @return array{status: string, attempts_used: ?int, attempts_allowed: ?int, reopen: ?string, source: ?string}
     */
    public static function assess(int $cmid, array $meta, ?int $completionstate, ?float $grade, learner_context $context): array {
        $result = ['status' => self::UNKNOWN, 'attempts_used' => null, 'attempts_allowed' => null, 'reopen' => null,
            'source' => null];
        if (empty($meta['grade_enabled']) && empty($meta['requires_pass'])) {
            $result['status'] = ($completionstate !== null && $completionstate > 0) ? self::NOT_NEEDED : self::NOT_APPLICABLE;
            return $result;
        }
        $passed = $completionstate === 2 || (!empty($meta['has_pass_grade']) && $grade !== null
            && $grade >= (float) $meta['gradepass_pct']);
        if ($passed || (empty($meta['has_pass_grade']) && $completionstate !== null && $completionstate > 0)) {
            $result['status'] = self::NOT_NEEDED;
            return $result;
        }
        $failed = $completionstate === 3 || ($grade !== null && !empty($meta['has_pass_grade']));
        $provider = self::provider_for_cmid($cmid);
        if ($provider === null) {
            $result['status'] = $failed ? self::UNKNOWN : self::POSSIBLE;
            return $result;
        }
        $policy = $provider->get_recovery_policy($cmid);
        $allowed = $policy['attempts_allowed'];
        $used = $context->get_attempts_used($cmid);
        $result = array_merge($result, ['attempts_used' => $used, 'attempts_allowed' => $allowed,
            'reopen' => $policy['reopen'], 'source' => get_class($provider)]);
        if ($allowed === null) {
            $result['status'] = self::UNKNOWN;
        } else if ($allowed === 0) {
            $result['status'] = self::POSSIBLE;
        } else if ($used === null) {
            // Not attempted yet counts as possible; a failed state without attempt data stays open.
            $result['status'] = $failed ? self::UNKNOWN : self::POSSIBLE;
        } else if ($used < $allowed) {
            $result['status'] = self::POSSIBLE;
        } else if ($policy['reopen'] === recovery_provider::REOPEN_MANUAL) {
            $result['status'] = self::TEACHER_DEPENDENT;
        } else {
            $result['status'] = self::EXHAUSTED;
        }
        return $result;
    }
}
