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

use local_coursectrl\local\contract\abstract_activity_adapter;
use local_coursectrl\local\contract\recovery_facts;
use local_coursectrl\local\contract\recovery_provider;
use local_coursectrl\local\contract\shift_dates_executor;
use local_coursectrl\local\contract\check_helper;

/**
 * Activity adapter wrapping mod_assign.
 */
class adapter extends abstract_activity_adapter implements recovery_provider {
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
     * Retry facts: reopening, attempts, cut-off date with overrides and extensions, team submissions.
     *
     * "Never reopen" (Moodle 4.5) and assignments without online submission give no answer: a
     * teacher can always grade again, but no rule says when.
     *
     * @param int[] $cmids Course module ids.
     * @param int|null $userid Learner, null for the structural policy.
     * @param int $now Time base.
     * @return array[]
     */
    public function get_recovery_facts(array $cmids, ?int $userid, int $now): array {
        global $DB;
        if (!$cmids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT cm.id AS cmid, a.id, a.course, a.attemptreopenmethod, a.maxattempts, a.allowsubmissionsfromdate,
                    a.duedate, a.timelimit, a.cutoffdate, a.teamsubmission, a.teamsubmissiongroupingid,
                    (SELECT COUNT(1)
                       FROM {assign_plugin_config} pc
                      WHERE pc.assignment = a.id AND pc.subtype = 'assignsubmission' AND pc.name = 'enabled'
                            AND pc.plugin <> 'comments' AND " . $DB->sql_compare_text('pc.value') . " = '1') AS online
               FROM {course_modules} cm
               JOIN {assign} a ON a.id = cm.instance
              WHERE cm.id $insql",
            $params
        );
        [$overrides, $flags, $submissions] = $userid !== null && $rows
            ? $this->learner_records($rows, $userid) : [[], [], []];
        $enabletimelimit = !empty(get_config('assign', 'enabletimelimit'));
        $facts = [];
        foreach ($rows as $cmid => $assign) {
            $reopen = match ((string) $assign->attemptreopenmethod) {
                'untilpass', 'automatic' => self::REOPEN_AUTOMATIC,
                'manual' => self::REOPEN_MANUAL,
                default => null,
            };
            $max = (int) $assign->maxattempts;
            $fact = [
                'attempts_allowed' => $reopen === null || !$assign->online ? null : ($max < 0 ? 0 : max(1, $max)),
                'reopen' => $reopen ?? self::REOPEN_NONE,
                'grade_method' => 'last',
                'deadline' => (int) $assign->duedate ?: ((int) $assign->cutoffdate ?: null),
                'timelimit' => $enabletimelimit && (int) $assign->timelimit > 0 ? (int) $assign->timelimit : null,
            ];
            if ($userid !== null) {
                $id = (int) $assign->id;
                $from = (int) $assign->allowsubmissionsfromdate;
                $to = (int) $assign->cutoffdate;
                $due = (int) $assign->duedate;
                // As assign::override_exists(): a user override replaces the group overrides as a
                // whole; without one, the first group override counts.
                $own = $overrides[$id] ?? [];
                $user = array_values(array_filter($own, fn ($row) => !empty($row->userid)));
                $row = $user[0] ?? array_values($own)[0] ?? null;
                if ($row !== null) {
                    $from = $row->allowsubmissionsfromdate !== null ? (int) $row->allowsubmissionsfromdate : $from;
                    $to = $row->cutoffdate !== null ? (int) $row->cutoffdate : $to;
                    $due = $row->duedate !== null ? (int) $row->duedate : $due;
                }
                $flag = $flags[$id] ?? null;
                if ($to > 0 && $flag !== null) {
                    $to = max($to, (int) $flag->extensionduedate);
                }
                $extension = (int) ($flag->extensionduedate ?? 0);
                $fact['deadline'] = $extension > 0 ? $extension : ($due ?: ($to ?: null));
                $submission = $submissions[$id] ?? null;
                $fact += recovery_facts::window($from, $flag !== null && $flag->locked ? $now : $to, $now) + [
                    'attempts_used' => $submission === null ? 0
                        : (int) $submission->attemptnumber + ($submission->status === 'submitted' ? 1 : 0),
                    'can_continue' => $assign->online && ($submission === null
                        || in_array($submission->status, ['new', 'reopened', 'draft'], true)),
                ];
            }
            $facts[(int) $cmid] = recovery_facts::make($fact);
        }
        return $facts;
    }

    /**
     * Overrides, flags and the latest submissions of a learner, own or of the learner's team.
     *
     * @param object[] $rows Assignments of one course.
     * @param int $userid Learner.
     * @return array[] Three maps by assignment id.
     */
    private function learner_records(array $rows, int $userid): array {
        global $DB;
        $ids = array_map(fn ($row) => (int) $row->id, array_values($rows));
        $courseid = (int) array_values($rows)[0]->course;
        $overrides = recovery_facts::overrides('assign_overrides', 'assignid', $ids, $courseid, $userid, 'sortorder, id');
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        $flags = [];
        $records = $DB->get_records_select(
            'assign_user_flags',
            "assignment $insql AND userid = :userid",
            $params + ['userid' => $userid],
            'id'
        );
        foreach ($records as $row) {
            $flags[(int) $row->assignment] = $row;
        }
        $teams = [];
        $groups = groups_get_user_groups($courseid, $userid);
        foreach ($rows as $row) {
            if ($row->teamsubmission) {
                // As assign::get_submission_group(): exactly one group, otherwise the default team.
                $candidates = array_values($groups[(int) $row->teamsubmissiongroupingid] ?? []);
                $teams[(int) $row->id] = count($candidates) === 1 ? (int) $candidates[0] : 0;
            }
        }
        $submissions = [];
        $records = $DB->get_records_select(
            'assign_submission',
            "assignment $insql AND latest = 1 AND (userid = :userid OR userid = 0)",
            $params + ['userid' => $userid],
            'id',
            'id, assignment, userid, groupid, status, attemptnumber'
        );
        foreach ($records as $row) {
            $id = (int) $row->assignment;
            $mine = isset($teams[$id]) ? (int) $row->userid === 0 && (int) $row->groupid === $teams[$id]
                : (int) $row->userid === $userid;
            if ($mine) {
                $submissions[$id] = $row;
            }
        }
        return [$overrides, $flags, $submissions];
    }
}
