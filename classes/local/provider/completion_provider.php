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
 * Read-only source of one learner's completion.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\provider;

/**
 * Completion recorded by core for one learner (#46, #51). Never computed or updated here.
 */
interface completion_provider {
    /** @var string The course is completed. */
    public const COURSE_COMPLETE = 'complete';

    /** @var string The course is tracked and not completed. */
    public const COURSE_INCOMPLETE = 'incomplete';

    /** @var string Completion is not tracked, or no criteria are configured. */
    public const COURSE_UNTRACKED = 'untracked';

    /**
     * Activity completion states (core COMPLETION_* values) of activities with tracking.
     *
     * @param int $courseid Course id.
     * @param int $userid Learner.
     * @return int[] Course module id => state.
     */
    public function get_activity_states(int $courseid, int $userid): array;

    /**
     * Whether core records the course as completed.
     *
     * @param int $courseid Course id.
     * @param int $userid Learner.
     * @return string One of the COURSE_* constants.
     */
    public function get_course_state(int $courseid, int $userid): string;
}
