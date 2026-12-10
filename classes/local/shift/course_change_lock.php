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

namespace local_coursectrl\local\shift;

/**
 * One date change per course at a time: batch execution and rollback (Local #41).
 *
 * Both batch_manager::execute() and rollback_manager::rollback_batch() hold this lock for
 * the whole check-and-write sequence, so a rollback's conflict check cannot be overtaken by
 * a second rollback or a new batch on the same course. It is not waited for: a busy course
 * is reported at once and the user retries.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_change_lock {
    /** Lock type (factory name). */
    public const TYPE = 'local_coursectrl_coursechange';

    /**
     * Try to get the lock of a course.
     *
     * @param int $courseid Course id.
     * @param int $timeout Seconds to wait (0 = do not wait).
     * @return \core\lock\lock|null The lock, or null while another change runs.
     */
    public static function acquire(int $courseid, int $timeout = 0): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory(self::TYPE);
        $lock = $factory->get_lock(self::resource($courseid), $timeout);
        return $lock ?: null;
    }

    /**
     * Resource key of a course.
     *
     * @param int $courseid Course id.
     * @return string
     */
    public static function resource(int $courseid): string {
        return 'course_' . $courseid;
    }
}
