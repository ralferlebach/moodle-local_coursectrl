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

namespace local_coursectrl\local\shift;

use local_coursectrl\manager\registry;

/**
 * Current value of the fields a batch snapshot covers (Local #41).
 *
 * A batch records, next to each snapshot, the state it left behind ("after"). Before a
 * rollback restores anything, the current state is read the same way and compared with
 * that record: when someone changed a field in between, restoring the snapshot would
 * silently overwrite their change, so the rollback refuses instead (fail closed).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class entity_state {
    /** @var string Component of course-module level snapshots. */
    public const CORE_COURSEMODULE = 'core_coursemodule';

    /** @var string Key of the recorded post-batch state inside the snapshot JSON. */
    public const AFTER_KEY = 'after';

    /** @var string Snapshot component of a course module's visibility (one-click fix, #50). */
    public const CM_VISIBILITY = 'core_cmvisibility';

    /**
     * Read the current state of a snapshot's entity.
     *
     * @param string   $component Snapshot component (core_coursemodule or mod_*).
     * @param int      $cmid      Course module id.
     * @param registry $registry  Adapter registry.
     * @return array|null Field values, or null when the entity cannot be read.
     */
    public static function read(string $component, int $cmid, registry $registry): ?array {
        global $DB;
        if ($component === self::CORE_COURSEMODULE) {
            $cm = $DB->get_record('course_modules', ['id' => $cmid], 'id, completionexpected, availability');
            if (!$cm) {
                return null;
            }
            return [
                'completionexpected' => (int) $cm->completionexpected,
                'availability'       => (string) ($cm->availability ?? ''),
            ];
        }
        if ($component === self::CM_VISIBILITY) {
            $visible = $DB->get_field('course_modules', 'visible', ['id' => $cmid]);
            return $visible === false ? null : ['visible' => (int) $visible];
        }
        $adapter = $registry->get_for_component($component);
        if ($adapter === null) {
            return null;
        }
        $described = $adapter->describe_instances([$cmid]);
        $dates = $described[$cmid]['dates'] ?? null;
        if (!is_array($dates)) {
            return null;
        }
        return array_map('intval', $dates);
    }

    /**
     * Fields whose current value differs from the recorded post-batch value.
     *
     * Only the recorded fields are compared; a field that disappeared counts as changed.
     *
     * @param array $after   Recorded post-batch state.
     * @param array $current Current state.
     * @return string[] Names of the changed fields (empty when unchanged).
     */
    public static function changed_fields(array $after, array $current): array {
        $changed = [];
        foreach ($after as $field => $value) {
            if (!array_key_exists($field, $current)) {
                $changed[] = (string) $field;
                continue;
            }
            $same = is_int($value) || is_int($current[$field])
                ? (int) $current[$field] === (int) $value
                : (string) $current[$field] === (string) $value;
            if (!$same) {
                $changed[] = (string) $field;
            }
        }
        return $changed;
    }
}
