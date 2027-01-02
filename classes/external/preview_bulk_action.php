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
 * External function: preview_bulk_action.
 *
 * Returns a course-wide preview of a bulk action without persisting or
 * mutating anything. The result is suitable for rendering a confirmation
 * table in the Course Control Hub bulk UI.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\external;

use local_coursectrl\local\strict_json;
use local_coursectrl\local\dto\shift_target;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_coursectrl\local\field_label_resolver;
use local_coursectrl\manager\preview_manager;

/**
 * AJAX-callable wrapper around preview_manager::build().
 *
 */
class preview_bulk_action extends external_api {
    /**
     * Declare the parameters accepted by execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'action' => new external_value(PARAM_ALPHANUMEXT, 'Action identifier, e.g. shift_dates'),
            'payloadjson' => new external_value(PARAM_RAW, 'JSON-encoded action parameters'),
            'cmids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Course module id'),
                'Target cmids; empty means all supported CMs in the course',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * Build and return a course-wide preview.
     *
     * @param int    $courseid    Moodle course id.
     * @param string $action      Canonical action identifier.
     * @param string $payloadjson JSON-encoded action parameters.
     * @param int[]  $cmids       Target cmids.
     * @return array Preview result in the shape declared by execute_returns().
     */
    public static function execute(int $courseid, string $action, string $payloadjson, array $cmids = []): array {
        global $PAGE;
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid'    => $courseid,
            'action'      => $action,
            'payloadjson' => $payloadjson,
            'cmids'       => $cmids,
        ]);

        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/coursectrl:view', $context);

        // Malformed or ambiguous JSON is refused, never read as an empty payload (#43).
        $payload = strict_json::decode_array($params['payloadjson']);
        if ($payload === null) {
            throw new \moodle_exception('invalid_payload', 'local_coursectrl');
        }

        // Expand dependents when followdeps=1 is embedded in the payload
        // (mirrors the BFS expansion in shift.php for the execute path).
        if (!empty($payload['followdeps']) && array_key_exists('targets', $payload)) {
            $payload['targets'] = array_map(fn ($t) => $t->to_array(), shift_target::parse_list($payload['targets']));
            $service  = new \local_coursectrl\local\inventory\inventory_service();
            $snapshot = $service->build_for_course((int) $params['courseid']);
            $depindex = new \local_coursectrl\local\analysis\dependency_index($snapshot->cms);
            $datacollector = new \local_coursectrl\local\analysis\date_collector();
            $sourcecmids = array_unique(array_column($payload['targets'], 'cmid'));
            $expanded    = array_fill_keys($sourcecmids, true);
            $queue       = $sourcecmids;
            while (!empty($queue)) {
                $current = array_shift($queue);
                foreach ($depindex->get_dependents($current) as $dep) {
                    if (!isset($expanded[$dep])) {
                        $expanded[$dep] = true;
                        $queue[] = $dep;
                    }
                }
            }
            $expandedcmids = array_diff(array_keys($expanded), $sourcecmids);
            if (!empty($expandedcmids)) {
                $expentries = $datacollector->collect(
                    array_intersect_key($snapshot->cms, array_flip($expandedcmids))
                );
                foreach ($expentries as $entry) {
                    $payload['targets'][] = [
                        'cmid'      => (int) $entry['cmid'],
                        'source'    => (string) $entry['source'],
                        'field'     => (string) $entry['field'],
                        'timestamp' => (int) $entry['timestamp'],
                    ];
                }
            }
        }

        $manager = new preview_manager();
        $result = $manager->build(
            $params['courseid'],
            $params['action'],
            $payload,
            $params['cmids']
        );

        $pinned = $result['payload'] ?? $payload;
        $timezone = is_string($pinned['timezone'] ?? null) ? $pinned['timezone'] : \core_date::get_user_timezone();
        $changes = [];
        foreach ($result['changes'] as $change) {
            // Resolve the actual module name from the cmid: adapter subplugins
            // (coursectrlmod_*) and system components (core_coursemodule) do not
            // carry their own monologo image; we need mod_<modname> for the icon
            // and the real modname for field_label_resolver.
            $cmobj = get_coursemodule_from_id('', $change->get_cmid(), 0, false, IGNORE_MISSING);
            $modname   = $cmobj ? $cmobj->modname : '';
            $iconcomponent = $modname !== '' ? 'mod_' . $modname : $change->get_component();
            $iconurl = (new \moodle_url('/theme/image.php', [
                'theme'     => isset($PAGE->theme) ? $PAGE->theme->name : 'boost',
                'component' => $iconcomponent,
                'image'     => 'monologo',
                'rev'       => -1,
            ]))->out(false);
            $changes[] = [
                'cmid'       => $change->get_cmid(),
                'component'  => $change->get_component(),
                'modname'    => $modname,
                'name'       => $change->get_name(),
                'iconurl'    => $iconurl,
                'haschanges' => $change->has_changes(),
                'fieldsjson' => self::fields_json($change->get_fields(), $modname, $timezone),
            ];
        }

        $skipped = [];
        foreach ($result['skipped'] as $skip) {
            $skipped[] = [
                'cmid'   => (int)($skip['cmid'] ?? 0),
                'reason' => (string)($skip['reason'] ?? 'unknown'),
            ];
        }

        $errors = [];
        foreach ($result['errors'] as $error) {
            $errors[] = [
                'cmid'    => (int)($error['cmid'] ?? 0),
                'code'    => (string)($error['code'] ?? 'unknown'),
                'message' => (string)($error['message'] ?? ''),
            ];
        }

        return [
            'action'      => $result['action'],
            // The payload as previewed: pinned delta, shift mode and time zone (#44).
            // Dates are formatted server-side in that zone, so the preview shows the same
            // wall-clock times as the timeline and the calendar (#44 B1.4).
            'payloadjson' => json_encode($result['payload'] ?? $payload),
            'changes'     => $changes,
            'skipped'     => $skipped,
            'errors'      => $errors,
            'summary'     => [
                'total'      => (int) ($result['summary']['total'] ?? 0),
                'changes'    => (int) ($result['summary']['changes'] ?? 0),
                'fieldcount' => (int) ($result['summary']['fieldcount'] ?? 0),
                'skipped'    => (int) ($result['summary']['skipped'] ?? 0),
                'errors'     => (int) ($result['summary']['errors'] ?? 0),
            ],
        ];
    }

    /**
     * Encode per-field preview descriptors with labels and formatted dates.
     *
     * @param array  $fields   Field descriptors keyed by field name.
     * @param string $modname  Module name for label resolution.
     * @param string $timezone Time zone of the shift plan.
     * @return string JSON
     */
    private static function fields_json(array $fields, string $modname, string $timezone): string {
        $format = get_string('strftimedatetimeshort', 'langconfig');
        foreach ($fields as $fname => &$fd) {
            $fd['label'] = field_label_resolver::resolve($fname, $modname, 'cm');
            foreach (['old', 'new'] as $key) {
                if (!empty($fd[$key]) && is_int($fd[$key]) && empty($fd[$key . 'formatted'])) {
                    $fd[$key . 'formatted'] = userdate($fd[$key], $format, $timezone);
                }
            }
        }
        unset($fd);
        return json_encode($fields);
    }

    /**
     * Declare the return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'action' => new external_value(PARAM_ALPHANUMEXT, 'Action identifier'),
            'payloadjson' => new external_value(PARAM_RAW, 'JSON-encoded action parameters'),
            'changes' => new external_multiple_structure(
                new external_single_structure([
                    'cmid' => new external_value(PARAM_INT, 'Course module id'),
                    'component' => new external_value(PARAM_COMPONENT, 'Frankenstyle component'),
                    'modname'   => new external_value(PARAM_ALPHANUMEXT, 'Module name', VALUE_OPTIONAL, ''),
                    'name' => new external_value(PARAM_RAW, 'Activity name as stored; escape it for display'),
                    'iconurl'   => new external_value(PARAM_URL, 'Module icon URL', VALUE_OPTIONAL, ''),
                    'haschanges' => new external_value(PARAM_BOOL, 'Whether any field would actually change'),
                    'fieldsjson' => new external_value(PARAM_RAW, 'JSON-encoded per-field preview descriptors'),
                ])
            ),
            'skipped' => new external_multiple_structure(
                new external_single_structure([
                    'cmid' => new external_value(PARAM_INT, 'Course module id'),
                    'reason' => new external_value(PARAM_ALPHANUMEXT, 'Skip reason code'),
                ])
            ),
            'errors' => new external_multiple_structure(
                new external_single_structure([
                    'cmid' => new external_value(PARAM_INT, 'Course module id'),
                    'code' => new external_value(PARAM_ALPHANUMEXT, 'Error code'),
                    'message' => new external_value(PARAM_RAW, 'Error message'),
                ])
            ),
            'summary' => new external_single_structure([
                'total'      => new external_value(PARAM_INT, 'Total cmids processed'),
                'changes'    => new external_value(PARAM_INT, 'Count of cmids with preview changes'),
                'fieldcount' => new external_value(PARAM_INT, 'Total number of date fields to be shifted'),
                'skipped'    => new external_value(PARAM_INT, 'Count of skipped cmids'),
                'errors'     => new external_value(PARAM_INT, 'Count of errored cmids'),
            ]),
        ]);
    }
}
