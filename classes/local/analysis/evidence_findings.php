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

namespace local_coursectrl\local\analysis;

use local_coursectrl\local\evidence\activity_evidence_graph_service;
use local_coursectrl\local\evidence\completion_model;
use local_coursectrl\local\evidence\course_structure;
use local_coursectrl\local\evidence\evidence_graph;
use local_coursectrl\local\evidence\hypothetical_profile_context;
use local_coursectrl\local\simulation\learner_state;
use local_coursectrl\local\simulation\simulation_scenario;

/**
 * Deep analysis on the shared evidence graph (issue #71).
 *
 * For every hypothetical group profile two learners are analysed:
 *  - constructive: starts without progress and passes everything it can reach,
 *  - critical: fails every activity with a pass grade and uses up all attempts.
 * An activity that the constructive learner can never reach is a structural blockage
 * ("confirmed" when the profile set is complete and no unknown rule is involved). If only the
 * critical learner is blocked, the finding is "conditional" (it depends on performance). An
 * activity reachable for some profiles only is a group conflict; it is reported when it matters
 * (course completion criterion, or nobody with a group can reach it).
 *
 * Findings carry the five questions, the blocking conditions, the root cause with the affected
 * downstream activities, a witness scenario for the simulation and concrete actions. They carry
 * no probability: structural checks are certain, conditional or unknown, nothing in between.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class evidence_findings {
    /** @var string Status: proven for the analysed profiles. */
    public const STATUS_CONFIRMED = 'confirmed';

    /** @var string Status: depends on performance, group membership or incomplete coverage. */
    public const STATUS_CONDITIONAL = 'conditional';

    /** @var string Status: a rule could not be decided. */
    public const STATUS_UNKNOWN = 'unknown';

    /** @var string Status: informational, no blockage. */
    public const STATUS_NOT_APPLICABLE = 'not_applicable';

    /** @var string[] Case classes. */
    public const CASE_CLASSES = ['timing_deadlock', 'impossible_prerequisite', 'group_conflict', 'deadline_too_early',
        'impossible_completion_criterion', 'retake_exhausted', 'unknown_behavior'];

    /** @var int Attempts assumed used by the critical learner. */
    private const ALL_ATTEMPTS = 1000;

    /** @var course_structure Structure. */
    private course_structure $structure;

    /** @var activity_evidence_graph_service Engine. */
    private activity_evidence_graph_service $service;

    /**
     * Constructor.
     *
     * @param course_structure $structure Course structure.
     */
    public function __construct(course_structure $structure) {
        $this->structure = $structure;
        $this->service = new activity_evidence_graph_service($structure);
    }

    /**
     * Analyse a course over a set of hypothetical group profiles.
     *
     * @param array[] $profiles Profiles: ['groupids' => int[], 'label' => string].
     * @param bool $truncated Whether the profile set was capped (incomplete coverage).
     * @param int $now Time base.
     * @return array{findings: array[], coverage: array}
     */
    public function analyse(array $profiles, bool $truncated, int $now): array {
        if (empty($profiles)) {
            $profiles = [['groupids' => [], 'label' => group_profile_extractor::NO_GROUPS]];
        }
        $runs = [];
        foreach (array_values($profiles) as $index => $profile) {
            $groupids = array_map('intval', (array) ($profile['groupids'] ?? []));
            $label = (string) ($profile['label'] ?? implode('+', $groupids));
            $options = ['truncated' => $truncated, 'profile_count' => count($profiles)];
            $constructive = $this->service->build(new hypothetical_profile_context(
                $this->structure,
                new learner_state($now, [], $groupids),
                $label
            ), $options);
            [$completions, $grades, $attempts] = $this->critical_state($constructive);
            $critical = $this->service->build(new hypothetical_profile_context(
                $this->structure,
                new learner_state($now, $completions, $groupids, [], $grades),
                $label,
                $attempts
            ), $options);
            $runs[$index] = ['groupids' => $groupids, 'label' => $label, 'constructive' => $constructive,
                'critical' => $critical];
        }

        $findings = [];
        $rootof = [];
        foreach ($this->structure->cms as $cmid => $cm) {
            if (!$cm['visible'] || $cm['modname'] === 'subsection' && !$this->has_children($cmid)) {
                continue;
            }
            $finding = $this->finding_for($cmid, $runs, $truncated, $now);
            if ($finding !== null) {
                $findings[$cmid] = $finding;
            }
        }
        // Fold activities that are only blocked by another blocked activity into its root finding.
        foreach ($findings as $cmid => $finding) {
            $root = $this->root_of($cmid, $findings, []);
            if ($root !== $cmid) {
                $rootof[$cmid] = $root;
            }
        }
        foreach ($rootof as $cmid => $root) {
            $findings[$root]['cascade_cmids'][] = $cmid;
            if (!empty($findings[$cmid]['completion_block'])) {
                $findings[$root]['affects_criterion'] = true;
            }
            unset($findings[$cmid]);
        }
        foreach ($findings as $cmid => $finding) {
            $findings[$cmid]['cascade_cmids'] = array_values(array_unique($finding['cascade_cmids']));
            $findings[$cmid]['cascade_count'] = count($findings[$cmid]['cascade_cmids']);
            $findings[$cmid]['affected_count'] = 1 + $findings[$cmid]['cascade_count'];
            if (!empty($findings[$cmid]['affects_criterion']) && $finding['status'] === self::STATUS_CONFIRMED) {
                $findings[$cmid]['severity'] = 'error';
            }
            $findings[$cmid]['score'] = self::score($findings[$cmid]);
        }
        $findings = array_values($findings);
        $findings = array_merge($findings, $this->criterion_findings($runs, $truncated), $this->deadline_findings($runs));

        return [
            'findings' => $findings,
            'coverage' => [
                'profiles' => count($runs),
                'profile_labels' => array_column($runs, 'label'),
                'truncated' => $truncated,
                'time_base' => $now,
                'activities' => count($this->structure->cms),
            ],
        ];
    }

    /**
     * Completion states, grades and attempts of the critical learner: everything reachable with a
     * pass grade is failed with all attempts used.
     *
     * @param evidence_graph $constructive Constructive graph.
     * @return array{0: array, 1: array, 2: array}
     */
    private function critical_state(evidence_graph $constructive): array {
        $completions = [];
        $grades = [];
        $attempts = [];
        foreach ($constructive->nodes(evidence_graph::FILTER_STILL_REACHABLE) as $cmid => $node) {
            if ($node['grade']['gradepass_pct'] === null) {
                continue;
            }
            if ($node['completion']['tracking'] !== 'none') {
                $completions[$cmid] = 3;
            }
            $grades[$cmid] = 0.0;
            $attempts[$cmid] = self::ALL_ATTEMPTS;
        }
        return [$completions, $grades, $attempts];
    }

    /**
     * Whether a subsection activity contains activities.
     *
     * @param int $cmid Subsection cmid.
     * @return bool
     */
    private function has_children(int $cmid): bool {
        foreach ($this->structure->sections as $section) {
            if ((int) ($section['parentcmid'] ?? 0) === $cmid) {
                foreach ($this->structure->cms as $cm) {
                    if ($cm['sectionid'] === $section['id']) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * Finding of one activity across all profiles, or null when it is reachable everywhere.
     *
     * @param int $cmid Course module id.
     * @param array $runs Profile runs.
     * @param bool $truncated Profile set capped.
     * @param int $now Time base.
     * @return array|null
     */
    private function finding_for(int $cmid, array $runs, bool $truncated, int $now): ?array {
        $constructiveblocked = [];
        $criticalblocked = [];
        $unknown = [];
        $reachable = [];
        foreach ($runs as $index => $run) {
            $value = $run['constructive']->get($cmid)['future_access']['value'];
            if ($value === 'never') {
                $constructiveblocked[] = $index;
            } else if ($value === 'unknown') {
                $unknown[] = $index;
            } else {
                $reachable[] = $index;
                if ($run['critical']->get($cmid)['future_access']['value'] === 'never') {
                    $criticalblocked[] = $index;
                }
            }
        }
        $criterion = in_array($cmid, $this->structure->criteriacmids, true);
        $grouped = array_filter(array_keys($runs), fn($i) => !empty($runs[$i]['groupids']));

        if (!empty($constructiveblocked) && empty($reachable) && empty($unknown)) {
            // Nobody reaches it.
            $witness = $constructiveblocked[0];
            $mode = 'constructive';
            $status = $truncated ? self::STATUS_CONDITIONAL : self::STATUS_CONFIRMED;
        } else if (!empty($constructiveblocked) && !empty($reachable)) {
            // Group conflict: reported for criteria, or when no profile with groups reaches it.
            $groupedreach = array_intersect($reachable, $grouped);
            if (!$criterion && !empty($groupedreach)) {
                return null;
            }
            $witness = $constructiveblocked[0];
            $mode = 'constructive';
            $status = empty($groupedreach) && !$truncated ? self::STATUS_CONFIRMED : self::STATUS_CONDITIONAL;
        } else if (!empty($unknown) && empty($reachable)) {
            $witness = $unknown[0];
            $mode = 'constructive';
            $status = self::STATUS_UNKNOWN;
        } else if (!empty($criticalblocked)) {
            $witness = $criticalblocked[0];
            $mode = 'critical';
            $status = self::STATUS_CONDITIONAL;
        } else {
            return null;
        }

        $run = $runs[$witness];
        $graph = $run[$mode];
        $node = $graph->get($cmid);
        $codes = $node['evidence'];
        $caseclass = self::classify($codes, $mode, !empty($constructiveblocked) && !empty($reachable));
        if ($status === self::STATUS_UNKNOWN) {
            $caseclass = 'unknown_behavior';
        }
        $severity = match (true) {
            $status === self::STATUS_CONFIRMED && $criterion => 'error',
            $status === self::STATUS_CONFIRMED => 'warning',
            $status === self::STATUS_CONDITIONAL && $criterion => 'warning',
            default => 'notice',
        };
        $chain = $this->prerequisite_chain($cmid, $graph);
        $witnessscenario = $this->witness_scenario($run['groupids'], $mode, $chain, $graph, $now);
        $blocking = $node['future_access']['blocking_reasons'];

        return [
            'type' => 'evidence_blockage',
            'severity' => $severity,
            'status' => $status,
            'case_class' => $caseclass,
            'evidence_code' => 'evidence.' . $caseclass,
            'certainty' => $node['certainty'],
            'cmids' => [$cmid],
            'grademode' => $mode === 'critical' ? 'fail' : 'pass',
            'groupids' => $run['groupids'],
            'profile_label' => $run['label'],
            'profiles_blocked' => count($mode === 'critical' ? $criticalblocked : $constructiveblocked),
            'profiles_total' => count($runs),
            'blocking_reasons' => $blocking,
            'evidence' => $codes,
            'cause' => self::cause($blocking),
            'questions' => [
                'access_now' => $node['access_now']['accessible'],
                'future_access' => $node['future_access']['status'],
                'earliest_ts' => $node['future_access']['earliest_ts'],
                'fulfilled' => false,
                'unlocks' => array_merge($node['unlock_impact']['direct'], $node['unlock_impact']['indirect']),
                'recovery' => $node['recovery']['status'],
            ],
            'journey_steps' => array_map(fn($step) => $step + ['outcome' => $mode === 'critical' ? 3 : 2], $chain),
            'has_steps' => !empty($chain),
            'completion_block' => $criterion,
            'witness_scenario' => $witnessscenario,
            'actions' => self::actions($caseclass),
            'cascade_cmids' => [],
            'cascade_count' => 0,
            'has_escape' => false,
            'escape_type' => 'none',
            'message_key' => 'risk_evidence_' . $caseclass,
            'message_params' => ['profile' => $run['label']],
            'affected_count' => 1,
        ];
    }

    /**
     * Case class from evidence codes.
     *
     * @param string[] $codes Evidence codes.
     * @param string $mode constructive or critical.
     * @param bool $groupdependent Reachable for some profiles but not for others.
     * @return string
     */
    public static function classify(array $codes, string $mode, bool $groupdependent): string {
        $has = fn(string $prefix) => (bool) array_filter($codes, fn($c) => str_starts_with($c, $prefix));
        if ($mode === 'critical' && ($has('recovery.exhausted') || $has('recovery.'))) {
            return 'retake_exhausted';
        }
        if ($has('condition.contradiction')) {
            return 'impossible_prerequisite';
        }
        if ($has('condition.timing_deadlock') || $has('condition.date_passed')) {
            return 'timing_deadlock';
        }
        if (
            $groupdependent || $has('condition.group_') || $has('condition.grouping_missing')
                || $has('condition.grouping_deleted') || $has('condition.grouping_empty')
        ) {
            return 'group_conflict';
        }
        if (
            $has('condition.unsupported') || $has('condition.grouping_unresolved') || $has('recovery.unknown')
                || $has('condition.grade_item_unknown') || $has('condition.previous_unresolved')
        ) {
            return 'unknown_behavior';
        }
        if ($mode === 'critical') {
            return 'retake_exhausted';
        }
        return 'impossible_prerequisite';
    }

    /**
     * Plain-language cause: the most specific blocking condition.
     *
     * @param array $blocking Blocking reasons.
     * @return array{code: string, cmid: ?int, ts: ?int, groupid: ?int}
     */
    private static function cause(array $blocking): array {
        $order = ['condition.contradiction', 'condition.group_deleted', 'condition.grouping_deleted', 'condition.grouping_empty',
            'condition.timing_deadlock', 'condition.date_passed', 'recovery.exhausted', 'prerequisite.no_tracking',
            'prerequisite.missing', 'prerequisite.no_pass_grade', 'prerequisite.already_complete', 'prerequisite.hidden',
            'condition.group_none', 'condition.group_missing', 'condition.grouping_missing', 'prerequisite.unreachable'];
        $best = null;
        $bestrank = PHP_INT_MAX;
        foreach ($blocking as $reason) {
            $rank = array_search($reason['code'] ?? '', $order, true);
            $rank = $rank === false ? count($order) : $rank;
            if ($best === null || $rank < $bestrank) {
                $best = $reason;
                $bestrank = $rank;
            }
        }
        if ($best === null) {
            return ['code' => 'access.hidden', 'cmid' => null, 'ts' => null, 'groupid' => null];
        }
        return [
            'code' => (string) ($best['code'] ?? ('access.' . ($best['type'] ?? 'unknown'))),
            'cmid' => isset($best['cmid']) && is_int($best['cmid']) && $best['cmid'] > 0 ? $best['cmid'] : null,
            'ts' => isset($best['latest']) ? (int) $best['latest'] : (isset($best['threshold']) ? (int) $best['threshold'] : null),
            'earliest' => isset($best['earliest']) ? (int) $best['earliest'] : null,
            'groupid' => isset($best['groupid']) ? (int) $best['groupid'] : (isset($best['groupingid'])
                ? (int) $best['groupingid'] : null),
        ];
    }

    /**
     * Root of a blocked activity: follow "prerequisite unreachable" to the first blocked activity
     * that is blocked for another reason.
     *
     * @param int $cmid Course module id.
     * @param array $findings Findings keyed by cmid.
     * @param array $seen Loop guard.
     * @return int Root cmid.
     */
    private function root_of(int $cmid, array $findings, array $seen): int {
        if (isset($seen[$cmid])) {
            return $cmid;
        }
        $seen[$cmid] = true;
        $finding = $findings[$cmid];
        $others = array_filter($finding['blocking_reasons'], fn($r) => !in_array(
            $r['code'] ?? '',
            ['prerequisite.unreachable', 'prerequisite.completion_pending', 'prerequisite.grade_pending'],
            true
        )
            && ($r['type'] ?? '') !== 'subsection_blocked');
        if (!empty($others)) {
            return $cmid;
        }
        foreach ($finding['blocking_reasons'] as $reason) {
            $target = $reason['cmid'] ?? null;
            if (is_int($target) && isset($findings[$target]) && $findings[$target]['status'] === $finding['status']) {
                return $this->root_of($target, $findings, $seen);
            }
        }
        return $cmid;
    }

    /**
     * Transitive prerequisites of an activity in dependency order (witness path).
     *
     * @param int $cmid Course module id.
     * @param evidence_graph $graph Graph.
     * @return array[] Steps: cmid, cmname, modname, ts, completion_tracking, reachable.
     */
    private function prerequisite_chain(int $cmid, evidence_graph $graph): array {
        $order = [];
        $visit = function (int $id, array $path) use (&$visit, &$order, $graph): void {
            $node = $graph->get($id);
            if ($node === null || isset($path[$id])) {
                return;
            }
            $path[$id] = true;
            foreach ($node['prerequisites'] as $prereq) {
                $visit($prereq['cmid'], $path);
            }
            $order[$id] = $id;
        };
        $visit($cmid, []);
        unset($order[$cmid]);
        $steps = [];
        foreach ($order as $id) {
            $node = $graph->get($id);
            $steps[] = [
                'cmid' => $id,
                'cmname' => $node['name'],
                'modname' => $node['modname'],
                'ts' => (int) ($node['future_access']['earliest_ts'] ?? 0),
                'completion_tracking' => $node['completion']['tracking'] !== 'none' ? 1 : 0,
                'reachable' => $node['future_access']['value'],
                'attempts_exhausted' => $node['recovery']['status'] === 'exhausted',
            ];
        }
        return $steps;
    }

    /**
     * Witness scenario for the interactive simulation: the profile with its reachable
     * prerequisites done (constructive) or failed (critical).
     *
     * @param int[] $groupids Profile groups.
     * @param string $mode constructive or critical.
     * @param array $chain Prerequisite chain.
     * @param evidence_graph $graph Graph.
     * @param int $now Time base.
     * @return array simulation_scenario payload.
     */
    private function witness_scenario(array $groupids, string $mode, array $chain, evidence_graph $graph, int $now): array {
        $cms = [];
        $timestamp = $now;
        foreach ($chain as $step) {
            if (!in_array($step['reachable'], ['pass', 'later'], true)) {
                continue;
            }
            $node = $graph->get($step['cmid']);
            $haspass = $node['grade']['gradepass_pct'] !== null;
            $critical = $mode === 'critical' && $haspass;
            $cms[(string) $step['cmid']] = [
                'completed' => $node['completion']['tracking'] !== 'none',
                'passed' => $haspass && !$critical,
                'grade' => $node['grade']['has_item'] ? ($critical ? 0 : 100) : null,
            ];
            $timestamp = max($timestamp, $step['ts']);
        }
        ksort($cms);
        return ['version' => simulation_scenario::VERSION, 'timestamp' => $timestamp, 'groupids' => $groupids,
            'groupingids' => [], 'cms' => $cms];
    }

    /**
     * Teacher actions in three kinds: course position, view, settings (issue #71, #64).
     *
     * Actions only link to Moodle's own forms; nothing is changed without the teacher.
     *
     * @param string $caseclass Case class.
     * @return array[] ['kind' => position|view|settings, 'key' => string, 'target' => cm|prerequisite|course|groups]
     */
    public static function actions(string $caseclass): array {
        $map = [
            'timing_deadlock' => [['settings', 'adjust_dates', 'cm'], ['view', 'open_timeline', 'course']],
            'impossible_prerequisite' => [['settings', 'edit_restriction', 'cm'], ['settings', 'edit_prerequisite', 'prerequisite'],
                ['position', 'move_activity', 'cm']],
            'group_conflict' => [['settings', 'edit_restriction', 'cm'], ['view', 'review_groups', 'groups']],
            'deadline_too_early' => [['settings', 'adjust_dates', 'cm'], ['view', 'open_timeline', 'course']],
            'impossible_completion_criterion' => [['settings', 'edit_completion', 'course'],
                ['settings', 'edit_restriction', 'cm']],
            'retake_exhausted' => [['settings', 'edit_attempts', 'prerequisite'], ['settings', 'edit_restriction', 'cm']],
            'unknown_behavior' => [['view', 'review_manually', 'cm'], ['settings', 'edit_restriction', 'cm']],
        ];
        return array_map(fn($a) => ['kind' => $a[0], 'key' => $a[1], 'target' => $a[2]], $map[$caseclass] ?? []);
    }

    /**
     * Course completion criteria that cannot be reached.
     *
     * @param array $runs Profile runs.
     * @param bool $truncated Profile set capped.
     * @return array[]
     */
    private function criterion_findings(array $runs, bool $truncated): array {
        $model = $this->structure->completion;
        if ($model === null) {
            if (empty($this->structure->criteriacmids)) {
                return [];
            }
            // Hand-built structures: activity criteria, all required.
            $criteria = array_map(fn (int $cmid) => ['id' => $cmid, 'type' => completion_model::TYPE_ACTIVITY,
                'cmid' => $cmid, 'gradepass' => null], $this->structure->criteriacmids);
            $model = new completion_model(
                true,
                $criteria,
                completion_model::ALL,
                [completion_model::TYPE_ACTIVITY => completion_model::ALL],
                null
            );
        }
        if (!$model->enabled || empty($model->criteria)) {
            return [];
        }
        $failing = [];
        $failingcms = [];
        $unknownprofiles = [];
        foreach ($runs as $index => $run) {
            $activity = function (int $cmid) use ($run): string {
                $node = $run['constructive']->get($cmid);
                $value = $node === null ? 'never' : $node['future_access']['value'];
                if ($value === 'never' || (int) ($this->structure->cms[$cmid]['completion'] ?? 0) === 0) {
                    // Unreachable, or completion not tracked: the criterion can never be met.
                    return completion_model::NO;
                }
                return $value === 'unknown' ? completion_model::UNKNOWN : completion_model::YES;
            };
            $result = $model->evaluate($activity);
            if ($result['value'] === completion_model::NO) {
                $failing[$index] = true;
                foreach ($model->criteria as $criterion) {
                    if ($criterion['cmid'] > 0 && $result['criteria'][$criterion['id']] === completion_model::NO) {
                        $failingcms[$criterion['cmid']] = true;
                    }
                }
            } else if ($result['value'] === completion_model::UNKNOWN) {
                $unknownprofiles[$index] = true;
            }
        }
        if (empty($failing)) {
            if (empty($unknownprofiles)) {
                return [];
            }
            // Not examined or undecidable criteria are never reported as reachable (#46).
            $finding = [
                'type' => 'completion_unknown',
                'severity' => 'notice',
                'status' => self::STATUS_UNKNOWN,
                'case_class' => 'unknown_behavior',
                'evidence_code' => 'evidence.completion_unknown',
                'certainty' => 'uncertain',
                'cmids' => [],
                'grademode' => 'pass',
                'groupids' => [],
                'profiles_blocked' => 0,
                'profiles_total' => count($runs),
                'actions' => [],
                'cascade_cmids' => [],
                'cascade_count' => 0,
                'has_escape' => false,
                'escape_type' => 'none',
                'message_key' => 'risk_completion_unknown',
                'message_params' => ['unknown' => count($unknownprofiles), 'total' => count($runs),
                    'types' => $model->unexamined_types()],
                'affected_count' => 0,
            ];
            $finding['score'] = self::score($finding);
            return [$finding];
        }
        $all = count($failing) === count($runs);
        $status = $all && !$truncated && empty($unknownprofiles) ? self::STATUS_CONFIRMED : self::STATUS_CONDITIONAL;
        $finding = [
            'type' => 'completion_unreachable',
            'severity' => $all ? 'error' : 'warning',
            'status' => $status,
            'case_class' => 'impossible_completion_criterion',
            'evidence_code' => 'evidence.impossible_completion_criterion',
            'certainty' => empty($unknownprofiles) ? 'certain' : 'uncertain',
            'cmids' => array_map('intval', array_keys($failingcms)),
            'grademode' => 'pass',
            'groupids' => [],
            'profiles_blocked' => count($failing),
            'profiles_total' => count($runs),
            'actions' => self::actions('impossible_completion_criterion'),
            'cascade_cmids' => [],
            'cascade_count' => 0,
            'has_escape' => false,
            'escape_type' => 'none',
            'message_key' => 'risk_completion_unreachable',
            'message_params' => ['failing' => count($failing), 'total' => count($runs)],
            'affected_count' => count($failingcms),
        ];
        $finding['score'] = self::score($finding);
        return [$finding];
    }

    /**
     * Expected completion dates before the activity can be opened at all.
     *
     * @param array $runs Profile runs.
     * @return array[]
     */
    private function deadline_findings(array $runs): array {
        $out = [];
        $run = reset($runs);
        foreach ($this->structure->cms as $cmid => $cm) {
            if ($cm['completionexpected'] <= 0 || !$cm['visible']) {
                continue;
            }
            $node = $run['constructive']->get($cmid);
            $earliest = $node['future_access']['earliest_ts'];
            if ($node['future_access']['value'] !== 'later' || $earliest === null || $earliest <= $cm['completionexpected']) {
                continue;
            }
            $finding = [
                'type' => 'deadline_before_access',
                'severity' => 'warning',
                'status' => self::STATUS_CONFIRMED,
                'case_class' => 'deadline_too_early',
                'evidence_code' => 'evidence.deadline_too_early',
                'certainty' => $node['certainty'],
                'cmids' => [$cmid],
                'ts_field' => $cm['completionexpected'],
                'ts_early' => $earliest,
                'actions' => self::actions('deadline_too_early'),
                'cascade_cmids' => [],
                'cascade_count' => 0,
                'has_escape' => true,
                'escape_type' => 'fix_dates',
                'message_key' => 'risk_problem_deadline_before_access',
                'message_params' => [],
                'affected_count' => 1,
            ];
            $finding['score'] = self::score($finding);
            $out[] = $finding;
        }
        return $out;
    }

    /**
     * Internal sort key (not shown as a number in the UI).
     *
     * @param array $finding Finding.
     * @return int
     */
    public static function score(array $finding): int {
        $status = ['confirmed' => 60, 'conditional' => 35, 'unknown' => 20, 'not_applicable' => 5];
        $severity = ['error' => 30, 'warning' => 15, 'notice' => 0];
        return ($status[$finding['status'] ?? 'unknown'] ?? 20) + ($severity[$finding['severity'] ?? 'notice'] ?? 0)
            + min(10, (int) ($finding['cascade_count'] ?? 0)) + (!empty($finding['completion_block']) ? 10 : 0);
    }
}
