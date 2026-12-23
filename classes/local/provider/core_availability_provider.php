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
 * Access from cm_info.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\provider;

/**
 * Reads access from core's course module information.
 */
final class core_availability_provider implements availability_provider {
    /**
     * Current access per activity.
     *
     * @param int $courseid Course id.
     * @param int $userid Learner.
     * @return array[]
     */
    public function get_access(int $courseid, int $userid): array {
        $access = [];
        foreach (get_fast_modinfo($courseid, $userid)->get_cms() as $cm) {
            $access[(int) $cm->id] = [
                'accessible' => (bool) $cm->uservisible,
                'visible_on_page' => (bool) $cm->is_visible_on_course_page(),
            ];
        }
        return $access;
    }
}
