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
 * Event observers.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl;

use local_coursectrl\local\reminder\calendar_feed;
use local_coursectrl\local\reminder\reminders;

/**
 * Keeps reminders in step with the course (issue #60). Only marks or deletes rows; the
 * work is done by the scheduled task.
 */
class observer {
    /**
     * Dates of a course may have changed.
     *
     * @param \core\event\base $event Event.
     */
    public static function dates_changed(\core\event\base $event): void {
        if ((int) $event->courseid > 1) {
            reminders::recheck_course((int) $event->courseid);
        }
    }

    /**
     * The learner is no longer enrolled: nothing is kept.
     *
     * @param \core\event\user_enrolment_deleted $event Event.
     */
    public static function unenrolled(\core\event\user_enrolment_deleted $event): void {
        global $DB;
        if (!empty($event->other['userenrolment']['lastenrol'])) {
            $where = ['userid' => (int) $event->relateduserid, 'courseid' => (int) $event->courseid];
            foreach ([reminders::TABLE, calendar_feed::TABLE, calendar_feed::ITEMS] as $table) {
                $DB->delete_records($table, $where);
            }
            unset_user_preference(local\learner\course_choices::PREFIX . $where['courseid'], $where['userid']);
        }
    }

    /**
     * A course is deleted.
     *
     * @param \core\event\course_deleted $event Event.
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        foreach ([reminders::TABLE, calendar_feed::TABLE, calendar_feed::ITEMS] as $table) {
            $DB->delete_records($table, ['courseid' => (int) $event->objectid]);
        }
        $DB->delete_records('user_preferences', ['name' => local\learner\course_choices::PREFIX . (int) $event->objectid]);
        // Nobody can open the history, findings and texts of a deleted course any more, and they name people.
        $batches = 'batchid IN (SELECT id FROM {local_coursectrl_batch} WHERE courseid = ?)';
        foreach (['local_coursectrl_snapshot', 'local_coursectrl_batch_item'] as $table) {
            $DB->delete_records_select($table, $batches, [(int) $event->objectid]);
        }
        foreach (['local_coursectrl_batch', 'local_coursectrl_text_hit', 'local_coursectrl_risk'] as $table) {
            $DB->delete_records($table, ['courseid' => (int) $event->objectid]);
        }
    }
}
