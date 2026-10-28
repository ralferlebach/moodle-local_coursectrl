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
 * Course Control Hub adapter for mod_assign.
 *
 * @package    coursectrlmod_assign
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace coursectrlmod_assign;

use local_coursectrl\local\contract\batch_attempts_provider;
use local_coursectrl\local\contract\abstract_activity_adapter;
use local_coursectrl\local\contract\recovery_provider;
use local_coursectrl\local\contract\shift_dates_executor;
use local_coursectrl\local\contract\check_helper;

/**
 * Activity adapter wrapping mod_assign.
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
        return 'mod_assign';
    }

    /**
     * Whether mod_assign is installed and usable on this site.
     *
     * @return bool
     */
    public function is_available(): bool {
        $modules = \core_component::get_plugin_list('mod');
        return is_array($modules) && array_key_exists('assign', $modules);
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
     * Field descriptors for bulk-editable assign fields.
     *
     * @return array
     */
    public function get_supported_fields(): array {
        return field_map::get_date_fields();
    }

    /**
     * Enumerate all assign instances in a course.
     *
     * @param int   $courseid target course id.
     * @param array $filters  reserved for future use, currently ignored.
     * @return array keyed by cmid.
     */
    public function get_instances_for_course(int $courseid, array $filters = []): array {
        $result = [];
        $cms = get_coursemodules_in_course('assign', $courseid);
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
     * Return a normalised description of a single assign course module.
     *
     * @param int $cmid course module id.
     * @return array
     */
    public function describe_instance(int $cmid): array {
        global $DB;
        $cm = get_coursemodule_from_id('assign', $cmid, 0, false, MUST_EXIST);
        $assign = $DB->get_record(
            'assign',
            ['id' => $cm->instance],
            $this->get_record_select_fields(),
            MUST_EXIST
        );
        return [
            'cmid'       => (int)$cmid,
            'component'  => 'mod_assign',
            'instanceid' => (int)$cm->instance,
            'name'       => (string)$assign->name,
            'visible'    => (bool)$cm->visible,
            'dates'      => $this->read_dates_from_record($assign),
        ];
    }

    /**
     * Refresh assign calendar events for the affected course modules.
     *
     * Delegates to assign_refresh_events() once per course (assign_refresh_events
     * is course-scoped, not cmid-scoped). Idempotent and safe to call repeatedly.
     *
     * @param int[] $cmids course module ids.
     * @return void
     */
    public function refresh_calendar_for_cmids(array $cmids): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/lib.php');
        $courseids = $this->collect_courseids_for_cmids($cmids, 'assign');
        foreach ($courseids as $courseid) {
            assign_refresh_events($courseid);
        }
    }

    /**
     * The primary deadline field for mod_assign is the due date.
     *
     * completionexpected is only shifted when duedate is actually shifted,
     * not when only the opening or cut-off date moves.
     *
     * @return string
     */
    public function get_completion_anchor_field(): string {
        return 'duedate';
    }

    /**
     * Returns the database table name for the trait.
     *
     * @return string
     */
    protected function get_table_name(): string {
        return 'assign';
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
        return 'id, name, duedate, allowsubmissionsfromdate, cutoffdate, gradingduedate';
    }

    /**
     * Maps a {assign} record to the four assign date fields.
     *
     * @param \stdClass $record raw {assign} record.
     * @return array<string, int>
     */
    protected function read_dates_from_record(\stdClass $record): array {
        return [
            'duedate'                  => (int)$record->duedate,
            'allowsubmissionsfromdate' => (int)$record->allowsubmissionsfromdate,
            'cutoffdate'               => (int)$record->cutoffdate,
            'gradingduedate'           => (int)$record->gradingduedate,
        ];
    }

    /**
     * Run consistency checks on assign instances.
     *
     * Checks R3 (process logic) and R7 (missing counterpart fields) rules.
     *
     * @param int[] $cmids   Course module ids to check.
     * @param array $profile Optional check profile (unused).
     * @return array Check result items.
     */
    public function run_checks(array $cmids, array $profile = []): array {
        $results = [];
        $plugin = 'coursectrlmod_assign';
        $r7defaults = [
            'allowsubmissionsfromdate_without_duedate' => 'notice',
            'cutoffdate_without_duedate'               => 'warning',
            'gradingduedate_without_duedate'           => 'warning',
        ];
        $records = $this->load_check_records(
            $cmids,
            'assign',
            'id, name, duedate, allowsubmissionsfromdate, cutoffdate, gradingduedate'
        );
        foreach ($records as $cmid => $assign) {
            $due        = (int) $assign->duedate;
            $fromdate   = (int) $assign->allowsubmissionsfromdate;
            $cutoff     = (int) $assign->cutoffdate;
            $gradingdue = (int) $assign->gradingduedate;
            $name       = (string) $assign->name;

            // R3: opening date must not be after due date.
            if ($fromdate > 0 && $due > 0 && $fromdate > $due) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    'error',
                    'assign_from_after_due',
                    get_string('check_assign_from_after_due', 'local_coursectrl')
                );
            }
            // R3: cut-off must not be before due date.
            if ($cutoff > 0 && $due > 0 && $cutoff < $due) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    'warning',
                    'assign_cutoff_before_due',
                    get_string('check_assign_cutoff_before_due', 'local_coursectrl')
                );
            }
            // R7: allowsubmissionsfromdate without duedate.
            $sev = $this->r7_severity($plugin, 'allowsubmissionsfromdate_without_duedate', $r7defaults);
            if ($sev && $fromdate > 0 && $due === 0) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    $sev,
                    'assign_allowsubmissionsfromdate_without_duedate',
                    get_string('check_assign_allowsubmissionsfromdate_without_duedate', 'local_coursectrl')
                );
            }
            // R7: cutoffdate without duedate.
            $sev = $this->r7_severity($plugin, 'cutoffdate_without_duedate', $r7defaults);
            if ($sev && $cutoff > 0 && $due === 0) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    $sev,
                    'assign_cutoffdate_without_duedate',
                    get_string('check_assign_cutoffdate_without_duedate', 'local_coursectrl')
                );
            }
            // R7: gradingduedate without duedate or cutoffdate.
            $sev = $this->r7_severity($plugin, 'gradingduedate_without_duedate', $r7defaults);
            if ($sev && $gradingdue > 0 && $due === 0 && $cutoff === 0) {
                $results[] = $this->check_result(
                    $cmid,
                    $name,
                    $sev,
                    'assign_gradingduedate_without_duedate',
                    get_string('check_assign_gradingduedate_without_duedate', 'local_coursectrl')
                );
            }
        }
        return $results;
    }

    /**
     * Assignment reopening: untilpass reopens automatically, manual needs a teacher.
     *
     * @param int $cmid Course module id.
     * @return array
     */
    public function get_recovery_policy(int $cmid): array {
        global $DB;
        $row = $DB->get_record_sql(
            "SELECT a.attemptreopenmethod, a.maxattempts
               FROM {course_modules} cm
               JOIN {assign} a ON a.id = cm.instance
              WHERE cm.id = :cmid",
            ['cmid' => $cmid]
        );
        if (!$row) {
            return ['attempts_allowed' => null, 'reopen' => self::REOPEN_NONE, 'grade_method' => null];
        }
        $reopen = match ((string) $row->attemptreopenmethod) {
            'untilpass', 'automatic' => self::REOPEN_AUTOMATIC,
            'manual' => self::REOPEN_MANUAL,
            default => self::REOPEN_NONE,
        };
        $max = (int) $row->maxattempts;
        if ($reopen === self::REOPEN_NONE) {
            // Without reopening only the first submission counts; a teacher can still regrade.
            return ['attempts_allowed' => 1, 'reopen' => self::REOPEN_MANUAL, 'grade_method' => 'last'];
        }
        return ['attempts_allowed' => $max < 0 ? 0 : max(1, $max), 'reopen' => $reopen, 'grade_method' => 'last'];
    }

    /**
     * Submission attempts of a user.
     *
     * @param int $cmid Course module id.
     * @param int $userid User id.
     * @return int|null
     */
    public function count_attempts(int $cmid, int $userid): ?int {
        global $DB;
        $max = $DB->get_field_sql(
            "SELECT MAX(s.attemptnumber)
               FROM {course_modules} cm
               JOIN {assign_submission} s ON s.assignment = cm.instance
              WHERE cm.id = :cmid AND s.userid = :userid AND s.status = 'submitted'",
            ['cmid' => $cmid, 'userid' => $userid]
        );
        return $max === null || $max === false ? 0 : (int) $max + 1;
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
            "SELECT cm.id, MAX(s.attemptnumber) AS maxattempt
               FROM {course_modules} cm
          LEFT JOIN {assign_submission} s ON s.assignment = cm.instance AND s.userid = :userid
                    AND s.status = 'submitted'
              WHERE cm.id $insql
           GROUP BY cm.id",
            $params
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->id] = $row->maxattempt === null ? 0 : (int) $row->maxattempt + 1;
        }
        return $out;
    }
}
