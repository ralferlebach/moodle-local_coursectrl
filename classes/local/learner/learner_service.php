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
use local_coursectrl\local\calendar\institutional_calendar;
use local_coursectrl\local\contract\learner_signal_provider;
use local_coursectrl\local\evidence\activity_evidence_graph_service;
use local_coursectrl\local\evidence\course_structure;
use local_coursectrl\local\evidence\evidence_graph;
use local_coursectrl\local\evidence\real_learner_context;
use local_coursectrl\local\inventory\inventory_service;
use local_coursectrl\local\inventory\section_names;
use local_coursectrl\local\navigation\activity_links;
use local_coursectrl\local\provider\core_completion_provider;
use local_coursectrl\local\reminder\reminders;

/**
 * Learner service consumed by Learn Tip (local #58, #61, Learn Tip #2, #8).
 *
 * Built only on the shared evidence graph with the real learner context: access from core,
 * completion from completion_info, grades from the gradebook with hidden grades redacted.
 * The result describes only the current user's own data and only activities the user can
 * see on the course page. No points, ranks or invented progress values.
 *
 * Nothing is cached: the answer holds personal data and depends on the time.
 */
final class learner_service {
    /** @var int Version of the response contract. */
    public const API_VERSION = 2;

    /** @var int A completion is mentioned as "just done" for this long. */
    private const RECENT = 15 * MINSECS;

    /** @var int Longest activity (time limit in seconds) that counts as a short step. */
    private const SHORT_STEP = 10 * MINSECS;

    /** @var string[] Date fields that are deadlines for the learner, for modules without a provider. */
    private const DEADLINE_FIELDS = ['duedate', 'cutoffdate', 'timeclose', 'deadline', 'closedate', 'submissionend',
        'timedue', 'closesubmissionfrom', 'assesstimefinish', 'timeavailableto'];

    /** @var string[] Reasons shown to the learner, by ranking signal. */
    private const REASONS = ['recovery_possible' => 'retry', 'urgency' => 'due_soon', 'completion_required' => 'criterion',
        'goal_relevance' => 'goal', 'learning_need' => 'learning_need', 'unlock_impact' => 'unlocks',
        'short_step' => 'short_step', 'milestone' => 'milestone'];

    /** @var signal_collector Signals of other subsystems and plugins. */
    private signal_collector $signals;

    /** @var institutional_calendar Calendar of the institution. */
    private institutional_calendar $calendar;

    /**
     * Constructor.
     *
     * @param signal_collector|null $signals Signals (tests).
     * @param institutional_calendar|null $calendar Calendar of the institution (tests).
     */
    public function __construct(?signal_collector $signals = null, ?institutional_calendar $calendar = null) {
        $this->signals = $signals ?? new signal_collector();
        $this->calendar = $calendar ?? new institutional_calendar();
    }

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
        $nodes = $graph->nodes(evidence_graph::FILTER_ALL_VISIBLE);
        $deadlines = $this->deadlines($structure, $nodes, $now);
        $modinfo = get_fast_modinfo($courseid, $userid);
        $timezone = \core_date::get_user_timezone_object(\core_user::get_user($userid, '*', MUST_EXIST));
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($timezone)->format('Y-m-d');
        $choices = new course_choices($courseid, $userid);
        $signals = $this->relevant_signals(
            $this->signals->collect($courseid, $userid, array_keys($nodes), $now),
            $nodes
        );

        $links = [];
        $activities = [];
        $reachable = $graph->nodes(evidence_graph::FILTER_STILL_REACHABLE);
        $open = $graph->nodes(evidence_graph::FILTER_STILL_OPEN);
        foreach ($nodes as $cmid => $node) {
            $cm = $modinfo->get_cm($cmid);
            $links[$cmid] = activity_links::for_cm($cm);
            $activities[] = [
                'cmid' => $cmid,
                'name' => format_string($cm->name, true, ['context' => $cm->context, 'escape' => false]),
                'modname' => $cm->modname,
                'url' => $links[$cmid]['view'],
                'positionurl' => $links[$cmid]['position'],
                'sectionnum' => (int) $cm->sectionnum,
                'sectionname' => section_names::plain($courseid, $cm->get_section_info()),
                'available' => (bool) $node['access_now']['accessible'],
                'opens_later' => !$node['access_now']['accessible'] && $node['future_access']['value'] === 'later',
                'completion' => self::completion_state($node),
                'grade' => self::grade_state($node),
                'outcome' => evidence_graph::outcome($node),
                'deadline' => $deadlines[$cmid] ?? null,
                'still_reachable' => isset($reachable[$cmid]),
                'still_open' => isset($open[$cmid]),
                'status' => $this->public_status($graph->status($cmid), $modinfo),
            ];
        }

        $study = new study_days(time_preferences::load($userid), $this->calendar, $timezone);
        $candidates = [];
        $plans = [];
        $aside = array_flip($choices->get_aside($today));
        $short = $choices->wants_short_step($today);
        foreach (array_keys($open) as $order => $cmid) {
            $node = $nodes[$cmid];
            $deadline = $deadlines[$cmid] ?? null;
            $plans[$cmid] = $deadline !== null ? $study->plan($now, $deadline) : null;
            $limit = $node['time']['limit'];
            $goals = array_column(self::of_type($signals[$cmid] ?? [], learner_signal_provider::TYPE_GOAL), 'goalid');
            $needs = self::of_type($signals[$cmid] ?? [], learner_signal_provider::TYPE_NEED);
            $candidates[$cmid] = [
                'known' => evidence_graph::actionability($node) === 'yes',
                'aside' => isset($aside[$cmid]),
                'order' => $order,
                'deadline' => $deadline,
                'days' => $plans[$cmid]['days'] ?? null,
                'recovery_possible' => evidence_graph::outcome($node) === evidence_graph::OUTCOME_FAILED_RECOVERABLE
                    && $node['recovery']['status'] === \local_coursectrl\local\evidence\recovery::POSSIBLE,
                'completion_required' => !empty($node['is_criterion']),
                'goal_relevance' => $choices->get_goal() > 0 && in_array($choices->get_goal(), $goals, true),
                // An uncertain need counts half.
                'learning_need' => $needs ? max(array_map(
                    fn ($need) => $need['value'] * ($need['confidence'] === 'high' ? 1 : 0.5),
                    $needs
                )) : 0.0,
                'unlock_impact' => count($node['unlock_impact']['direct']) + count($node['unlock_impact']['indirect']),
                'short_step' => $short && $limit !== null && $limit <= self::SHORT_STEP,
                'milestone' => (bool) self::of_type($signals[$cmid] ?? [], learner_signal_provider::TYPE_MILESTONE),
            ];
        }
        $tips = [];
        foreach (array_slice(ranker::rank($candidates), 0, 2, true) as $cmid => $rank) {
            $tips[] = $this->tip(
                $modinfo->get_cm($cmid),
                $nodes[$cmid],
                $candidates[$cmid],
                $rank,
                $plans[$cmid],
                $signals[$cmid] ?? [],
                $links,
                $modinfo
            ) + ['reminder' => $this->reminder($userid, $cmid)];
        }

        $counts = ['total' => count($activities), 'succeeded' => 0, 'open' => count($open), 'locked' => 0];
        foreach ($activities as $activity) {
            $counts['succeeded'] += (int) ($activity['outcome'] === evidence_graph::OUTCOME_SUCCEEDED);
            $counts['locked'] += (int) !$activity['available'];
        }
        return [
            'version' => self::API_VERSION,
            'courseid' => $courseid,
            'timegenerated' => $now,
            // Core's own record, never derived from the activities (#46).
            'coursecompletion' => (new core_completion_provider())->get_course_state($courseid, $userid),
            'tip' => $tips[0] ?? null,
            'alternative' => $tips[1] ?? null,
            'activities' => $activities,
            'counts' => $counts,
            'progress' => self::progress($nodes),
            'recent' => $this->recent($nodes, $userid, $now, $modinfo),
            'goals' => self::goals($signals, $choices->get_goal()),
            // Lead times (hours) the learner can choose for a reminder.
            'leads' => array_map(fn ($seconds) => intdiv($seconds, HOURSECS), reminders::get_leads()),
            'choices' => ['short' => $short, 'aside' => count(array_intersect_key($aside, $nodes))],
        ];
    }

    /**
     * Next deadlines of the visible activities, for reminders and calendar feeds (#60).
     *
     * @param int $courseid Course id.
     * @param int $userid Learner.
     * @param int $now Time base.
     * @return array[] cmid => name, course, deadline (int|null), done (bool), url. No results of any kind.
     */
    public function get_deadlines(int $courseid, int $userid, int $now): array {
        $structure = course_structure::load($courseid);
        $graph = (new activity_evidence_graph_service($structure))->build(
            new real_learner_context($structure, $userid, $now)
        );
        $nodes = $graph->nodes(evidence_graph::FILTER_ALL_VISIBLE);
        $deadlines = $this->deadlines($structure, $nodes, $now);
        $modinfo = get_fast_modinfo($courseid, $userid);
        $course = $modinfo->get_course();
        $context = \context_course::instance($courseid);
        $shortname = format_string($course->shortname, true, ['context' => $context, 'escape' => false]);
        $result = [];
        foreach ($nodes as $cmid => $node) {
            $cm = $modinfo->get_cm($cmid);
            $result[$cmid] = [
                'name' => format_string($cm->name, true, ['context' => $cm->context, 'escape' => false]),
                'course' => $shortname,
                'deadline' => $deadlines[$cmid] ?? null,
                // Only a goal that is certainly reached; an undisclosed result keeps the entry.
                'done' => evidence_graph::fulfilled($node) === 'yes',
                'url' => activity_links::for_cm($cm)['position'],
            ];
        }
        return $result;
    }

    /**
     * One recommendation with its reasons.
     *
     * @param \cm_info $cm Activity.
     * @param array $node Evidence node.
     * @param array $facts Facts the ranking used.
     * @param array $rank Ranking result.
     * @param array|null $plan Plan until the deadline.
     * @param array[] $signals Signals of the activity.
     * @param array[] $links Links by cmid.
     * @param \course_modinfo $modinfo Course as the learner sees it.
     * @return array
     */
    private function tip(
        \cm_info $cm,
        array $node,
        array $facts,
        array $rank,
        ?array $plan,
        array $signals,
        array $links,
        \course_modinfo $modinfo
    ): array {
        $reasons = [];
        foreach (array_keys($rank['signals']) as $signal) {
            if (count($reasons) === 2) {
                break;
            }
            $labels = array_column(self::of_type($signals, $signal), 'label');
            $value = 0;
            if ($signal === 'unlock_impact') {
                $value = $facts['unlock_impact'];
                // Name what becomes accessible; only activities the learner sees are in the graph.
                $first = $node['unlock_impact']['direct'][0] ?? null;
                $labels = $first !== null ? [format_string(
                    $modinfo->get_cm($first)->name,
                    true,
                    ['context' => $modinfo->get_cm($first)->context, 'escape' => false]
                )] : [];
            } else if ($signal === 'urgency') {
                $value = (int) $facts['deadline'];
            } else if ($signal === 'short_step') {
                $value = (int) ceil($node['time']['limit'] / MINSECS);
            } else if ($signal === 'learning_need') {
                // The strongest need gives the name; 1 when it is certain.
                $needs = self::of_type($signals, $signal);
                $strength = fn (array $need): array => [$need['confidence'] === 'high', $need['value']];
                usort($needs, fn ($a, $b) => $strength($b) <=> $strength($a));
                $value = (int) ($needs[0]['confidence'] === 'high');
                $labels = [$needs[0]['label']];
            }
            $reasons[] = ['code' => self::REASONS[$signal], 'value' => $value, 'label' => $labels[0] ?? ''];
        }
        if (!$reasons) {
            $reasons[] = ['code' => 'next_in_course', 'value' => 0, 'label' => ''];
        }
        $points = [];
        foreach ($rank['signals'] as $signal => $number) {
            $points[] = ['signal' => $signal, 'points' => $number];
        }
        return [
            'cmid' => (int) $cm->id,
            'name' => format_string($cm->name, true, ['context' => $cm->context, 'escape' => false]),
            'modname' => $cm->modname,
            'url' => $links[(int) $cm->id]['view'],
            'positionurl' => $links[(int) $cm->id]['position'],
            // Version 1 field: the first reason.
            'reason' => $reasons[0]['code'],
            'reasons' => $reasons,
            'deadline' => $facts['deadline'],
            'unlocks' => $facts['unlock_impact'],
            'minutes' => $node['time']['limit'] !== null ? (int) ceil($node['time']['limit'] / MINSECS) : null,
            'certain' => $facts['known'],
            'aside' => $facts['aside'],
            'plan' => $plan,
            'ranking' => $points,
        ];
    }

    /**
     * Reminder the learner set for an activity.
     *
     * @param int $userid Learner.
     * @param int $cmid Activity.
     * @return array|null status and time (planned or sent)
     */
    private function reminder(int $userid, int $cmid): ?array {
        global $DB;
        $record = $DB->get_record(reminders::TABLE, ['userid' => $userid, 'cmid' => $cmid]);
        return $record ? ['status' => $record->status,
            'time' => (int) ($record->status === reminders::SENT ? $record->timesent : $record->timeplanned)] : null;
    }

    /**
     * Signals that make sense in the learner's situation.
     *
     * A milestone is dropped when another activity it needs is not visible, finally failed or can
     * never be opened: nothing out of reach is held out.
     *
     * @param array[] $signals Signals by cmid.
     * @param array[] $nodes Evidence nodes.
     * @return array[]
     */
    private function relevant_signals(array $signals, array $nodes): array {
        foreach ($signals as $cmid => $list) {
            $signals[$cmid] = array_values(array_filter($list, function (array $signal) use ($nodes): bool {
                foreach ($signal['requires'] as $required) {
                    $node = $nodes[$required] ?? null;
                    if (
                        $node === null || evidence_graph::outcome($node) === evidence_graph::OUTCOME_FAILED_FINAL
                            || (!$node['access_now']['accessible'] && $node['future_access']['value'] === 'never')
                    ) {
                        return false;
                    }
                }
                return true;
            }));
        }
        return $signals;
    }

    /**
     * Signals of one type.
     *
     * @param array[] $signals Signals.
     * @param string $type Type.
     * @return array[]
     */
    private static function of_type(array $signals, string $type): array {
        return array_values(array_filter($signals, fn ($signal) => $signal['type'] === $type));
    }

    /**
     * Status of an activity (#61) with names instead of the internal parameters of the blockers.
     *
     * @param array $status Status of the graph.
     * @param \course_modinfo $modinfo Course as the learner sees it.
     * @return array
     */
    private function public_status(array $status, \course_modinfo $modinfo): array {
        $reasons = [];
        foreach ($status['blocking_reasons'] as $reason) {
            $cmid = isset($reason['cmid']) && is_int($reason['cmid']) && $reason['cmid'] > 0 ? $reason['cmid'] : 0;
            $name = $cmid > 0 && isset($modinfo->cms[$cmid]) ? $modinfo->cms[$cmid] : null;
            $reasons[] = [
                'code' => (string) ($reason['code'] ?? 'access.' . $reason['type']),
                'cmid' => $name !== null ? $cmid : 0,
                'name' => $name !== null ? format_string($name->name, true, ['context' => $name->context, 'escape' => false]) : '',
                'time' => (int) ($reason['threshold'] ?? 0),
            ];
        }
        $status['blocking_reasons'] = $reasons;
        return $status;
    }

    /**
     * Progress towards course completion in activities; no percentage and no estimate.
     *
     * @param array[] $nodes Evidence nodes.
     * @return array total, done and unknown (results that are not published yet)
     */
    private static function progress(array $nodes): array {
        $progress = ['total' => 0, 'done' => 0, 'unknown' => 0];
        foreach ($nodes as $node) {
            if (empty($node['is_criterion'])) {
                continue;
            }
            $progress['total']++;
            $state = evidence_graph::fulfilled($node);
            $progress['done'] += (int) ($state === 'yes');
            $progress['unknown'] += (int) ($state === 'unknown');
        }
        return $progress;
    }

    /**
     * The activity the learner completed last, if that was just now.
     *
     * @param array[] $nodes Evidence nodes.
     * @param int $userid Learner.
     * @param int $now Time base.
     * @param \course_modinfo $modinfo Course as the learner sees it.
     * @return array|null cmid, name and time
     */
    private function recent(array $nodes, int $userid, int $now, \course_modinfo $modinfo): ?array {
        global $DB;
        $done = array_keys(array_filter($nodes, fn ($node) => $node['completion']['completed']
            && evidence_graph::fulfilled($node) === 'yes'));
        if (!$done) {
            return null;
        }
        [$insql, $params] = $DB->get_in_or_equal($done, SQL_PARAMS_NAMED);
        $rows = $DB->get_records_select(
            'course_modules_completion',
            "userid = :userid AND timemodified > :since AND timemodified <= :now AND coursemoduleid $insql",
            $params + ['userid' => $userid, 'since' => $now - self::RECENT, 'now' => $now],
            'timemodified DESC, id DESC',
            'id, coursemoduleid, timemodified',
            0,
            1
        );
        $row = reset($rows);
        if (!$row) {
            return null;
        }
        $cm = $modinfo->get_cm((int) $row->coursemoduleid);
        return ['cmid' => (int) $cm->id, 'name' => format_string($cm->name, true, ['context' => $cm->context, 'escape' => false]),
            'time' => (int) $row->timemodified];
    }

    /**
     * Goals the learner can choose from: only those that activities of the course are linked to.
     *
     * @param array[] $signals Signals by cmid.
     * @param int $chosen Chosen goal.
     * @return array[] id, name, chosen
     */
    private static function goals(array $signals, int $chosen): array {
        $goals = [];
        foreach ($signals as $list) {
            foreach (self::of_type($list, learner_signal_provider::TYPE_GOAL) as $signal) {
                if ($signal['goalid'] > 0 && $signal['label'] !== '') {
                    $goals[$signal['goalid']] = ['id' => $signal['goalid'], 'name' => $signal['label'],
                        'chosen' => $signal['goalid'] === $chosen];
                }
            }
        }
        ksort($goals);
        return array_values($goals);
    }

    /**
     * Completion state for the matrix outline.
     *
     * @param array $node Evidence node.
     * @return string none | incomplete | complete | complete_pass | complete_fail | unknown
     */
    private static function completion_state(array $node): string {
        if ($node['completion']['tracking'] === 'none') {
            return 'none';
        }
        if (!$node['completion']['disclosed']) {
            return 'unknown';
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
     * Next deadline of every activity for this learner.
     *
     * Modules with a provider report the learner's own date, with overrides and extensions; for the
     * others the date of the activity is used. The expected completion date counts as a deadline too.
     *
     * @param course_structure $structure Course structure.
     * @param array[] $nodes Evidence nodes.
     * @param int $now Time base.
     * @return int[] cmid => time.
     */
    private function deadlines(course_structure $structure, array $nodes, int $now): array {
        $dates = [];
        $rest = [];
        foreach ($nodes as $cmid => $node) {
            $dates[$cmid] = [(int) $node['time']['deadline'], (int) $structure->cms[$cmid]['completionexpected']];
            if (!$node['time']['provided']) {
                $rest[$cmid] = true;
            }
        }
        if ($rest) {
            $snapshot = (new inventory_service())->build_for_course($structure->courseid);
            $grouped = (new date_collector())->collect_grouped_by_cm(array_intersect_key($snapshot->cms, $rest));
            foreach ($grouped as $cmid => $entries) {
                foreach ($entries as $entry) {
                    if (in_array($entry['field'] ?? '', self::DEADLINE_FIELDS, true)) {
                        $dates[(int) $cmid][] = (int) ($entry['timestamp'] ?? 0);
                    }
                }
            }
        }
        $next = [];
        foreach ($dates as $cmid => $times) {
            $times = array_filter($times, fn ($time) => $time > $now);
            if ($times) {
                $next[$cmid] = min($times);
            }
        }
        return $next;
    }
}
