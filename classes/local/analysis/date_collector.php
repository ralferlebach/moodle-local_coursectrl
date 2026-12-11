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
 * Unified date collector for the Course Control Hub.
 *
 * Gathers all date/time entries from two sources:
 *   1. Adapter-level fields (duedate, timeopen, timeclose, etc.)
 *   2. CM-level fields (completionexpected, availability date conditions)
 *
 * Returns a flat, chronologically sorted list suitable for the dashboard
 * enrichment and the manager's chronological timeline view.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

use local_coursectrl\local\shift\availability_dates;
use local_coursectrl\local\field_label_resolver;
use local_coursectrl\local\entity\cm_item;
use local_coursectrl\manager\registry;

/**
 * Collects and merges all date entries for a course.
 */
class date_collector {
    /** @var registry */
    private registry $registry;

    /** @var availability_parser */
    private availability_parser $availparser;

    /** @var array<string, string> Components whose adapter failed in the last collect(), with the error. */
    private array $failures = [];

    /**
     * Constructor.
     *
     * @param registry|null           $registry    Optional custom registry.
     * @param availability_parser|null $availparser Optional custom parser.
     */
    public function __construct(?registry $registry = null, ?availability_parser $availparser = null) {
        $this->registry = $registry ?? new registry();
        $this->availparser = $availparser ?? new availability_parser();
    }

    /**
     * Collect all dates for a set of cm_items.
     *
     * Each returned entry is an associative array:
     *   - cmid:      int
     *   - name:      string (activity name)
     *   - modname:   string
     *   - component: string (frankenstyle)
     *   - field:     string (field identifier)
     *   - fieldlabel: string (human-readable label)
     *   - timestamp: int (unix timestamp)
     *   - source:    string ('adapter' | 'cm' | 'availability')
     *
     * @param cm_item[] $cms Keyed by cmid.
     * @return array[] Chronologically sorted list of date entries.
     */
    public function collect(array $cms): array {
        $this->failures = [];
        $entries = [];

        foreach ($cms as $cm) {
            // CM-level: completionexpected.
            if ($cm->completionexpected > 0) {
                $entries[] = [
                    'cmid' => $cm->id,
                    'name' => $cm->name,
                    'modname' => $cm->modname,
                    'component' => $cm->get_component(),
                    'field' => 'completionexpected',
                    'fieldlabel' => field_label_resolver::resolve('completionexpected', $cm->modname, 'cm'),
                    'timestamp' => $cm->completionexpected,
                    'source' => 'cm',
                ];
            }

            // Availability date conditions, keyed exactly like preview and execution (#42): a
            // condition without date is not counted, so a key always names the same condition.
            foreach (availability_dates::list($cm->availability) as $field => $timestamp) {
                $i = (int) substr($field, strrpos($field, '_') + 1);
                $entries[] = [
                    'cmid' => $cm->id,
                    'name' => $cm->name,
                    'modname' => $cm->modname,
                    'component' => $cm->get_component(),
                    'field' => $field,
                    'fieldlabel' => field_label_resolver::resolve(
                        substr($field, 0, strrpos($field, '_')),
                        '',
                        'cm'
                    ) . ($i > 0 ? ' (#' . $i . ')' : ''),
                    'timestamp' => $timestamp,
                    'source' => 'availability',
                ];
            }
        }

        // Adapter-level dates — one describe_instances() call per adapter/component
        // instead of one describe_instance() per CM (avoids N+1 query pattern).
        $bycmid = [];
        foreach ($cms as $cm) {
            $bycmid[(int) $cm->id] = $cm;
        }
        $bycomponent = [];
        foreach ($cms as $cm) {
            $component = $cm->get_component();
            if ($this->registry->get_for_component($component) !== null) {
                $bycomponent[$component][] = (int) $cm->id;
            }
        }
        foreach ($bycomponent as $component => $cmids) {
            $adapter = $this->registry->get_for_component($component);
            if ($adapter === null) {
                continue;
            }
            try {
                $descriptions = $adapter->describe_instances($cmids);
            } catch (\Throwable $e) {
                // Keep the other components' dates, but never hide the gap (Local #76).
                if (\local_coursectrl\local\error_policy::is_critical($e)) {
                    throw $e;
                }
                $this->failures[$component] = \local_coursectrl\local\error_policy::describe($e);
                debugging(
                    'local_coursectrl date_collector: adapter for ' . $component . ' failed: '
                        . \local_coursectrl\local\error_policy::describe($e),
                    DEBUG_DEVELOPER
                );
                continue;
            }
            foreach ($cmids as $cmid) {
                $description = $descriptions[$cmid] ?? null;
                if ($description === null) {
                    continue;
                }
                $cm = $bycmid[$cmid];
                $modname = (string) ($cm->modname ?? '');
                foreach (($description['dates'] ?? []) as $fieldname => $value) {
                    if ((int) $value > 0) {
                        $entries[] = [
                            'cmid'       => $cmid,
                            'name'       => $cm->name,
                            'modname'    => $modname,
                            'component'  => $component,
                            'field'      => $fieldname,
                            'fieldlabel' => field_label_resolver::resolve($fieldname, $modname, 'cm'),
                            'timestamp'  => (int) $value,
                            'source'     => 'adapter',
                        ];
                    }
                }
            }
        }

        // Sort chronologically.
        usort($entries, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);

        return $entries;
    }

    /**
     * Collect and group entries by day (Y-m-d) in the current user's time zone.
     *
     * @param cm_item[] $cms Keyed by cmid.
     * @return array<string, array[]> Keyed by 'Y-m-d' date string.
     */
    public function collect_grouped_by_day(array $cms): array {
        $entries = $this->collect($cms);
        $grouped = [];
        $usertz = \core_date::get_user_timezone_object();
        foreach ($entries as $entry) {
            $day = (new \DateTimeImmutable('@' . (int) $entry['timestamp']))->setTimezone($usertz)->format('Y-m-d');
            $grouped[$day][] = $entry;
        }
        return $grouped;
    }

    /**
     * Collect and group entries by cmid.
     *
     * @param cm_item[] $cms Keyed by cmid.
     * @return array<int, array[]> Keyed by cmid.
     */
    public function collect_grouped_by_cm(array $cms): array {
        $entries = $this->collect($cms);
        $grouped = [];
        foreach ($entries as $entry) {
            $grouped[$entry['cmid']][] = $entry;
        }
        return $grouped;
    }

    /**
     * Components whose adapter failed during the last collect().
     *
     * Their dates are missing from the result; callers can tell the user instead of
     * presenting an incomplete list as complete.
     *
     * @return array<string, string> Error class (and code) keyed by component.
     */
    public function get_failures(): array {
        return $this->failures;
    }
}
