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
 * State of a course for the comparison before and after a change (issue #57).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\impact;

use local_coursectrl\local\analysis\consistency_runner;
use local_coursectrl\local\analysis\date_collector;
use local_coursectrl\local\analysis\dependency_index;
use local_coursectrl\local\analysis\group_profile_extractor;
use local_coursectrl\local\analysis\group_resolver;
use local_coursectrl\local\evidence\activity_evidence_graph_service;
use local_coursectrl\local\evidence\course_structure;
use local_coursectrl\local\evidence\hypothetical_profile_context;
use local_coursectrl\local\inventory\inventory_service;
use local_coursectrl\local\simulation\learner_state;

/**
 * Configuration and what follows from it, read from Moodle's own tables. No learner data: the
 * reachability is that of hypothetical learners without progress, one per group profile.
 *
 * Keys and values are ids, dates and codes, never names. Two captures with the same time base and
 * profiles differ only if the course changed, so their hashes can be compared.
 */
final class course_state {
    /** @var int Version of the format. */
    public const VERSION = 1;

    /** @var array Facets: config, reach, deadline, criterion, finding, event. Each: key => value. */
    public readonly array $facets;

    /** @var int Time base. */
    public readonly int $now;

    /** @var array[] Analysed group profiles (group ids). */
    public readonly array $profiles;

    /** @var bool Whether the profiles do not cover all combinations. */
    public readonly bool $truncated;

    /**
     * Constructor.
     *
     * @param array $facets Facets.
     * @param int $now Time base.
     * @param array[] $profiles Profiles.
     * @param bool $truncated Incomplete coverage.
     */
    public function __construct(array $facets, int $now, array $profiles, bool $truncated) {
        foreach ($facets as $name => $values) {
            ksort($values, SORT_NATURAL);
            $facets[$name] = $values;
        }
        ksort($facets);
        $this->facets = $facets;
        $this->now = $now;
        $this->profiles = $profiles;
        $this->truncated = $truncated;
    }

    /**
     * Read the current state of a course.
     *
     * @param int $courseid Course.
     * @param int $now Time base; the same for both captures.
     * @param array|null $profiles Profiles of the first capture, null to derive them.
     * @return self
     */
    public static function capture(int $courseid, int $now, ?array $profiles = null): self {
        global $DB;
        $snapshot = (new inventory_service())->build_for_course($courseid);
        $structure = course_structure::load($courseid);
        $truncated = false;
        if ($profiles === null) {
            $extractor = new group_profile_extractor();
            $profiles = array_values(array_column($extractor->extract(
                $courseid,
                $snapshot->cms,
                array_filter(array_column($structure->sections, 'availability'))
            ), 'groupids'));
            $truncated = $extractor->is_truncated();
        }

        $facets = ['config' => [], 'reach' => [], 'deadline' => [], 'criterion' => [], 'finding' => [], 'event' => []];
        $criteria = array_values($DB->get_records('course_completion_criteria', ['course' => $courseid], 'id'));
        $facets['config']['0/criteria'] = $criteria ? substr(sha1(json_encode($criteria)), 0, 12) : '';
        $dates = (new date_collector())->collect_grouped_by_cm($snapshot->cms);
        foreach ($snapshot->cms as $cmid => $cm) {
            $facets['config'][$cmid . '/visible'] = (int) $cm->visible;
            $facets['config'][$cmid . '/completion'] = (int) $cm->completion;
            $facets['config'][$cmid . '/restriction'] = $cm->availability ? substr(sha1(
                // Dates of restrictions are own entries below.
                preg_replace('/"t":\s*\d+/', '"t":0', (string) $cm->availability)
            ), 0, 12) : '';
            $facets['config'][$cmid . '/gradepass'] = $structure->meta->cmmeta[$cmid]['gradepass_pct'] ?? null;
            foreach ($dates[$cmid] ?? [] as $entry) {
                $facets['config'][$cmid . '/' . $entry['field']] = (int) $entry['timestamp'];
                if ($entry['source'] !== 'availability') {
                    $facets['deadline'][$cmid . '/' . $entry['field']] = (int) $entry['timestamp'] > $now ? 'ahead' : 'past';
                }
            }
        }

        $service = new activity_evidence_graph_service($structure);
        foreach ($profiles as $groupids) {
            $label = $groupids ? implode('+', $groupids) : '-';
            $graph = $service->build(new hypothetical_profile_context(
                $structure,
                new learner_state($now, [], $groupids),
                $label
            ), ['truncated' => $truncated]);
            foreach (array_keys($structure->cms) as $cmid) {
                $value = $graph->get($cmid)['future_access']['value'] ?? 'unknown';
                $facets['reach'][$cmid . '/' . $label] = $value;
                if (in_array($cmid, $structure->criteriacmids, true)) {
                    $facets['criterion'][$cmid . '/' . $label] = $value;
                }
            }
        }

        $findings = (new consistency_runner())->get_warnings(
            $snapshot->cms,
            new dependency_index($snapshot->cms, $structure->meta->gradeitemmap),
            $dates,
            new group_resolver($courseid),
            get_course($courseid)
        );
        foreach ($findings as $cmid => $issues) {
            foreach ($issues as $issue) {
                $detail = $issue['field'] ?? $issue['depcmid'] ?? $issue['field_deadline'] ?? $issue['groupid'] ?? '';
                $facets['finding'][$cmid . '/' . $issue['type'] . '/' . (is_scalar($detail) ? $detail : '')]
                    = (string) ($issue['severity'] ?? 'warning');
            }
        }

        $events = $DB->get_records_sql(
            "SELECT e.id, cm.id AS cmid, e.eventtype, e.groupid, e.userid, e.timestart
               FROM {event} e
               JOIN {modules} m ON m.name = e.modulename
               JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = e.instance
              WHERE e.courseid = :courseid AND e.userid = 0
           ORDER BY e.id",
            ['courseid' => $courseid]
        );
        foreach ($events as $event) {
            $facets['event'][$event->cmid . '/' . $event->eventtype . ((int) $event->groupid ? '/g' . $event->groupid : '')]
                = (int) $event->timestart;
        }
        return new self($facets, $now, $profiles, $truncated);
    }

    /**
     * Hash of the state: equal for equal courses, time base and profiles.
     *
     * @return string
     */
    public function hash(): string {
        return hash('sha256', json_encode([self::VERSION, $this->now, $this->profiles, $this->facets]));
    }
}
