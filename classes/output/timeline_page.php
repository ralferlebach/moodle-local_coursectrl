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
 * Renderable for the chronological timeline manager page.
 *
 * v3 adds:
 *   - 'immediateapply' preference passed through to template
 *   - field name per entry (so the delete action can target a single field)
 *   - deletability flag per entry (only adapter-sourced fields are deletable)
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\output;

use local_coursectrl\local\inventory\section_names;
use local_coursectrl\local\navigation\activity_links;
use local_coursectrl\local\dto\shift_target;
use local_coursectrl\local\field_label_resolver;
use local_coursectrl\local\analysis\calendar_grid_builder;
use local_coursectrl\local\analysis\date_collector;
use local_coursectrl\local\visualization\gantt_dataset_builder;
use local_coursectrl\manager\calendar_manager;
use local_coursectrl\manager\textreview_manager;
use local_coursectrl\local\analysis\dependency_index;
use local_coursectrl\local\inventory\inventory_snapshot;
use local_coursectrl\local\persistent\text_hit;
use renderable;
use renderer_base;
use templatable;

/**
 * Renderable for the chronological timeline manager page.
 */
class timeline_page implements renderable, templatable {
    /** @var inventory_snapshot The course inventory. */
    protected inventory_snapshot $snapshot;

    /** @var array User filter options. */
    protected array $filters;

    /**
     * Constructor.
     *
     * @param inventory_snapshot $snapshot The course inventory.
     * @param array              $filters  User filters:
     *                                     - showpast (bool)
     *                                     - onlywithdeps (bool)
     *                                     - components (string[])
     *                                     - showcalendar (bool)
     *                                     - immediateapply (bool).
     */
    public function __construct(inventory_snapshot $snapshot, array $filters = []) {
        $this->snapshot = $snapshot;
        $this->filters = array_merge(
            [
                'showpast' => true,
                'onlywithdeps' => false,
                'components' => [],
                'showcalendar' => true,
                'immediateapply' => false,
                'tab' => 'timeline',
            ],
            $filters
        );
    }

    /**
     * Build template context for templates/timeline.mustache.
     *
     * @param renderer_base $output Renderer (unused, required by interface).
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $course = $this->snapshot->course;
        $collector = new date_collector();
        $depindex = new dependency_index($this->snapshot->cms);
        $allentries = $collector->collect($this->snapshot->cms);
        $now = time();
        $dayformat = get_string('strftimedaydate', 'core_langconfig');
        $timeformat = get_string('strftimetime24', 'core_langconfig');

        $gridbuilder = new calendar_grid_builder();
        $calman = new calendar_manager();
        $months = $gridbuilder->build(
            (int) $course->startdate,
            $course->enddate,
            $allentries,
            $now,
            $calman
        );

        $entries = [];
        foreach ($allentries as $entry) {
            if (!$this->filters['showpast'] && $entry['timestamp'] < $now) {
                continue;
            }
            if (
                $this->filters['onlywithdeps']
                && !$depindex->has_dependents($entry['cmid'])
            ) {
                continue;
            }
            if (
                !empty($this->filters['components'])
                && !in_array($entry['component'], $this->filters['components'], true)
            ) {
                continue;
            }
            $entries[] = $entry;
        }

        // Days in the viewer's time zone, the zone userdate() shows the times in (#44 B1.4);
        // PHP's date() would use the server zone and put late-evening dates on the wrong day.
        $usertz = \core_date::get_user_timezone_object();
        $daygroups = [];
        foreach ($entries as $entry) {
            $daykey = (new \DateTimeImmutable('@' . (int) $entry['timestamp']))->setTimezone($usertz)->format('Y-m-d');
            $timekey = $entry['timestamp'];
            if (!isset($daygroups[$daykey])) {
                $daygroups[$daykey] = [
                    'daykey' => $daykey,
                    'dayformatted' => userdate($entry['timestamp'], $dayformat),
                    'dayts' => (new \DateTimeImmutable($daykey . ' 00:00:00', $usertz))->getTimestamp(),
                    'ispast' => false,
                    'slots' => [],
                ];
            }
            if (!isset($daygroups[$daykey]['slots'][$timekey])) {
                $daygroups[$daykey]['slots'][$timekey] = [
                    'timekey' => (int) $timekey,
                    'timeformatted' => userdate((int) $timekey, $timeformat),
                    'timestamp' => (int) $timekey,
                    'ispast' => (int) $timekey < $now,
                    'entries' => [],
                ];
            }
            $links[$entry['cmid']] ??= activity_links::for_cmid((int) $course->id, (int) $entry['cmid']);
            $daygroups[$daykey]['slots'][$timekey]['entries'][] = [
                'cmid' => $entry['cmid'],
                'name' => $entry['name'],
                'modname' => $entry['modname'],
                'component' => $entry['component'],
                'field'     => $entry['fieldlabel'],
                'fieldkey'  => $entry['field'],
                'timestamp' => (int) $entry['timestamp'],
                'source' => $entry['source'],
                'deletable' => in_array($entry['source'], ['adapter', 'cm', 'availability'], true),
                'positionurl' => $links[$entry['cmid']]['position'],
                'activityurl' => $links[$entry['cmid']]['view'],
                'settingsurl' => $links[$entry['cmid']]['settings'],
                'editurl' => $links[$entry['cmid']]['settings'],
                'dashboardanchor' => (new \moodle_url(
                    '/local/coursectrl/index.php',
                    ['courseid' => $course->id]
                ))->out(false) . '#cm-' . $entry['cmid'],
            ];
        }

        $days = [];
        ksort($daygroups);
        foreach ($daygroups as $day) {
            ksort($day['slots']);
            $slots = array_values($day['slots']);
            $day['slots'] = $slots;
            $day['slotcount'] = count($slots);
            $day['ispast'] = (bool) end($slots)['ispast'];
            $days[] = $day;
        }

        $components = [];
        foreach ($allentries as $entry) {
            $components[$entry['component']] = $entry['modname'];
        }
        $componentoptions = [];
        foreach ($components as $component => $modname) {
            $componentoptions[] = [
                'value' => $component,
                'label' => $modname,
                'selected' => in_array($component, $this->filters['components'], true),
            ];
        }

        // Auto-open shift modal when triggered from an external link.
        $autoopendata = $this->build_autoopen_context($allentries);

        return [
            'courseid' => $course->id,
            'coursefullname' => format_string($course->fullname, true, ['escape' => false]),
            'sesskey' => sesskey(),
            'requestkey' => random_string(32),
            // Shift-mode choice and the zone the plan will use (#44).
            'shiftmodeprefix' => 'coursectrl-shift',
            'shifttimezone' => \core_date::get_user_timezone(),
            'months' => $months,
            'hascalendar' => count($months) > 0,
            'calendartruncated' => $gridbuilder->was_truncated(),
            'calendarmaxmonths' => calendar_grid_builder::MAX_MONTHS,
            'days' => $days,
            'hasdays' => count($days) > 0,
            'totalentries' => count($entries),
            'totaldays' => count($days),
            'showpast' => $this->filters['showpast'],
            'onlywithdeps' => $this->filters['onlywithdeps'],
            'showcalendar' => $this->filters['showcalendar'],
            'immediateapply' => $this->filters['immediateapply'],
            'componentoptions' => $componentoptions,
            'hascomponentoptions' => count($componentoptions) > 0,
            'groupoptions' => [],
            'hasgroupoptions' => false,
            'activegroupid' => 0,
            'dashboardurl' => (new \moodle_url(
                '/local/coursectrl/index.php',
                ['courseid' => $course->id]
            ))->out(false),
            'manageurl' => (new \moodle_url(
                '/local/coursectrl/manage.php',
                ['courseid' => $course->id]
            ))->out(false),
            'gantt_json' => json_encode($ganttdata = $this->build_gantt_data(
                $this->snapshot->sections,
                $this->snapshot->cms,
                (int) $this->snapshot->course->id
            )),
            'gantt' => $ganttdata,
            'gantt_hasdata' => !empty($ganttdata['hasdata']),
            'activetab' => $this->filters['tab'] ?? 'timeline',
            'tab_timeline'   => ($this->filters['tab'] ?? 'timeline') === 'timeline',
            'tab_textreview' => ($this->filters['tab'] ?? 'timeline') === 'textreview',
            'tab_gantt'      => ($this->filters['tab'] ?? 'timeline') === 'gantt',
            'focusdaykey'    => $this->filters['focusdaykey'] ?? '',
            'hasfocusdaykey' => !empty($this->filters['focusdaykey']),
            'timelineurl' => (new \moodle_url(
                '/local/coursectrl/timeline.php',
                ['courseid' => $course->id]
            ))->out(false),
            'shifturl' => (new \moodle_url(
                '/local/coursectrl/shift.php',
                ['courseid' => $course->id]
            ))->out(false),
            'autoopen'              => !empty($autoopendata),
            'autoopen_targets_json' => $autoopendata['targets_json'] ?? '[]',
            'autoopen_mode'         => $autoopendata['mode'] ?? 'slot',
            'autoopen_following'    => $autoopendata['following'] ?? false,
        ] + $this->build_textreview_context($course->id);
    }
    /**
     * Build autoopen context when the shift dialog should open on page load.
     *
     * Reads autoopen_mode, autoopen_ts, autoopen_cmid, autoopen_field from
     * $this->filters and resolves the correct cmid set from $allentries.
     *
     * @param array $allentries All date entries from date_collector.
     * @return array Empty array when autoopen is not requested.
     */
    private function build_autoopen_context(array $allentries): array {
        $mode = (string) ($this->filters['autoopen_mode'] ?? '');
        $ts   = (int) ($this->filters['autoopen_ts'] ?? 0);
        $cmid = (int) ($this->filters['autoopen_cmid'] ?? 0);
        $field = (string) ($this->filters['autoopen_field'] ?? '');

        if ($mode === '') {
            return [];
        }

        if ($mode === 'entry' && $cmid > 0 && $field !== '') {
            // Look up source and timestamp from the current entries.
            $targetdata = null;
            foreach ($allentries as $entry) {
                if ((int) $entry['cmid'] === $cmid && $entry['field'] === $field) {
                    $targetdata = [
                        'cmid'      => $cmid,
                        'source'    => (string) $entry['source'],
                        'field'     => $field,
                        'timestamp' => (int) $entry['timestamp'],
                    ];
                    break;
                }
            }
            if ($targetdata === null) {
                // Field not in current entries: infer source from field name.
                $targetdata = [
                    'cmid'      => $cmid,
                    'source'    => shift_target::resolve_source($field),
                    'field'     => $field,
                    'timestamp' => 0,
                ];
            }
            return [
                'targets_json' => json_encode([$targetdata]),
                'mode'         => 'entry',
                'following'    => false,
            ];
        }

        if (($mode === 'slot' || $mode === 'following') && $ts > 0) {
            $targets = [];
            $seen = [];
            foreach ($allentries as $entry) {
                $ets = (int) $entry['timestamp'];
                if ($mode === 'slot' && $ets !== $ts) {
                    continue;
                }
                if ($mode === 'following' && $ets < $ts) {
                    continue;
                }
                $key = $entry['cmid'] . ':' . $entry['field'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $targets[] = [
                    'cmid'      => (int) $entry['cmid'],
                    'source'    => (string) $entry['source'],
                    'field'     => (string) $entry['field'],
                    'timestamp' => $ets,
                ];
            }
            return [
                'targets_json' => json_encode($targets),
                'mode'         => 'slot',
                'following'    => $mode === 'following',
            ];
        }

        return [];
    }

    /**
     * Build textreview context    /**
     * Build textreview context variables for the text-review tab.
     *
     * Loads persisted text_hit records for the course, pre-populates the
     * delta inputs from the shift that triggered this tab, and surfaces any
     * collision warnings that were stored in the PHP session by shift.php.
     *
     * @param int $courseid The course id.
     * @return array
     */
    private function build_textreview_context(int $courseid): array {
        $deltadays    = (int) ($this->filters['textreview_delta_days'] ?? 0);
        $deltahours   = (int) ($this->filters['textreview_delta_hours'] ?? 0);
        $deltaminutes = (int) ($this->filters['textreview_delta_minutes'] ?? 0);
        $fromshift  = !empty($this->filters['from_shift']);
        $batchid    = (int) ($this->filters['shift_batchid'] ?? 0);

        // Read and clear collision notices stored by shift.php via Moodle's $SESSION.
        $collisions = [];
        $sessionkey = 'coursectrl_collisions_' . $batchid;
        global $SESSION;
        if ($batchid && !empty($SESSION->$sessionkey)) {
            $raw = $SESSION->$sessionkey;
            unset($SESSION->$sessionkey);
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach ($decoded as $msg) {
                    $collisions[] = ['message' => $msg];
                }
            }
        }

        $hits = text_hit::get_records(['courseid' => $courseid], 'entitytype, entityid, fieldname');
        if (empty($hits)) {
            return [
                'textreview_hasrows' => false,
                // A zero-hit scan is a result: only auto-scan courses never scanned (Local #74).
                'textreview_scanned' => !(new \local_coursectrl\manager\textreview_manager())->needs_autoscan($courseid),
                'textreview_rows' => [],
                'textreview_delta_days' => $deltadays,
                'textreview_delta_hours' => $deltahours,
            'textreview_delta_minutes' => $deltaminutes,
                'textreview_from_shift' => $fromshift,
                'textreview_hascollisions' => !empty($collisions),
                'textreview_collisions' => $collisions,
            ];
        }
        $rows = [];
        foreach ($hits as $hit) {
            $conf = $hit->get('confidence');
            $contextraw = $hit->get('contextjson');
            $ctx = $contextraw ? json_decode($contextraw, true) : [];
            $hitentitytype = $hit->get('entitytype');
            $hitentityid   = (int) $hit->get('entityid');
            $hitcmname  = '';
            $hitlinks   = ['position' => '', 'view' => '', 'settings' => ''];
            $hitmodname = '';
            if ($hitentitytype === 'cm') {
                $cmobj = get_coursemodule_from_id('', $hitentityid, 0, false, IGNORE_MISSING);
                if ($cmobj) {
                    $hitcmname  = $cmobj->name;
                    $hitmodname = $cmobj->modname;
                    $hitlinks   = activity_links::for_cmid((int) $cmobj->course, $hitentityid);
                }
            }
            $rows[] = [
                'id' => $hit->get('id'),
                'entitytype' => $hitentitytype,
                'entityid' => $hitentityid,
                'cmname'  => $hitcmname,
                'cmurl'   => $hitlinks['position'],
                'viewurl' => $hitlinks['view'],
                'settingsurl' => $hitlinks['settings'],
                'modname' => $hitmodname,
                'hascm'   => !empty($hitcmname),
                'fieldname' => field_label_resolver::resolve(
                    (string) $hit->get('fieldname'),
                    $hitmodname,
                    $hitentitytype
                ),
                'matchedtext' => $hit->get('matchedtext'),
                'normalizedvalue' => $hit->get('normalizedvalue'),
                'hasnormalized' => !empty($hit->get('normalizedvalue')),
                'confidence' => $conf,
                'selectable' => $conf !== text_hit::CONFIDENCE_INFORMATIONAL,
                'issafe' => $conf === text_hit::CONFIDENCE_SAFE,
                'isambiguous' => $conf === text_hit::CONFIDENCE_AMBIGUOUS,
                'isinformational' => $conf === text_hit::CONFIDENCE_INFORMATIONAL,
                'contextbefore' => $ctx['before'] ?? '',
                'contextafter' => $ctx['after'] ?? '',
                'contextbefore_short' => mb_substr($ctx['before'] ?? '', -30),
                'contextafter_short'  => mb_substr($ctx['after'] ?? '', 0, 30),
                'normalizedts' => $hit->get('normalizedvalue')
                    ? (int) strtotime((string) $hit->get('normalizedvalue'))
                    : 0,
            ];
        }
        // Sort rows chronologically by normalised date value.
        usort($rows, function (array $a, array $b): int {
            $ta = $a['normalizedvalue'] ? strtotime((string)$a['normalizedvalue']) : 0;
            $tb = $b['normalizedvalue'] ? strtotime((string)$b['normalizedvalue']) : 0;
            return $ta <=> $tb;
        });
        return [
            'textreview_hasrows' => count($rows) > 0,
            'textreview_scanned' => true,
            'textreview_rows' => $rows,
            'textreview_delta_days' => $deltadays,
            'textreview_delta_hours' => $deltahours,
            'textreview_delta_minutes' => $deltaminutes,
            'textreview_from_shift' => $fromshift,
            'textreview_hascollisions' => !empty($collisions),
            'textreview_collisions' => $collisions,
        ];
    }

    /**
     * Build Gantt dataset for the 'Grafische Übersicht' tab.
     *
     * @param array $sections See function signature.
     * @param array $cms CMs keyed by cmid.
     * @param int $courseid See function signature.
     * @return array Gantt dataset export.
     */
    private function build_gantt_data(array $sections, array $cms, int $courseid): array {
        $calman  = new calendar_manager();
        $builder = new gantt_dataset_builder();

        // Resolve format-aware section display names.
        // get_section_info() requires the sections to exist in the DB;
        // fall back to section_item->name when the course is not in DB
        // (unit-test scenarios with fake course ids).
        $sectionnames = [];
        try {
            $course  = get_course($courseid);
            $modinfo = get_fast_modinfo($course);
            foreach ($sections as $section) {
                $info = $modinfo->get_section_info($section->sectionnum);
                if ($info !== null) {
                    $sectionnames[$section->id] = section_names::plain($course, $info);
                }
            }
        } catch (\Throwable $e) {
            // Course not found or section info unavailable (e.g. in unit tests).
            // $sectionnames stays empty; build_with_structure falls back to
            // section_item->name or the generic numbered fallback.
            $modinfo = null;
        }

        // Build subsection map: cmid => child section id.
        // Moodle flags subsection-owned sections with component='mod_subsection'
        // and itemid = the subsection module instance id.
        // Keyed by section id: marks sections owned by a subsection CM.
        $subsectionsectionids = [];
        // Keyed by cmid: maps subsection CM to its child section id.
        $subsectionmap = [];
        foreach (($modinfo ? $modinfo->get_section_info_all() : []) as $sinfo) {
            if ((string) ($sinfo->component ?? '') !== 'mod_subsection') {
                continue;
            }
            $instanceid = (int) $sinfo->itemid;
            $childsectionid = (int) $sinfo->id;
            // Find the CM that owns this subsection section.
            foreach (($modinfo ? $modinfo->get_cms() : []) as $cm) {
                if ($cm->modname === 'subsection' && (int) $cm->instance === $instanceid) {
                    $subsectionmap[(int) $cm->id] = $childsectionid;
                    $subsectionsectionids[$childsectionid] = true;
                    break;
                }
            }
        }

        return $builder->build_with_structure(
            $sections,
            $cms,
            $courseid,
            $calman,
            $sectionnames,
            $subsectionmap,
            $subsectionsectionids
        );
    }
}
