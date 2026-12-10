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
 * Course Control Hub adapter for mod_questionnaire (third-party plugin).
 *
 * @package    coursectrlmod_questionnaire
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace coursectrlmod_questionnaire;

use local_coursectrl\local\contract\abstract_activity_adapter;
use local_coursectrl\local\contract\check_helper;
use local_coursectrl\local\contract\shift_dates_executor;

/**
 * Activity adapter wrapping mod_questionnaire.
 */
class adapter extends abstract_activity_adapter {
    use shift_dates_executor;
    use check_helper;

    /**
     * Returns the frankenstyle component name of the wrapped module.
     *
     * @return string
     */
    public static function component(): string {
        return 'mod_questionnaire';
    }

    /**
     * Whether mod_questionnaire is installed and usable on this site.
     *
     * @return bool
     */
    public function is_available(): bool {
        $modules = \core_component::get_plugin_list('mod');
        return is_array($modules) && array_key_exists('questionnaire', $modules);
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
     * Field descriptors for bulk-editable questionnaire date fields.
     *
     * @return array
     */
    public function get_supported_fields(): array {
        return field_map::get_date_fields();
    }

    /**
     * Enumerate all questionnaire instances in a course.
     *
     * @param int   $courseid target course id.
     * @param array $filters  reserved for future use, currently ignored.
     * @return array keyed by cmid.
     */
    public function get_instances_for_course(int $courseid, array $filters = []): array {
        $result = [];
        $cms = get_coursemodules_in_course('questionnaire', $courseid);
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
     * Return a normalised description of a single questionnaire course module.
     *
     * @param int $cmid course module id.
     * @return array
     */
    public function describe_instance(int $cmid): array {
        global $DB;
        $cm = get_coursemodule_from_id('questionnaire', $cmid, 0, false, MUST_EXIST);
        $questionnairerecord = $DB->get_record(
            'questionnaire',
            ['id' => $cm->instance],
            'id, name, opendate, closedate',
            MUST_EXIST
        );
        return [
            'cmid'       => (int)$cmid,
            'component'  => 'mod_questionnaire',
            'instanceid' => (int)$cm->instance,
            'name'       => (string)$questionnairerecord->name,
            'visible'    => (bool)$cm->visible,
            'dates'      => $this->read_dates_from_record($questionnairerecord),
        ];
    }

    /**
     * Returns the database table name for the trait.
     *
     * @return string
     */
    protected function get_table_name(): string {
        return 'questionnaire';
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
        return 'id, name, opendate, closedate';
    }

    /**
     * Maps a {questionnaire} record to its date fields.
     *
     * @param \stdClass $record raw {questionnaire} record.
     * @return array<string, int>
     */
    protected function read_dates_from_record(\stdClass $record): array {
        return [
            'opendate' => (int)$record->opendate,
            'closedate' => (int)$record->closedate,
        ];
    }

    /**
     * Run consistency checks on questionnaire instances.
     *
     * Checks R3 (process logic) rules as defined in docs/rules.md.
     *
     * @param int[] $cmids   Course module ids to check.
     * @param array $profile Optional check profile (unused).
     * @return array Check result items.
     */
    public function run_checks(array $cmids, array $profile = []): array {
        $results = [];
        $records = $this->load_check_records($cmids, 'questionnaire', 'id, name, opendate, closedate');
        foreach ($records as $cmid => $rec) {
            // R3: opendate must not be after closedate.
            if (
                (int)$rec->opendate > 0
                && (int)$rec->closedate > 0
                && (int)$rec->opendate > (int)$rec->closedate
            ) {
                $results[] = $this->check_result(
                    $cmid,
                    $rec->name,
                    'error',
                    'questionnaire_open_after_close',
                    get_string('check_questionnaire_open_after_close', 'local_coursectrl')
                );
            }
            // R7: opendate set without closedate.
            $plugin = 'coursectrlmod_questionnaire';
            $r7defaults = ['opendate_without_closedate' => 'notice'];
            $sev = $this->r7_severity($plugin, 'opendate_without_closedate', $r7defaults);
            if ($sev && (int)$rec->opendate > 0 && (int)$rec->closedate === 0) {
                $results[] = $this->check_result(
                    $cmid,
                    $rec->name,
                    $sev,
                    'questionnaire_opendate_without_closedate',
                    get_string('check_questionnaire_opendate_without_closedate', 'local_coursectrl')
                );
            }
        }
        return $results;
    }

    /**
     * Questionnaire has no questionnaire_refresh_events(); its open/close events are rebuilt by
     * its own set-events function (#53). The completion event follows core.
     *
     * @param \stdClass $instance Questionnaire record.
     * @param \stdClass $cm Course module record.
     * @return void
     */
    protected function refresh_module_events(\stdClass $instance, \stdClass $cm): void {
        global $CFG;
        // Third-party module, two generations: questionnaire 5.x has instance_admin::set_events(),
        // older releases the global questionnaire_set_events() in locallib.php.
        $setevents = ['\\mod_questionnaire\\instance_admin', 'set_events'];
        if (!is_callable($setevents)) {
            require_once($CFG->dirroot . '/mod/questionnaire/locallib.php');
            $setevents = 'questionnaire_set_events';
        }
        if (!is_callable($setevents)) {
            throw new \coding_exception('No calendar event function found in mod_questionnaire');
        }
        call_user_func($setevents, $instance);
        parent::refresh_module_events($instance, $cm);
    }
}
