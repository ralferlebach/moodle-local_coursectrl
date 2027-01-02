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
 * Completion from completion_info.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\provider;

/**
 * Reads completion through core's completion API.
 */
final class core_completion_provider implements completion_provider {
    /**
     * Activity completion states of activities with tracking.
     *
     * @param int $courseid Course id.
     * @param int $userid Learner.
     * @return int[]
     */
    public function get_activity_states(int $courseid, int $userid): array {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $info = new \completion_info(get_course($courseid));
        $states = [];
        foreach (get_fast_modinfo($courseid, $userid)->get_cms() as $cm) {
            if ($info->is_enabled($cm) != COMPLETION_TRACKING_NONE) {
                $states[(int) $cm->id] = (int) $info->get_data($cm, true, $userid)->completionstate;
            }
        }
        return $states;
    }

    /**
     * Whether core records the course as completed (course_completions through the API).
     *
     * @param int $courseid Course id.
     * @param int $userid Learner.
     * @return string
     */
    public function get_course_state(int $courseid, int $userid): string {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');
        $info = new \completion_info(get_course($courseid));
        if (!$info->is_enabled() || !$info->has_criteria()) {
            return self::COURSE_UNTRACKED;
        }
        return $info->is_course_complete($userid) ? self::COURSE_COMPLETE : self::COURSE_INCOMPLETE;
    }
}
