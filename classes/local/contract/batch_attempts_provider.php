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
 * Optional batch counterpart of recovery_provider::count_attempts().
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

/**
 * Adapters that can count a user's attempts for many activities in one query.
 *
 * The real learner context uses it to read all attempts of one module type at once
 * instead of one query per activity.
 */
interface batch_attempts_provider {
    /**
     * Attempts a user has used, for several activities of this module type.
     *
     * @param int[] $cmids  Course module ids.
     * @param int   $userid User id.
     * @return array<int, int> cmid => attempts (activities without attempts map to 0).
     */
    public function count_attempts_batch(array $cmids, int $userid): array;
}
