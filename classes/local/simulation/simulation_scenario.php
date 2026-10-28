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

namespace local_coursectrl\local\simulation;

/**
 * Versioned, course-bound simulation scenario (issue #69).
 *
 * A scenario is the complete hypothetical input of one simulation run: time, group
 * memberships and, per activity, the completion/pass/grade state of the shared state model.
 * It replaces the unbounded GET query that carried the same data before.
 *
 * Serialisation is deterministic (sorted keys) so equal scenarios have equal hashes. The
 * scenario never contains real personal data: it is a teacher's hypothesis.
 *
 * Format (version 1):
 *   {"version":1,"state_version":2,"courseid":2,"timestamp":1767225600,
 *    "groupids":[3],"groupingids":[1],"revision":"1767000000",
 *    "cms":{"14":{"completed":true,"passed":true,"grade":80}}}
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class simulation_scenario {
    /** @var int Scenario format version. */
    public const VERSION = 1;

    /** @var int Maximum accepted JSON payload size in bytes. */
    public const MAX_PAYLOAD_BYTES = 1048576;

    /** @var int Course id the scenario is bound to. */
    public readonly int $courseid;

    /** @var int Simulated timestamp. */
    public readonly int $timestamp;

    /** @var int[] Simulated group ids (sorted). */
    public readonly array $groupids;

    /** @var int[] Simulated grouping ids (sorted). */
    public readonly array $groupingids;

    /** @var array<int, array> Normalised state per cmid (sorted by cmid). */
    public readonly array $cms;

    /** @var string Course structure revision the scenario was created for. */
    public readonly string $revision;

    /**
     * Constructor. Use from_payload() for untrusted input.
     *
     * @param int $courseid Course id.
     * @param int $timestamp Simulated timestamp.
     * @param int[] $groupids Group ids.
     * @param int[] $groupingids Grouping ids.
     * @param array $cms State per cmid.
     * @param string $revision Course structure revision.
     */
    public function __construct(
        int $courseid,
        int $timestamp,
        array $groupids,
        array $groupingids,
        array $cms,
        string $revision
    ) {
        $groupids = array_values(array_unique(array_map('intval', $groupids)));
        sort($groupids);
        $groupingids = array_values(array_unique(array_map('intval', $groupingids)));
        sort($groupingids);
        ksort($cms);
        $this->courseid = $courseid;
        $this->timestamp = $timestamp;
        $this->groupids = $groupids;
        $this->groupingids = $groupingids;
        $this->cms = array_map([simulation_state_model::class, 'coerce'], $cms);
        $this->revision = $revision;
    }

    /**
     * Build a validated scenario from an untrusted payload.
     *
     * Nothing is dropped silently: removed activities, foreign groups and normalised
     * contradictions are returned as notices and conflicts.
     *
     * @param array $payload Decoded payload (format above, version may be missing for form input).
     * @param int $courseid Course the request belongs to.
     * @param array $cmmeta cmid => state meta for every activity of the course.
     * @param int[] $validgroupids Group ids of the course.
     * @param int[] $validgroupingids Grouping ids of the course.
     * @param string $revision Current course structure revision.
     * @param array|null $groupinggroups Grouping id => group ids; when given, groupings are derived
     *                                   from the groups and other grouping ids are reported (issue #66).
     * @return array{scenario: ?self, errors: string[], notices: array[], conflicts: array[]}
     */
    public static function from_payload(
        array $payload,
        int $courseid,
        array $cmmeta,
        array $validgroupids,
        array $validgroupingids,
        string $revision,
        ?array $groupinggroups = null
    ): array {
        $errors = [];
        $notices = [];
        $conflicts = [];

        $version = (int) ($payload['version'] ?? self::VERSION);
        if ($version !== self::VERSION) {
            return ['scenario' => null, 'errors' => ['scenario_version'], 'notices' => [], 'conflicts' => []];
        }
        if (isset($payload['courseid']) && (int) $payload['courseid'] !== $courseid) {
            return ['scenario' => null, 'errors' => ['scenario_course'], 'notices' => [], 'conflicts' => []];
        }
        $timestamp = (int) ($payload['timestamp'] ?? 0);
        if ($timestamp <= 0 || $timestamp > 4102444800) {
            $errors[] = 'scenario_timestamp';
        }
        if (isset($payload['revision']) && (string) $payload['revision'] !== $revision) {
            $notices[] = ['code' => 'scenario_revision_changed'];
        }

        $groupids = self::filter_ids($payload['groupids'] ?? [], $validgroupids, 'scenario_group_removed', $notices);
        $groupingids = self::filter_ids(
            $payload['groupingids'] ?? [],
            $validgroupingids,
            'scenario_grouping_removed',
            $notices
        );

        if ($groupinggroups !== null) {
            $derived = [];
            foreach ($groupinggroups as $groupingid => $members) {
                if (array_intersect(array_map('intval', $members), $groupids)) {
                    $derived[] = (int) $groupingid;
                }
            }
            foreach (array_diff($groupingids, $derived) as $id) {
                $notices[] = ['code' => 'scenario_grouping_not_derived', 'id' => (int) $id];
            }
            $groupingids = $derived;
        }

        $rawcms = $payload['cms'] ?? [];
        if (!is_array($rawcms)) {
            $errors[] = 'scenario_cms';
            $rawcms = [];
        }
        if (count($rawcms) > count($cmmeta)) {
            $errors[] = 'scenario_too_large';
        }
        $cms = [];
        foreach ($rawcms as $cmid => $raw) {
            $cmid = (int) $cmid;
            if (!isset($cmmeta[$cmid])) {
                $notices[] = ['code' => 'scenario_cm_removed', 'cmid' => $cmid];
                continue;
            }
            if (!is_array($raw)) {
                $errors[] = 'scenario_cms';
                continue;
            }
            $parsed = simulation_state_model::parse_grade($raw['grade'] ?? null);
            if (!$parsed['valid']) {
                $conflicts[] = ['cmid' => $cmid, 'field' => 'grade', 'from' => null, 'to' => null,
                    'rule' => 'grade_invalid'];
            } else if ($parsed['clamped']) {
                $conflicts[] = ['cmid' => $cmid, 'field' => 'grade', 'from' => null, 'to' => $parsed['value'],
                    'rule' => 'grade_clamped'];
            }
            $state = [
                'completed' => !empty($raw['completed']),
                'passed' => !empty($raw['passed']),
                'grade' => $parsed['valid'] ? $parsed['value'] : null,
            ];
            $normalised = simulation_state_model::normalise($state, $cmmeta[$cmid]);
            foreach ($normalised['conflicts'] as $conflict) {
                $conflicts[] = ['cmid' => $cmid] + $conflict;
            }
            $cms[$cmid] = $normalised['state'];
        }

        if (!empty($errors)) {
            return ['scenario' => null, 'errors' => array_values(array_unique($errors)),
                'notices' => $notices, 'conflicts' => $conflicts];
        }
        return [
            'scenario' => new self($courseid, $timestamp, $groupids, $groupingids, $cms, $revision),
            'errors' => [],
            'notices' => $notices,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Deterministic array form.
     *
     * @return array
     */
    public function to_array(): array {
        $cms = [];
        foreach ($this->cms as $cmid => $state) {
            $cms[(string) $cmid] = $state;
        }
        return [
            'version' => self::VERSION,
            'state_version' => simulation_state_model::VERSION,
            'courseid' => $this->courseid,
            'timestamp' => $this->timestamp,
            'groupids' => $this->groupids,
            'groupingids' => $this->groupingids,
            'revision' => $this->revision,
            'cms' => (object) $cms,
        ];
    }

    /**
     * Deterministic JSON form.
     *
     * @return string
     */
    public function to_json(): string {
        return json_encode($this->to_array(), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Stable hash of the scenario content.
     *
     * @return string
     */
    public function hash(): string {
        return sha1($this->to_json());
    }

    /**
     * Learner state for the rule engine.
     *
     * @param array $cmmeta cmid => state meta.
     * @return learner_state
     */
    public function to_learner_state(array $cmmeta): learner_state {
        $completions = [];
        $grades = [];
        foreach ($this->cms as $cmid => $state) {
            $completion = simulation_state_model::completion_state($state, $cmmeta[$cmid] ?? []);
            if ($completion !== null) {
                $completions[$cmid] = $completion;
            }
            if ($state['grade'] !== null) {
                $grades[$cmid] = $state['grade'];
            }
        }
        return new learner_state($this->timestamp, $completions, $this->groupids, $this->groupingids, $grades);
    }

    /**
     * State of one activity (empty state when not set).
     *
     * @param int $cmid Course module id.
     * @return array
     */
    public function get_cm_state(int $cmid): array {
        return $this->cms[$cmid] ?? simulation_state_model::empty_state();
    }

    /**
     * Keep only ids that belong to the course and report the others.
     *
     * @param mixed $raw Raw id list.
     * @param int[] $valid Valid ids.
     * @param string $code Notice code for removed ids.
     * @param array $notices Notice list, modified in place.
     * @return int[]
     */
    private static function filter_ids($raw, array $valid, string $code, array &$notices): array {
        $validset = array_flip(array_map('intval', $valid));
        $ids = [];
        foreach ((array) $raw as $id) {
            $id = (int) $id;
            if ($id <= 0) {
                continue;
            }
            if (!isset($validset[$id])) {
                $notices[] = ['code' => $code, 'id' => $id];
                continue;
            }
            $ids[] = $id;
        }
        return $ids;
    }
}
