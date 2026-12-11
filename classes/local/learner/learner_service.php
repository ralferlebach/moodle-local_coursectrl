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
 * Read-only learner view: own progress and a next-step recommendation.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use local_coursectrl\local\analysis\date_collector;
use local_coursectrl\local\evidence\activity_evidence_graph_service;
use local_coursectrl\local\evidence\course_structure;
use local_coursectrl\local\evidence\evidence_graph;
use local_coursectrl\local\evidence\real_learner_context;
use local_coursectrl\local\inventory\inventory_service;

/**
 * Learner service consumed by Learn Tip (local #61, Learn Tip #2/#8).
 *
 * Built only on the shared evidence graph with the real learner context: access from core,
 * completion from completion_info, grades from the gradebook with hidden grades redacted.
 * The result describes only the current user's own data and only activities the user can
 * see on the course page. No points, ranks or invented progress values.
 */
final class learner_service {
    /** @var int Version of the response contract. */
    public const API_VERSION = 1;

    /** @var string[] Date fields that are deadlines for the learner. */
    private const DEADLINE_FIELDS = ['duedate', 'cutoffdate', 'timeclose', 'deadline', 'closedate', 'submissionend',
        'timedue', 'completionexpected', 'closesubmissionfrom', 'assesstimefinish'];

    /**
     * Overview of the user's own progress in a course.
     *
     * @param int      $courseid Course id.
     * @param int      $userid   The learner (must be the current user in external calls).
     * @param int|null $now      Time base.
     * @return array See get_overview_structure() in the external function.
     */
    public function get_overview(int $courseid, int $userid, ?int $now = null): array {
        $now = $now ?? time();
        $structure = course_structure::load($courseid);
        $graph = (new activity_evidence_graph_service($structure))->build(
            new real_learner_context($structure, $userid, $now)
        );
        $deadlines = $this->deadlines($courseid, $now);
        $modinfo = get_fast_modinfo($courseid, $userid);

        $activities = [];
        $candidates = [];
        foreach ($graph->nodes(evidence_graph::FILTER_ALL_VISIBLE) as $cmid => $node) {
            $cm = $modinfo->get_cm($cmid);
            $outcome = evidence_graph::outcome($node);
            $deadline = $deadlines[$cmid] ?? null;
            $activities[] = [
                'cmid' => $cmid,
                'name' => format_string($cm->name, true, ['context' => $cm->context]),
                'modname' => $cm->modname,
                'url' => $cm->url ? $cm->url->out(false) : '',
                'sectionnum' => (int) $cm->sectionnum,
                'available' => (bool) $node['access_now']['accessible'],
                'opens_later' => !$node['access_now']['accessible'] && $node['future_access']['value'] === 'later',
                'completion' => self::completion_state($node),
                'grade' => self::grade_state($node),
                'outcome' => $outcome,
                'deadline' => $deadline,
            ];
            if (evidence_graph::actionable($node)) {
                $candidates[$cmid] = $this->rank($node, $outcome, $deadline, $now, count($candidates));
            }
        }

        uasort($candidates, fn ($a, $b) => $b['score'] <=> $a['score'] ?: $a['order'] <=> $b['order']);
        $picked = array_slice($candidates, 0, 2, true);
        $tips = [];
        foreach ($picked as $cmid => $rank) {
            $cm = $modinfo->get_cm($cmid);
            $tips[] = [
                'cmid' => $cmid,
                'name' => format_string($cm->name, true, ['context' => $cm->context]),
                'url' => $cm->url ? $cm->url->out(false) : '',
                'reason' => $rank['reason'],
                'deadline' => $rank['deadline'],
                'unlocks' => $rank['unlocks'],
            ];
        }

        $counts = ['total' => count($activities), 'succeeded' => 0, 'open' => count($candidates), 'locked' => 0];
        foreach ($activities as $activity) {
            if ($activity['outcome'] === evidence_graph::OUTCOME_SUCCEEDED) {
                $counts['succeeded']++;
            }
            if (!$activity['available']) {
                $counts['locked']++;
            }
        }

        return [
            'version' => self::API_VERSION,
            'courseid' => $courseid,
            'timegenerated' => $now,
            'tip' => $tips[0] ?? null,
            'alternative' => $tips[1] ?? null,
            'activities' => $activities,
            'counts' => $counts,
        ];
    }

    /**
     * Ranking of one actionable activity, with the reason shown to the learner.
     *
     * Order: a failed attempt that can be repeated, then course completion criteria, then
     * what unlocks most, then the nearest deadline, then course order.
     *
     * @param array    $node     Evidence node.
     * @param string   $outcome  Outcome.
     * @param int|null $deadline Next deadline.
     * @param int      $now      Time base.
     * @param int      $order    Course order index.
     * @return array{score: int, order: int, reason: string, deadline: ?int, unlocks: int}
     */
    private function rank(array $node, string $outcome, ?int $deadline, int $now, int $order): array {
        $unlocks = count($node['unlock_impact']['direct']) + count($node['unlock_impact']['indirect']);
        $score = 0;
        $reason = 'next_in_course';
        if ($deadline !== null && $deadline - $now <= 7 * DAYSECS) {
            $score += 400;
            $reason = 'due_soon';
        }
        if ($unlocks > 0) {
            $score += 100 + min(99, $unlocks);
            if ($reason === 'next_in_course') {
                $reason = 'unlocks';
            }
        }
        if (!empty($node['is_criterion'])) {
            $score += 1000;
            if ($reason === 'next_in_course') {
                $reason = 'criterion';
            }
        }
        if ($outcome === evidence_graph::OUTCOME_FAILED_RECOVERABLE) {
            $score += 2000;
            $reason = 'retry';
        }
        if ($deadline !== null && $reason === 'next_in_course') {
            $score += 10;
        }
        return ['score' => $score, 'order' => $order, 'reason' => $reason, 'deadline' => $deadline, 'unlocks' => $unlocks];
    }

    /**
     * Completion state for the matrix outline.
     *
     * @param array $node Evidence node.
     * @return string none | incomplete | complete | complete_pass | complete_fail
     */
    private static function completion_state(array $node): string {
        if ($node['completion']['tracking'] === 'none') {
            return 'none';
        }
        return match ($node['completion']['state']) {
            1 => 'complete',
            2 => 'complete_pass',
            3 => 'complete_fail',
            default => 'incomplete',
        };
    }

    /**
     * Grade state for the matrix fill (already redacted for hidden grades).
     *
     * @param array $node Evidence node.
     * @return string none | pending | passed | failed | graded | hidden
     */
    private static function grade_state(array $node): string {
        return match ($node['grade']['status']) {
            'not_graded' => 'none',
            'pending' => 'pending',
            'received_passed' => 'passed',
            'received_failed' => 'failed',
            'received_unknown_pass_status' => 'graded',
            default => 'hidden',
        };
    }

    /**
     * Next upcoming deadline per activity.
     *
     * @param int $courseid Course id.
     * @param int $now      Time base.
     * @return array<int, int>
     */
    private function deadlines(int $courseid, int $now): array {
        $snapshot = (new inventory_service())->build_for_course($courseid);
        $out = [];
        foreach ((new date_collector())->collect_grouped_by_cm($snapshot->cms) as $cmid => $entries) {
            foreach ($entries as $entry) {
                $ts = (int) ($entry['timestamp'] ?? 0);
                if ($ts > $now && in_array($entry['field'] ?? '', self::DEADLINE_FIELDS, true)) {
                    $out[(int) $cmid] = isset($out[(int) $cmid]) ? min($out[(int) $cmid], $ts) : $ts;
                }
            }
        }
        return $out;
    }
}
