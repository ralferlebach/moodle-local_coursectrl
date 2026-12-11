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

namespace local_coursectrl\local\contract;

/**
 * Optional adapter capability: retry and resubmission rules of an activity (issue #70).
 *
 * coursectrlmod_* adapters implement this when their module has attempts, reopening or a
 * grade method. Modules without an implementation are reported as "unknown", never as
 * "finally failed".
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface recovery_provider {
    /** @var string Learners can retry on their own. */
    public const REOPEN_AUTOMATIC = 'automatic';

    /** @var string A teacher must reopen or grant another attempt. */
    public const REOPEN_MANUAL = 'manual';

    /** @var string No further attempt once the allowed attempts are used. */
    public const REOPEN_NONE = 'none';

    /**
     * Structural retry policy of an activity (no user data).
     *
     * @param int $cmid Course module id.
     * @return array{attempts_allowed: ?int, reopen: string, grade_method: ?string}
     *         attempts_allowed: 0 = unlimited, null = unknown.
     */
    public function get_recovery_policy(int $cmid): array;

    /**
     * Attempts a user has used so far.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return int|null Null when it cannot be determined.
     */
    public function count_attempts(int $cmid, int $userid): ?int;
}
