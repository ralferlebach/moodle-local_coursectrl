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
 * Course Control Hub adapter for mod_h5pactivity.
 *
 * @package    coursectrlmod_h5pactivity
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace coursectrlmod_h5pactivity;

use local_coursectrl\local\contract\abstract_activity_adapter;
use local_coursectrl\local\contract\recovery_facts;
use local_coursectrl\local\contract\recovery_provider;

/**
 * Activity adapter wrapping mod_h5pactivity.
 */
class adapter extends abstract_activity_adapter implements recovery_provider {
    /**
     * Returns the frankenstyle component name of the wrapped module.
     *
     * @return string
     */
    public static function component(): string {
        return 'mod_h5pactivity';
    }

    /**
     * Whether mod_h5pactivity is installed and usable on this site.
     *
     * @return bool
     */
    public function is_available(): bool {
        $modules = \core_component::get_plugin_list('mod');
        return is_array($modules) && array_key_exists('h5pactivity', $modules);
    }

    /**
     * Actions this adapter handles.
     *
     * @return string[]
     */
    public function get_supported_actions(): array {
        return [];
    }

    /**
     * No date fields exposed by this adapter.
     *
     * @return array
     */
    public function get_supported_fields(): array {
        return [];
    }

    /**
     * Enumerate all h5pactivity instances in a course.
     *
     * @param int   $courseid target course id.
     * @param array $filters  reserved for future use, currently ignored.
     * @return array keyed by cmid.
     */
    public function get_instances_for_course(int $courseid, array $filters = []): array {
        $result = [];
        $cms = get_coursemodules_in_course('h5pactivity', $courseid);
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
     * Return a normalised description of a single h5pactivity course module.
     *
     * @param int $cmid course module id.
     * @return array
     */
    public function describe_instance(int $cmid): array {
        global $DB;
        $cm = get_coursemodule_from_id('h5pactivity', $cmid, 0, false, MUST_EXIST);
        $h5pactivityrecord = $DB->get_record(
            'h5pactivity',
            ['id' => $cm->instance],
            'id, name',
            MUST_EXIST
        );
        return [
            'cmid'       => (int)$cmid,
            'component'  => 'mod_h5pactivity',
            'instanceid' => (int)$cm->instance,
            'name'       => (string)$h5pactivityrecord->name,
            'visible'    => (bool)$cm->visible,
        ];
    }

    /**
     * Retry facts: H5P has no attempt limit, but only tracked attempts reach the gradebook.
     *
     * Without tracking or with manual grading no rule says how a grade improves (no answer).
     *
     * @param int[] $cmids Course module ids.
     * @param int|null $userid Learner, null for the structural policy.
     * @param int $now Time base (H5P activities have no time window).
     * @return array[]
     */
    public function get_recovery_facts(array $cmids, ?int $userid, int $now): array {
        global $DB;
        if (!$cmids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT cm.id AS cmid, h.enabletracking, h.grademethod,
                    (SELECT COUNT(1)
                       FROM {h5pactivity_attempts} ha
                      WHERE ha.h5pactivityid = h.id AND ha.userid = :userid AND ha.completion = 1) AS used
               FROM {course_modules} cm
               JOIN {h5pactivity} h ON h.id = cm.instance
              WHERE cm.id $insql",
            $params + ['userid' => $userid ?? 0]
        );
        $methods = [1 => 'highest', 2 => 'average', 3 => 'last', 4 => 'first'];
        $facts = [];
        foreach ($rows as $cmid => $h5p) {
            $method = $methods[(int) $h5p->grademethod] ?? null;
            $facts[(int) $cmid] = recovery_facts::make([
                'attempts_allowed' => $h5p->enabletracking && $method !== null ? 0 : null,
                'grade_method' => $method,
                'attempts_used' => $userid !== null ? (int) $h5p->used : null,
            ]);
        }
        return $facts;
    }
}
