<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Contract for adapters that know the retry rules of their module.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

/**
 * Retry rules and, for a real learner, the state of the attempts (question 4b, #61, #70).
 *
 * One call answers for many activities of one module type with a fixed number of queries. Facts
 * that the module does not define are null: the engine then reports "unknown", never a finality.
 */
interface recovery_provider {
    /** @var string The module itself allows the next attempt. */
    public const REOPEN_AUTOMATIC = 'automatic';

    /** @var string A teacher must reopen or grant another attempt. */
    public const REOPEN_MANUAL = 'manual';

    /** @var string No further attempt once the allowed attempts are used. */
    public const REOPEN_NONE = 'none';

    /**
     * Retry facts per activity.
     *
     * Without a user the structural policy of the activity is described: no overrides, no time
     * window, no attempts. With a user, overrides for the user and the user's groups apply.
     *
     * @param int[] $cmids Course module ids of this module type, all in one course.
     * @param int|null $userid Learner, null for the structural policy.
     * @param int $now Time base for windows.
     * @return array[] cmid => recovery_facts::make() array. Unknown activities are omitted.
     */
    public function get_recovery_facts(array $cmids, ?int $userid, int $now): array;
}
