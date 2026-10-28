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
 * Course Control Hub adapter for mod_lesson.
 *
 * @package    coursectrlmod_lesson
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace coursectrlmod_lesson;

use local_coursectrl\local\contract\batch_attempts_provider;
use local_coursectrl\local\contract\abstract_activity_adapter;
use local_coursectrl\local\contract\recovery_provider;
use local_coursectrl\local\contract\check_helper;
use local_coursectrl\local\contract\shift_dates_executor;

/**
 * Activity adapter wrapping mod_lesson.
 */
class adapter extends abstract_activity_adapter implements batch_attempts_provider, recovery_provider {
    use shift_dates_executor;
    use check_helper;

    /**
     * Returns the frankenstyle component name of the wrapped module.
     *
     * @return string
     */
    public static function component(): string {
        return 'mod_lesson';
    }

    /**
     * Whether mod_lesson is installed and usable on this site.
     *
     * @return bool
     */
    public function is_available(): bool {
        $modules = \core_component::get_plugin_list('mod');
        return is_array($modules) && array_key_exists('lesson', $modules);
    }

    /**
     * Actions this adapter handles.
     *
     * @return string[]
     */
    public function get_supported_actions(): array {
        return ['shift_dates', 'unset_dates'];
    }

    /**
     * Field descriptors for bulk-editable lesson date fields.
     *
     * @return array
     */
    public function get_supported_fields(): array {
        return field_map::get_date_fields();
    }

    /**
     * Enumerate all lesson instances in a course.
     *
     * @param int   $courseid target course id.
     * @param array $filters  reserved for future use, currently ignored.
     * @return array keyed by cmid.
     */
    public function get_instances_for_course(int $courseid, array $filters = []): array {
        $result = [];
        $cms = get_coursemodules_in_course('lesson', $courseid);
        if (!is_array($cms)) {
            return $result;
        }
        foreach ($cms as $cm) {
            $result[(int)$cm->id] = [
                'cmid'       => (int)$cm->id,
                'instanceid' => (int)$cm->instance,
                'name'       => (string)$cm->name,
                'visible'    => (bool)$cm->visible,
                'sectionid'  => (int)$cm->section,
            ];
        }
        return $result;
    }

    /**
     * Return a normalised description of a single lesson course module.
     *
     * @param int $cmid course module id.
     * @return array
     */
    public function describe_instance(int $cmid): array {
        global $DB;
        $cm = get_coursemodule_from_id('lesson', $cmid, 0, false, MUST_EXIST);
        $lessonrecord = $DB->get_record(
            'lesson',
            ['id' => $cm->instance],
            'id, name, available, deadline',
            MUST_EXIST
        );
        return [
            'cmid'       => (int)$cmid,
            'component'  => 'mod_lesson',
            'instanceid' => (int)$cm->instance,
            'name'       => (string)$lessonrecord->name,
            'visible'    => (bool)$cm->visible,
            'dates'      => $this->read_dates_from_record($lessonrecord),
        ];
    }

    /**
     * Refresh lesson calendar events for the affected course modules.
     *
     * @param int[] $cmids course module ids.
     * @return void
     */
    public function refresh_calendar_for_cmids(array $cmids): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/lesson/lib.php');
        $courseids = [];
        foreach ($cmids as $cmid) {
            try {
                $cm = get_coursemodule_from_id('lesson', (int)$cmid, 0, false, MUST_EXIST);
                $courseids[(int)$cm->course] = true;
            } catch (\Throwable $e) {
                continue;
            }
        }
        foreach (array_keys($courseids) as $courseid) {
            lesson_refresh_events($courseid);
        }
    }

    /**
     * Returns the database table name for the trait.
     *
     * @return string
     */
    protected function get_table_name(): string {
        return 'lesson';
    }

    /**
     * Returns the field_map class name for the trait.
     *
     * @return string
     */
    protected function get_field_map_class(): string {
        return field_map::class;
    }

    /**
     * Returns the SQL SELECT clause for describe_instance.
     *
     * @return string
     */
    protected function get_record_select_fields(): string {
        return 'id, name, available, deadline';
    }

    /**
     * Maps a {lesson} record to its date fields.
     *
     * @param \stdClass $record raw {lesson} record.
     * @return array<string, int>
     */
    protected function read_dates_from_record(\stdClass $record): array {
        return [
            'available' => (int)$record->available,
            'deadline' => (int)$record->deadline,
        ];
    }

    /**
     * Run consistency checks on lesson instances.
     *
     * Checks R3 (process logic) and R7 (missing counterpart fields) rules
     * as defined in docs/rules.md.
     *
     * @param int[] $cmids   Course module ids to check.
     * @param array $profile Optional check profile (unused).
     * @return array Check result items.
     */
    public function run_checks(array $cmids, array $profile = []): array {
        $results = [];
        $plugin = 'coursectrlmod_lesson';
        $r7defaults = ['available_without_deadline' => 'notice'];
        $records = $this->load_check_records($cmids, 'lesson', 'id, name, available, deadline');
        foreach ($records as $cmid => $rec) {
            $avail = (int)$rec->available;
            $dead = (int)$rec->deadline;
            $name = $rec->name;
            // R3: available must not be after deadline.
            if ($avail > 0 && $dead > 0 && $avail > $dead) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    'error',
                    'lesson_available_after_deadline',
                    get_string('check_lesson_available_after_deadline', 'local_coursectrl')
                );
            }
            // R7: available set but no deadline.
            $sev = $this->r7_severity($plugin, 'available_without_deadline', $r7defaults);
            if ($sev && $avail > 0 && $dead === 0) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    $sev,
                    'lesson_available_without_deadline',
                    get_string('check_lesson_available_without_deadline', 'local_coursectrl')
                );
            }
        }
        return $results;
    }

    /**
     * Lesson retakes: retake = 0 allows a single attempt.
     *
     * @param int $cmid Course module id.
     * @return array
     */
    public function get_recovery_policy(int $cmid): array {
        global $DB;
        $row = $DB->get_record_sql(
            "SELECT l.retake, l.usemaxgrade
               FROM {course_modules} cm
               JOIN {lesson} l ON l.id = cm.instance
              WHERE cm.id = :cmid",
            ['cmid' => $cmid]
        );
        if (!$row) {
            return ['attempts_allowed' => null, 'reopen' => self::REOPEN_NONE, 'grade_method' => null];
        }
        return [
            'attempts_allowed' => empty($row->retake) ? 1 : 0,
            'reopen' => self::REOPEN_NONE,
            'grade_method' => empty($row->usemaxgrade) ? 'average' : 'highest',
        ];
    }

    /**
     * Completed lesson attempts of a user.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return int|null
     */
    public function count_attempts(int $cmid, int $userid): ?int {
        global $DB;
        return (int) $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {course_modules} cm
               JOIN {lesson_grades} g ON g.lessonid = cm.instance
              WHERE cm.id = :cmid AND g.userid = :userid AND g.completed > 0",
            ['cmid' => $cmid, 'userid' => $userid]
        );
    }

    /**
     * Attempts of a user for several activities in one query.
     *
     * @param int[] $cmids  Course module ids.
     * @param int   $userid User id.
     * @return array<int, int>
     */
    public function count_attempts_batch(array $cmids, int $userid): array {
        global $DB;
        if (empty($cmids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $params['userid'] = $userid;
        $rows = $DB->get_records_sql(
            "SELECT cm.id, COUNT(g.id) AS attempts
               FROM {course_modules} cm
          LEFT JOIN {lesson_grades} g ON g.lessonid = cm.instance AND g.userid = :userid AND g.completed > 0
              WHERE cm.id $insql
           GROUP BY cm.id",
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->id] = (int) $row->attempts;
        }
        return $out;
    }
}
