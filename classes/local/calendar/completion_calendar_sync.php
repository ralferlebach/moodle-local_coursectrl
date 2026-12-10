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
 * Keeps "expected completion" calendar events in line with course_modules.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\calendar;

/**
 * Re-synchronises core "expect completion on" events after direct course_modules writes.
 *
 * Shifts and rollbacks write completionexpected with plain DB updates; core only
 * maintains the matching calendar event when the module form is saved. This helper
 * calls the core API for every given course module so the calendar shows the same
 * date as the course (issue #53).
 */
final class completion_calendar_sync {
    /**
     * Synchronise the completion events of the given course modules.
     *
     * @param int[] $cmids Course module ids.
     * @return int Number of course modules processed.
     */
    public static function sync(array $cmids): int {
        $report = self::sync_report($cmids);
        foreach ($report['failed'] as $cmid => $message) {
            debugging('Course Control Hub: completion event sync failed for cm ' . $cmid . ': ' . $message, DEBUG_DEVELOPER);
        }
        return $report['synced'];
    }

    /**
     * Synchronise and report per course module, so that callers can record and retry failures (#53).
     *
     * @param int[] $cmids Course module ids.
     * @return array{synced: int, failed: array<int, string>} Failed cmids with the error message.
     */
    public static function sync_report(array $cmids): array {
        global $DB;
        $cmids = array_values(array_unique(array_filter(array_map('intval', $cmids))));
        $report = ['synced' => 0, 'failed' => []];
        if (empty($cmids)) {
            return $report;
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT cm.id, cm.instance, cm.completionexpected, m.name AS modname
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.id $insql",
            $params
        );
        foreach ($rows as $row) {
            try {
                \core_completion\api::update_completion_date_event(
                    (int) $row->id,
                    (string) $row->modname,
                    (int) $row->instance,
                    (int) $row->completionexpected
                );
                $report['synced']++;
            } catch (\Throwable $e) {
                $report['failed'][(int) $row->id] = $e->getMessage();
            }
        }
        return $report;
    }
}
