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

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\simulation\condition_evaluator;
use local_coursectrl\local\simulation\learner_state;

/**
 * Shared evidence and access graph (issue #70).
 *
 * One engine answers, per activity and for one learner context:
 *  1. Is it visible and accessible now?
 *  2. If not, can it become accessible later - when, under which prerequisites, how certain?
 *  3. Is it already completed or passed?
 *  4a. Which currently locked activities does it unlock (directly or indirectly)?
 *  4b. Can it still be completed or improved (attempts, reopening)?
 *
 * Current access of a single condition comes from condition_evaluator (the same evaluator the
 * simulation uses). The future analysis evaluates the availability trees over a four-valued
 * lattice never < unknown < later < pass, with AND = minimum and OR = maximum, as a least
 * fixpoint over all activities: prerequisites that depend on each other (cycles) stay "never".
 * In the real context, Moodle core decides current access and the engine only explains it.
 *
 * The engine computes facts. Ranking (Learn Tip) and risk reporting (deep analysis) consume
 * the graph; they do not evaluate availability themselves.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class activity_evidence_graph_service {
    /** @var int DTO format version. */
    public const VERSION = 3;

    /** @var int Lattice value: can never become accessible under this context. */
    public const NEVER = 0;

    /** @var int Lattice value: cannot be decided. */
    public const UNKNOWN = 1;

    /** @var int Lattice value: can become accessible later. */
    public const LATER = 2;

    /** @var int Lattice value: accessible now. */
    public const PASS = 3;

    /** @var string[] Lattice value names. */
    public const NAMES = [self::NEVER => 'never', self::UNKNOWN => 'unknown', self::LATER => 'later', self::PASS => 'pass'];

    /** @var course_structure Course structure. */
    private course_structure $structure;

    /** @var condition_evaluator Current-state evaluator. */
    private condition_evaluator $evaluator;

    /** @var array<int, array|null> Decoded availability trees of activities. */
    private array $cmtrees = [];

    /** @var array<int, array|null> Decoded availability trees of sections. */
    private array $sectiontrees = [];

    /** @var learner_context Context of the running build. */
    private learner_context $context;

    /** @var array<int, int> Future values of activities during the fixpoint. */
    private array $future = [];

    /** @var array<int, int|null> Earliest time each activity can become accessible (fixpoint). */
    private array $earliest = [];

    /** @var array<int, array|null> Contradicting requirements per activity (structure only). */
    private array $contradictions = [];

    /** @var array|null Structural retry policies, read once for all hypothetical profiles. */
    private ?array $policies = null;

    /** @var array<int, array> Facts of the module providers per cmid. */
    private array $facts = [];

    /** @var array<int, array> Recovery assessments per cmid. */
    private array $recovery = [];

    /**
     * Constructor.
     *
     * @param course_structure $structure Course structure.
     */
    public function __construct(course_structure $structure) {
        $this->structure = $structure;
        $this->evaluator = new condition_evaluator($structure->meta->gradeitemmap);
        foreach ($structure->cms as $cmid => $cm) {
            $this->cmtrees[$cmid] = self::decode($cm['availability']);
        }
        foreach ($structure->sections as $sid => $section) {
            $this->sectiontrees[$sid] = self::decode($section['availability']);
        }
    }

    /**
     * Decode an availability JSON string.
     *
     * @param string|null $json JSON.
     * @return array|null Tree or null when unrestricted.
     */
    private static function decode(?string $json): ?array {
        if ($json === null || $json === '') {
            return null;
        }
        $tree = json_decode($json, true);
        return is_array($tree) && !empty($tree['c']) ? $tree : null;
    }

    /**
     * Build the evidence graph for one learner context.
     *
     * @param learner_context $context Real learner or hypothetical profile.
     * @param array $options 'truncated' (bool): the profile set behind this context was capped;
     *                       'profile_count' (int): number of analysed profiles.
     * @return evidence_graph
     */
    public function build(learner_context $context, array $options = []): evidence_graph {
        $this->context = $context;
        $state = $context->get_state();
        $this->recovery = [];
        [$facts, $sources] = $this->recovery_facts($state->timestamp);
        $this->facts = $facts;
        foreach ($this->structure->cms as $cmid => $cm) {
            $meta = $this->structure->meta->cmmeta[$cmid] ?? [];
            // The state holds nothing the learner may not know, so there is only one view (#47).
            $completion = $cm['completion'] > 0 && !$state->is_completion_undisclosed($cmid)
                ? $state->get_completion($cmid) : null;
            $this->recovery[$cmid] = recovery::assess(
                $meta,
                $completion,
                $state->get_grade($cmid),
                $context->is_grade_hidden($cmid),
                $this->grade_passed($cmid, $state),
                $facts[$cmid] ?? null,
                $sources[$cm['modname']] ?? null,
                $context->is_grade_locked($cmid)
            );
        }

        // Current access (engine view) of every activity and section.
        $nowcache = [];
        $current = [];
        foreach ($this->structure->cms as $cmid => $cm) {
            $current[$cmid] = $this->cm_now($cmid, $state, $nowcache);
        }

        // Future access: least fixpoint from "never".
        $this->future = array_fill_keys(array_keys($this->structure->cms), self::NEVER);
        $this->earliest = array_fill_keys(array_keys($this->structure->cms), null);
        $details = [];
        $limit = 3 * count($this->structure->cms) + 3;
        for ($round = 0; $round < $limit; $round++) {
            $changed = false;
            foreach ($this->structure->cms as $cmid => $cm) {
                $result = $this->cm_future($cmid, $state, $current[$cmid]);
                $details[$cmid] = $result;
                $earliest = $result['value'] === self::LATER ? $result['earliest'] : null;
                if ($result['value'] !== $this->future[$cmid] || $earliest !== $this->earliest[$cmid]) {
                    $this->future[$cmid] = $result['value'];
                    $this->earliest[$cmid] = $earliest;
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }

        $nodes = [];
        foreach ($this->structure->cms as $cmid => $cm) {
            if (!$context->includes_cm($cmid)) {
                continue;
            }
            $nodes[$cmid] = $this->node($cmid, $state, $current[$cmid], $details[$cmid]);
        }
        $this->add_unlock_impact($nodes, $state, $current);

        return new evidence_graph($nodes, [
            'version' => self::VERSION,
            'scope' => $context->get_scope(),
            'courseid' => $this->structure->courseid,
            'revision' => $this->structure->revision,
            'timestamp' => $state->timestamp,
            'label' => $context->get_label(),
            'profile_count' => (int) ($options['profile_count'] ?? 1),
            'truncated' => !empty($options['truncated']),
            'activity_count' => count($nodes),
        ]);
    }

    /**
     * Recovery facts of all activities, one provider call per module type.
     *
     * The structural policy of hypothetical profiles does not depend on the profile and is read
     * once for all profiles of an analysis.
     *
     * @param int $now Time base.
     * @return array{0: array[], 1: string[]} cmid => facts; module name => provider class.
     */
    private function recovery_facts(int $now): array {
        $userid = $this->context->get_userid();
        if ($userid === null && $this->policies !== null) {
            [$facts, $sources] = $this->policies;
        } else {
            $cmids = [];
            foreach ($this->structure->cms as $cmid => $cm) {
                $cmids[(string) $cm['modname']][] = $cmid;
            }
            $facts = [];
            $sources = [];
            foreach (recovery::providers(array_keys($cmids)) as $modname => $provider) {
                $facts += $provider->get_recovery_facts($cmids[$modname], $userid, $now);
                $sources[$modname] = get_class($provider);
            }
            if ($userid === null) {
                $this->policies = [$facts, $sources];
            }
        }
        if ($userid === null) {
            foreach ($facts as $cmid => $fact) {
                $facts[$cmid]['attempts_used'] = $this->context->get_assumed_attempts($cmid);
            }
        }
        return [$facts, $sources];
    }

    /**
     * Whether the visible grade of an activity reaches its pass grade.
     *
     * @param int $cmid Course module id.
     * @param learner_state $state State.
     * @return bool|null Null without grade or pass grade.
     */
    private function grade_passed(int $cmid, learner_state $state): ?bool {
        $meta = $this->structure->meta->cmmeta[$cmid] ?? [];
        $grade = $state->get_grade($cmid);
        if (empty($meta['has_pass_grade']) || $grade === null) {
            return null;
        }
        return $this->context->has_passed_grade($cmid) ?? $grade >= (float) $meta['gradepass_pct'];
    }

    /**
     * Earliest time a new result of an activity is possible: its opening and a waiting time.
     *
     * @param int $cmid Course module id.
     * @return int|null
     */
    private function earliest_result(int $cmid): ?int {
        $times = array_filter([$this->earliest[$cmid] ?? null, $this->recovery[$cmid]['opens'] ?? null]);
        return $times ? max($times) : null;
    }

    /**
     * Current access of an activity in the engine view (visibility, section, own conditions).
     *
     * @param int $cmid Course module id.
     * @param learner_state $state State.
     * @param array $cache Memo (cmid and 's'.sectionid keys).
     * @return array{status: string, reasons: array, section_blocked: bool, hidden: bool}
     */
    private function cm_now(int $cmid, learner_state $state, array &$cache): array {
        if (isset($cache[$cmid])) {
            return $cache[$cmid];
        }
        // Recursion guard for malformed subsection loops.
        $cache[$cmid] = ['status' => condition_evaluator::STATUS_FAIL, 'reasons' => [], 'section_blocked' => true,
            'hidden' => false];
        $cm = $this->structure->cms[$cmid];
        if (!$cm['visible']) {
            return $cache[$cmid] = ['status' => condition_evaluator::STATUS_FAIL, 'hidden' => true, 'section_blocked' => false,
                'reasons' => [['type' => 'teacher_hidden', 'status' => condition_evaluator::STATUS_FAIL]]];
        }
        $section = $this->section_now((int) $cm['sectionid'], $state, $cache);
        if ($section['status'] !== condition_evaluator::STATUS_PASS) {
            return $cache[$cmid] = ['status' => $section['status'], 'hidden' => false, 'section_blocked' => true,
                'reasons' => array_merge([['type' => 'section_blocked', 'status' => $section['status'],
                    'sectionid' => (int) $cm['sectionid']]], $section['reasons'])];
        }
        $eval = $this->evaluator->evaluate($cm['availability'], $state, $this->structure->context_for($cmid));
        return $cache[$cmid] = ['status' => $eval['status'], 'hidden' => false, 'section_blocked' => false,
            'reasons' => $eval['reasons']];
    }

    /**
     * Current access of a section (visibility, own conditions, owning subsection activity).
     *
     * @param int $sectionid Section id.
     * @param learner_state $state State.
     * @param array $cache Memo.
     * @return array{status: string, reasons: array}
     */
    private function section_now(int $sectionid, learner_state $state, array &$cache): array {
        $key = 's' . $sectionid;
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        $section = $this->structure->sections[$sectionid] ?? null;
        if ($section === null) {
            return $cache[$key] = ['status' => condition_evaluator::STATUS_PASS, 'reasons' => []];
        }
        if (!$section['visible']) {
            return $cache[$key] = ['status' => condition_evaluator::STATUS_FAIL,
                'reasons' => [['type' => 'section_hidden', 'status' => condition_evaluator::STATUS_FAIL]]];
        }
        if (!empty($section['parentcmid']) && isset($this->structure->cms[$section['parentcmid']])) {
            $parent = $this->cm_now((int) $section['parentcmid'], $state, $cache);
            if ($parent['status'] !== condition_evaluator::STATUS_PASS) {
                return $cache[$key] = ['status' => $parent['status'], 'reasons' => array_merge(
                    [['type' => 'subsection_blocked', 'status' => $parent['status'], 'cmid' => (int) $section['parentcmid']]],
                    $parent['reasons']
                )];
            }
        }
        $eval = $this->evaluator->evaluate($section['availability'], $state, $this->structure->context_for_section($sectionid));
        return $cache[$key] = ['status' => $eval['status'], 'reasons' => $eval['reasons']];
    }

    /**
     * Future value of an activity given the current fixpoint values of all others.
     *
     * @param int $cmid Course module id.
     * @param learner_state $state State.
     * @param array $now Current access (engine view).
     * @return array{value: int, earliest: ?int, kinds: array, blockers: array}
     */
    private function cm_future(int $cmid, learner_state $state, array $now): array {
        $core = $this->context->get_core_access($cmid);
        if ($core !== null && $core['accessible']) {
            return self::pass();
        }
        $cm = $this->structure->cms[$cmid];
        if (!$cm['visible']) {
            return ['value' => self::NEVER, 'earliest' => null, 'latest' => null, 'kinds' => ['hidden' => true],
                'blockers' => [['type' => 'teacher_hidden', 'future' => self::NEVER]]];
        }
        $section = $this->section_future((int) $cm['sectionid'], $state, []);
        $own = $this->tree_future($this->cmtrees[$cmid], $state, $this->structure->context_for($cmid));
        $result = self::meet([$section, $own]);
        $contradiction = $result['value'] === self::LATER ? $this->contradiction($cmid) : null;
        if ($contradiction !== null) {
            $result['value'] = self::NEVER;
            $result['kinds']['prerequisite'] = true;
            $result['blockers'] = [$contradiction];
        }
        return $result;
    }

    /**
     * Two requirements on the same activity that no single result can meet, e.g. a grade of at
     * least 75 % and below 50 %, or "completed" and "not completed".
     *
     * Only requirements that all have to be met count (AND, of the activity and its section).
     *
     * @param int $cmid Course module id.
     * @return array|null Blocking reason.
     */
    private function contradiction(int $cmid): ?array {
        if (!array_key_exists($cmid, $this->contradictions)) {
            $leaves = [];
            self::required_leaves($this->sectiontrees[(int) $this->structure->cms[$cmid]['sectionid']] ?? null, $leaves);
            self::required_leaves($this->cmtrees[$cmid], $leaves);
            // Core: "completed" accepts passed and failed completions.
            $accepted = [0 => [0], 1 => [1, 2, 3], 2 => [2], 3 => [3]];
            $ranges = [];
            $states = [];
            $found = null;
            foreach ($leaves as $leaf) {
                $type = (string) $leaf['type'];
                if ($type === 'grade') {
                    $id = (int) ($leaf['id'] ?? 0);
                    [$min, $max] = $ranges[$id] ?? [null, null];
                    $min = isset($leaf['min']) ? max($min ?? (float) $leaf['min'], (float) $leaf['min']) : $min;
                    $max = isset($leaf['max']) ? min($max ?? (float) $leaf['max'], (float) $leaf['max']) : $max;
                    $ranges[$id] = [$min, $max];
                    if ($min !== null && $max !== null && $min >= $max) {
                        $found = $this->structure->meta->gradeitemmap[$id]['cmid'] ?? null;
                        $found = ['type' => 'grade', 'cmid' => $found];
                    }
                } else if ($type === 'completion' && (int) ($leaf['cm'] ?? 0) > 0) {
                    $id = (int) $leaf['cm'];
                    $states[$id] = array_intersect($states[$id] ?? [0, 1, 2, 3], $accepted[(int) ($leaf['e'] ?? 1)] ?? []);
                    if (!$states[$id]) {
                        $found = ['type' => 'completion', 'cmid' => $id];
                    }
                }
            }
            $this->contradictions[$cmid] = $found === null ? null : $found + ['status' => condition_evaluator::STATUS_FAIL,
                'future' => self::NEVER, 'code' => 'condition.contradiction'];
        }
        return $this->contradictions[$cmid];
    }

    /**
     * Leaves of a tree that all have to be met.
     *
     * @param array|null $tree Tree.
     * @param array $out Leaves.
     */
    private static function required_leaves(?array $tree, array &$out): void {
        if ($tree === null) {
            return;
        }
        if (isset($tree['type'])) {
            $out[] = $tree;
            return;
        }
        $children = (array) ($tree['c'] ?? []);
        if (($tree['op'] ?? '&') === '&' || (($tree['op'] ?? '') === '|' && count($children) === 1)) {
            foreach ($children as $child) {
                self::required_leaves((array) $child, $out);
            }
        }
    }

    /**
     * Future value of a section.
     *
     * @param int $sectionid Section id.
     * @param learner_state $state State.
     * @param array $seen Sections on the current path (loop guard).
     * @return array
     */
    private function section_future(int $sectionid, learner_state $state, array $seen): array {
        $section = $this->structure->sections[$sectionid] ?? null;
        if ($section === null || isset($seen[$sectionid])) {
            return self::pass();
        }
        if (!$section['visible']) {
            return ['value' => self::NEVER, 'earliest' => null, 'latest' => null, 'kinds' => ['hidden' => true],
                'blockers' => [['type' => 'section_hidden', 'sectionid' => $sectionid, 'future' => self::NEVER]]];
        }
        $parts = [$this->tree_future(
            $this->sectiontrees[$sectionid],
            $state,
            $this->structure->context_for_section($sectionid)
        )];
        if (!empty($section['parentcmid']) && isset($this->future[$section['parentcmid']])) {
            $value = $this->future[$section['parentcmid']];
            $parts[] = ['value' => $value, 'earliest' => $this->earliest[$section['parentcmid']] ?? null, 'latest' => null,
                'kinds' => $value === self::PASS ? [] : ['prerequisite' => true],
                'blockers' => $value === self::PASS ? [] : [['type' => 'subsection_blocked',
                    'cmid' => (int) $section['parentcmid'], 'future' => $value]]];
        }
        return self::meet($parts);
    }

    /**
     * Future value of an availability tree.
     *
     * @param array|null $tree Decoded tree.
     * @param learner_state $state State.
     * @param array $ctx Evaluation context.
     * @return array{value: int, earliest: ?int, kinds: array, blockers: array}
     */
    private function tree_future(?array $tree, learner_state $state, array $ctx): array {
        if ($tree === null) {
            return self::pass();
        }
        if (isset($tree['type'])) {
            return $this->leaf_future($tree, $state, $ctx);
        }
        $op = (string) ($tree['op'] ?? '&');
        $children = (array) ($tree['c'] ?? []);
        if (empty($children)) {
            return self::pass();
        }
        if ($op === '!&' || $op === '!|') {
            // Negated sets: decided now; later changes are only certain for fixed facts (groups).
            $statuses = [];
            $static = true;
            $this->collect_status($tree, $state, $ctx, $statuses, $static);
            $status = $this->evaluator->combine_statuses($op, $statuses);
            if ($status === condition_evaluator::STATUS_PASS) {
                return self::pass();
            }
            $value = $static ? self::NEVER : self::UNKNOWN;
            return ['value' => $value, 'earliest' => null, 'latest' => null, 'kinds' => ['negation' => true],
                'blockers' => [['type' => 'negated_set', 'op' => $op, 'future' => $value]]];
        }
        $results = array_map(fn($child) => $this->tree_future((array) $child, $state, $ctx), $children);
        return $op === '|' ? self::join($results) : self::meet($results);
    }

    /**
     * Current statuses of all direct children of a negated set.
     *
     * @param array $tree Tree.
     * @param learner_state $state State.
     * @param array $ctx Context.
     * @param array $statuses Collected child statuses.
     * @param bool $static Whether all leaves are fixed facts (group/grouping).
     */
    private function collect_status(array $tree, learner_state $state, array $ctx, array &$statuses, bool &$static): void {
        foreach ((array) ($tree['c'] ?? []) as $child) {
            $child = (array) $child;
            if (isset($child['type'])) {
                $statuses[] = $this->evaluator->evaluate_leaf($child, $state, $ctx)['status'];
                $static = $static && in_array($child['type'], ['group', 'grouping'], true);
            } else {
                $sub = [];
                $this->collect_status($child, $state, $ctx, $sub, $static);
                $statuses[] = $this->evaluator->combine_statuses((string) ($child['op'] ?? '&'), $sub);
            }
        }
    }

    /**
     * Future value of one condition.
     *
     * @param array $leaf Condition.
     * @param learner_state $state State.
     * @param array $ctx Context.
     * @return array{value: int, earliest: ?int, kinds: array, blockers: array}
     */
    private function leaf_future(array $leaf, learner_state $state, array $ctx): array {
        $eval = $this->evaluator->evaluate_leaf($leaf, $state, $ctx);
        if ($eval['status'] === condition_evaluator::STATUS_PASS) {
            $result = self::pass();
            if (($leaf['type'] ?? '') === 'date' && ($leaf['d'] ?? '>=') === '<') {
                // Accessible now, but only until this moment: a deadline for the time analysis.
                $result['latest'] = (int) ($leaf['t'] ?? 0);
            }
            return $result;
        }
        $reason = $eval['reason'];
        $type = (string) ($leaf['type'] ?? '');
        if (($reason['detail'] ?? '') === 'not_disclosed') {
            return ['value' => self::UNKNOWN, 'earliest' => null, 'latest' => null, 'kinds' => ['prerequisite' => true],
                'blockers' => [$reason + ['future' => self::UNKNOWN, 'code' => 'condition.grade_hidden']]];
        }
        $earliest = null;
        $kind = 'prerequisite';
        $code = 'condition.unknown';
        switch ($type) {
            case 'date':
                $kind = 'date';
                if (($leaf['d'] ?? '>=') === '>=') {
                    $value = self::LATER;
                    $earliest = (int) ($leaf['t'] ?? 0);
                    $code = 'condition.date_future';
                } else {
                    $value = self::NEVER;
                    $code = 'condition.date_passed';
                }
                break;
            case 'completion':
                [$value, $code] = $this->completion_future(
                    (int) ($reason['cmid'] ?? 0),
                    (int) ($leaf['e'] ?? 1),
                    $state,
                    $eval['status']
                );
                $earliest = $this->earliest_result((int) ($reason['cmid'] ?? 0));
                break;
            case 'grade':
                [$value, $code] = $this->grade_future($reason, $eval['status']);
                $earliest = isset($reason['cmid']) ? $this->earliest_result((int) $reason['cmid']) : null;
                break;
            case 'group':
                $kind = 'group';
                $value = self::NEVER;
                $code = !empty($reason['any']) ? 'condition.group_none' : 'condition.group_missing';
                if (empty($reason['any']) && !in_array((int) ($leaf['id'] ?? 0), $this->structure->meta->groupids, true)) {
                    // Deleted, or a group of another course: a configuration error, not a missing membership.
                    $code = 'condition.group_deleted';
                }
                break;
            case 'grouping':
                $kind = 'group';
                $value = $eval['status'] === condition_evaluator::STATUS_UNKNOWN ? self::UNKNOWN : self::NEVER;
                $code = $value === self::UNKNOWN ? 'condition.grouping_unresolved' : 'condition.grouping_missing';
                $groupingid = (int) ($reason['groupingid'] ?? $leaf['id'] ?? 0);
                if ($value === self::NEVER && empty($this->structure->meta->groupinggroups[$groupingid])) {
                    $code = isset($this->structure->meta->groupinggroups[$groupingid]) ? 'condition.grouping_empty'
                        : 'condition.grouping_deleted';
                }
                break;
            default:
                $kind = 'plugin';
                $value = self::UNKNOWN;
                $code = 'condition.unsupported';
        }
        return ['value' => $value, 'earliest' => $value === self::LATER ? $earliest : null, 'latest' => null,
            'kinds' => [$kind => true], 'blockers' => [$reason + ['future' => $value, 'code' => $code]]];
    }

    /**
     * Future of a completion condition on another activity.
     *
     * @param int $target Target cmid (resolved).
     * @param int $expected Expected completion state.
     * @param learner_state $state State.
     * @param string $status Current status of the condition.
     * @return array{0: int, 1: string} Value and evidence code.
     */
    private function completion_future(int $target, int $expected, learner_state $state, string $status): array {
        if ($status === condition_evaluator::STATUS_UNKNOWN) {
            return [self::UNKNOWN, 'condition.previous_unresolved'];
        }
        $cm = $this->structure->cms[$target] ?? null;
        if ($cm === null) {
            return [self::NEVER, 'prerequisite.missing'];
        }
        if ($cm['completion'] <= 0) {
            return [self::NEVER, 'prerequisite.no_tracking'];
        }
        $reach = $this->future[$target] ?? self::NEVER;
        $reachable = $reach === self::PASS ? self::LATER : $reach;
        $meta = $this->structure->meta->cmmeta[$target] ?? [];
        $recovery = $this->recovery[$target]['status'] ?? recovery::UNKNOWN;
        switch ($expected) {
            case 0:
                // Must be incomplete, but is complete: only manual completion can be undone.
                return $cm['completion'] === 1 ? [self::LATER, 'prerequisite.undo_manual'] : [self::NEVER,
                    'prerequisite.already_complete'];
            case 2:
                if (empty($meta['has_pass_grade'])) {
                    return [self::NEVER, 'prerequisite.no_pass_grade'];
                }
                return self::with_recovery($reachable, $recovery, 'prerequisite.pass_pending');
            case 3:
                if ($state->get_completion($target) === 2) {
                    return [self::UNKNOWN, 'prerequisite.fail_after_pass'];
                }
                return empty($meta['has_pass_grade']) ? [self::NEVER, 'prerequisite.no_pass_grade']
                    : [min($reachable, self::LATER), 'prerequisite.fail_pending'];
            default:
                return [$reachable, $reachable === self::NEVER ? 'prerequisite.unreachable' : 'prerequisite.completion_pending'];
        }
    }

    /**
     * Future of a grade condition.
     *
     * @param array $reason Current reason of the condition.
     * @param string $status Current status.
     * @return array{0: int, 1: string}
     */
    private function grade_future(array $reason, string $status): array {
        $target = $reason['cmid'] ?? null;
        if ($target === null || $status === condition_evaluator::STATUS_UNKNOWN) {
            return [self::UNKNOWN, 'condition.grade_item_unknown'];
        }
        $target = (int) $target;
        $reach = $this->future[$target] ?? self::NEVER;
        $reachable = $reach === self::PASS ? self::LATER : $reach;
        if (($reason['detail'] ?? '') === 'no_grade') {
            return [$reachable, $reachable === self::NEVER ? 'prerequisite.unreachable' : 'prerequisite.grade_pending'];
        }
        if (
            ($reason['detail'] ?? '') === 'above_max'
                || (isset($reason['max'], $reason['grade']) && (float) $reason['grade'] >= (float) $reason['max'])
        ) {
            return [self::UNKNOWN, 'prerequisite.grade_above_max'];
        }
        $recovery = $this->recovery[$target]['status'] ?? recovery::UNKNOWN;
        return self::with_recovery($reachable, $recovery, 'prerequisite.grade_below_min');
    }

    /**
     * Combine reachability with the recovery status of the prerequisite.
     *
     * @param int $reachable Reachability of the prerequisite (pass mapped to later).
     * @param string $recovery Recovery status.
     * @param string $code Code when recovery is possible.
     * @return array{0: int, 1: string}
     */
    private static function with_recovery(int $reachable, string $recovery, string $code): array {
        switch ($recovery) {
            case recovery::EXHAUSTED:
                return [self::NEVER, 'recovery.exhausted'];
            case recovery::UNKNOWN:
                return [min($reachable, self::UNKNOWN), 'recovery.unknown'];
            case recovery::POSSIBLE_LATER:
                return [$reachable, 'recovery.later'];
            case recovery::TEACHER_DEPENDENT:
                return [$reachable, 'recovery.teacher_dependent'];
            default:
                return [$reachable, $code];
        }
    }

    /**
     * Neutral element of meet().
     *
     * @return array
     */
    private static function pass(): array {
        return ['value' => self::PASS, 'earliest' => null, 'latest' => null, 'kinds' => [], 'blockers' => []];
    }

    /**
     * AND: minimum value; blockers and kinds of all non-passing parts; latest start, earliest deadline.
     *
     * When the earliest possible start is not before the deadline of another part, the
     * combination can never be met (timing deadlock).
     *
     * @param array[] $parts Results.
     * @return array
     */
    private static function meet(array $parts): array {
        $value = self::PASS;
        $out = ['value' => self::PASS, 'earliest' => null, 'latest' => null, 'kinds' => [], 'blockers' => []];
        foreach ($parts as $part) {
            $value = min($value, $part['value']);
            if (($part['latest'] ?? null) !== null) {
                $out['latest'] = $out['latest'] === null ? $part['latest'] : min($out['latest'], $part['latest']);
            }
            if ($part['value'] === self::PASS) {
                continue;
            }
            $out['kinds'] += $part['kinds'];
            $out['blockers'] = array_merge($out['blockers'], $part['blockers']);
            if ($part['earliest'] !== null) {
                $out['earliest'] = max((int) $out['earliest'], $part['earliest']);
            }
        }
        $out['value'] = $value;
        if (
            $value > self::NEVER && $out['earliest'] !== null && $out['latest'] !== null
                && $out['earliest'] >= $out['latest']
        ) {
            $out['value'] = self::NEVER;
            $out['kinds']['date'] = true;
            $out['blockers'][] = ['type' => 'timing', 'status' => condition_evaluator::STATUS_FAIL, 'future' => self::NEVER,
                'code' => 'condition.timing_deadlock', 'earliest' => $out['earliest'], 'latest' => $out['latest']];
        }
        return $out;
    }

    /**
     * OR: maximum value; the best alternatives explain the result; earliest start, latest deadline.
     *
     * @param array[] $parts Results.
     * @return array
     */
    private static function join(array $parts): array {
        $value = self::NEVER;
        foreach ($parts as $part) {
            $value = max($value, $part['value']);
        }
        $best = array_values(array_filter($parts, fn($part) => $part['value'] === $value));
        $latest = null;
        $unbounded = false;
        foreach ($best as $part) {
            if (($part['latest'] ?? null) === null) {
                $unbounded = true;
            } else {
                $latest = $latest === null ? $part['latest'] : max($latest, $part['latest']);
            }
        }
        $out = ['value' => $value, 'earliest' => null, 'latest' => $unbounded ? null : $latest, 'kinds' => [],
            'blockers' => []];
        if ($value === self::PASS) {
            return $out;
        }
        if (count($best) > 1) {
            // Several alternatives: any one of them suffices.
            $out['kinds']['alternative'] = true;
        }
        foreach ($best as $part) {
            // Report the alternatives that reach the best value; for "never" report all of them.
            $out['kinds'] += $part['kinds'];
            $out['blockers'] = array_merge($out['blockers'], $part['blockers']);
            if ($part['earliest'] !== null) {
                $out['earliest'] = $out['earliest'] === null ? $part['earliest'] : min($out['earliest'], $part['earliest']);
            }
        }
        return $out;
    }

    /**
     * Build the DTO of one activity.
     *
     * @param int $cmid Course module id.
     * @param learner_state $state State.
     * @param array $now Current access (engine view).
     * @param array $future Future result.
     * @return array
     */
    private function node(int $cmid, learner_state $state, array $now, array $future): array {
        $cm = $this->structure->cms[$cmid];
        $meta = $this->structure->meta->cmmeta[$cmid] ?? [];
        $core = $this->context->get_core_access($cmid);
        $engineaccessible = $now['status'] === condition_evaluator::STATUS_PASS;
        $accessible = $core !== null ? $core['accessible'] : $engineaccessible;
        $evidence = [];
        $uncertain = false;
        if (
            $core !== null && $now['status'] !== condition_evaluator::STATUS_UNKNOWN
                && $core['accessible'] !== $engineaccessible
        ) {
            $evidence[] = 'core.disagreement';
            $uncertain = true;
        }
        if ($core === null && $now['status'] === condition_evaluator::STATUS_UNKNOWN) {
            $uncertain = true;
        }
        if ($now['hidden']) {
            $evidence[] = 'access.hidden';
        } else if ($now['section_blocked'] && !$accessible) {
            $evidence[] = 'access.section_blocked';
        }

        // Question 2: future access.
        $value = $accessible ? self::PASS : $future['value'];
        $kinds = $accessible ? [] : $future['kinds'];
        if ($value === self::PASS) {
            $futurestatus = 'available_now';
        } else if ($value === self::LATER) {
            $hasdate = isset($kinds['date']);
            $hasother = count(array_diff_key($kinds, ['date' => true, 'alternative' => true])) > 0;
            if (isset($kinds['alternative'])) {
                $futurestatus = $hasother ? 'conditional' : 'scheduled';
            } else {
                $futurestatus = $hasdate && $hasother ? 'scheduled_and_conditional' : ($hasdate ? 'scheduled' : 'conditional');
            }
        } else if ($value === self::NEVER) {
            $futurestatus = 'unreachable';
        } else {
            $futurestatus = 'unknown';
            $uncertain = true;
        }
        $blockers = [];
        if (!$accessible) {
            foreach ($future['blockers'] as $blocker) {
                if (
                    isset($blocker['cmid']) && is_int($blocker['cmid']) && $blocker['cmid'] > 0
                        && !$this->context->includes_cm($blocker['cmid'])
                ) {
                    // Never name an activity the learner cannot see.
                    $blocker = ['type' => $blocker['type'], 'future' => $blocker['future'],
                        'code' => 'prerequisite.hidden'];
                }
                $blocker['future'] = self::NAMES[$blocker['future']];
                $blockers[] = $blocker;
                $evidence[] = $blocker['code'] ?? ('access.' . $blocker['type']);
                if ($blocker['future'] === 'unknown') {
                    $uncertain = true;
                }
            }
        }

        // Question 3: completion and grade.
        $tracking = $cm['completion'] === 0 ? 'none' : ($cm['completion'] === 1 ? 'manual' : 'automatic');
        $disclosed = !$state->is_completion_undisclosed($cmid);
        $completionstate = $cm['completion'] > 0 && $disclosed ? $state->get_completion($cmid) : null;
        $grade = $state->get_grade($cmid);
        $gradepassed = $this->grade_passed($cmid, $state);
        $hidden = $this->context->is_grade_hidden($cmid);
        if (empty($meta['grade_enabled'])) {
            $gradestatus = 'not_graded';
        } else if ($hidden) {
            $gradestatus = 'hidden_or_unavailable';
        } else if ($grade === null) {
            $gradestatus = 'pending';
        } else if ($gradepassed !== null) {
            $gradestatus = $gradepassed ? 'received_passed' : 'received_failed';
        } else {
            $gradestatus = 'received_unknown_pass_status';
        }
        if ($tracking === 'none') {
            $evidence[] = 'completion.no_tracking';
        }
        $recovery = $this->recovery[$cmid];
        if ($recovery['status'] === recovery::UNKNOWN) {
            $evidence[] = 'recovery.unknown';
        } else if ($recovery['status'] === recovery::EXHAUSTED) {
            $evidence[] = 'recovery.exhausted';
        }

        // Passed only from the completion state or a visible grade (#61).
        $passed = null;
        if (!empty($meta['has_pass_grade'])) {
            if ($completionstate === 2) {
                $passed = true;
            } else if ($completionstate === 3) {
                $passed = false;
            } else {
                $passed = $gradepassed;
            }
        }
        $completionblock = [
            'tracking' => $tracking,
            'state' => $completionstate,
            // False: the result depends on a hidden grade; state is null and nothing is implied.
            'disclosed' => $disclosed,
            'completed' => $completionstate !== null && $completionstate > 0,
            'passed' => $passed,
            'requires_pass' => !empty($meta['requires_pass']),
        ];
        $gradeblock = [
            'has_item' => !empty($meta['grade_enabled']),
            'status' => $gradestatus,
            'grade_pct' => $grade,
            'gradepass_pct' => !empty($meta['has_pass_grade']) ? (float) $meta['gradepass_pct'] : null,
        ];

        return [
            'version' => self::VERSION,
            'cmid' => $cmid,
            'name' => $cm['name'],
            'modname' => $cm['modname'],
            'sectionid' => $cm['sectionid'],
            'access_now' => [
                'visible' => $cm['visible'] && !$now['hidden'],
                'accessible' => $accessible,
                // In the real context core decides; the engine only explains.
                'status' => $core === null ? $now['status']
                    : ($accessible ? condition_evaluator::STATUS_PASS : condition_evaluator::STATUS_FAIL),
                'source' => $core !== null ? 'core' : 'engine',
                // Whether any restriction applies (own, section or subsection).
                'restricted' => $this->is_restricted($cmid),
                'reasons' => array_map(fn (array $reason) => $this->public_reason($reason), $now['reasons']),
            ],
            'future_access' => [
                'status' => $futurestatus,
                'value' => self::NAMES[$value],
                'earliest_ts' => $value === self::LATER ? $future['earliest'] : null,
                'blocking_reasons' => $blockers,
            ],
            'completion' => $completionblock,
            'grade' => $gradeblock,
            'recovery' => $recovery,
            'outcome' => evidence_graph::compute_outcome($completionblock, $gradeblock, $recovery['status']),
            // The learner's own dates as the module applies them; null without a provider or a date.
            'time' => ['deadline' => $this->facts[$cmid]['deadline'] ?? null,
                'limit' => $this->facts[$cmid]['timelimit'] ?? null, 'provided' => isset($this->facts[$cmid])],
            'prerequisites' => $this->prerequisites($cmid, $state),
            'unlock_impact' => ['direct' => [], 'indirect' => [], 'recommended_unblock_cmid' => null],
            'evidence' => array_values(array_unique($evidence)),
            'certainty' => $uncertain ? 'uncertain' : 'certain',
            'is_criterion' => in_array($cmid, $this->structure->criteriacmids, true),
        ];
    }

    /**
     * Whether an activity has a restriction of its own, its section or its subsection activity.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    private function is_restricted(int $cmid): bool {
        for ($depth = 0; $depth < 5 && isset($this->structure->cms[$cmid]); $depth++) {
            $sectionid = (int) $this->structure->cms[$cmid]['sectionid'];
            if ($this->cmtrees[$cmid] !== null || ($this->sectiontrees[$sectionid] ?? null) !== null) {
                return true;
            }
            $cmid = (int) ($this->structure->sections[$sectionid]['parentcmid'] ?? 0);
        }
        return false;
    }

    /**
     * A reason without the id of an activity the learner cannot see.
     *
     * @param array $reason Reason of the evaluator.
     * @return array
     */
    private function public_reason(array $reason): array {
        $cmid = $reason['cmid'] ?? null;
        if (is_int($cmid) && $cmid > 0 && !$this->context->includes_cm($cmid)) {
            return ['type' => $reason['type'], 'status' => $reason['status']];
        }
        return $reason;
    }

    /**
     * Direct prerequisites of an activity (its own tree, its section and owning subsection).
     *
     * @param int $cmid Course module id.
     * @param learner_state $state State.
     * @return array[]
     */
    private function prerequisites(int $cmid, learner_state $state): array {
        $out = [];
        $ctx = $this->structure->context_for($cmid);
        $leaves = [];
        self::leaves($this->cmtrees[$cmid], $leaves);
        $sectionid = (int) $this->structure->cms[$cmid]['sectionid'];
        self::leaves($this->sectiontrees[$sectionid] ?? null, $leaves);
        foreach ($leaves as $leaf) {
            $type = (string) ($leaf['type'] ?? '');
            if ($type !== 'completion' && $type !== 'grade') {
                continue;
            }
            $eval = $this->evaluator->evaluate_leaf($leaf, $state, $ctx);
            $target = $eval['reason']['cmid'] ?? null;
            if (!is_int($target) || $target <= 0 || !$this->context->includes_cm($target)) {
                continue;
            }
            $out[] = [
                'cmid' => $target,
                'type' => $type,
                'expected' => $type === 'completion' ? (int) ($leaf['e'] ?? 1) : null,
                'min' => $eval['reason']['min'] ?? null,
                'max' => $eval['reason']['max'] ?? null,
                'status' => $eval['status'],
                'reachable' => self::NAMES[$this->future[$target] ?? self::NEVER],
            ];
        }
        $parent = $this->structure->sections[$sectionid]['parentcmid'] ?? null;
        if ($parent && $this->context->includes_cm((int) $parent)) {
            $out[] = ['cmid' => (int) $parent, 'type' => 'subsection', 'expected' => null, 'min' => null, 'max' => null,
                'status' => null, 'reachable' => self::NAMES[$this->future[$parent] ?? self::NEVER]];
        }
        return $out;
    }

    /**
     * Collect the leaves of a tree.
     *
     * @param array|null $tree Tree.
     * @param array $out Leaves.
     */
    private static function leaves(?array $tree, array &$out): void {
        if ($tree === null) {
            return;
        }
        if (isset($tree['type'])) {
            $out[] = $tree;
            return;
        }
        foreach ((array) ($tree['c'] ?? []) as $child) {
            self::leaves((array) $child, $out);
        }
    }

    /**
     * Question 4a: which locked activities an open activity unlocks.
     *
     * Direct: completing (and passing) the activity alone makes the locked activity accessible.
     * Indirect: the activity is a transitive prerequisite of the locked activity.
     *
     * @param array $nodes Nodes (modified in place).
     * @param learner_state $state State.
     * @param array $current Current access (engine view).
     */
    private function add_unlock_impact(array &$nodes, learner_state $state, array $current): void {
        $dependents = [];
        foreach ($nodes as $cmid => $node) {
            foreach ($node['prerequisites'] as $prereq) {
                $dependents[$prereq['cmid']][$cmid] = true;
            }
        }
        $open = [];
        foreach ($nodes as $cmid => $node) {
            if ($node['access_now']['accessible'] && !$this->is_done($node)) {
                $open[$cmid] = true;
            }
        }
        $locked = array_filter($nodes, fn($node) => !$node['access_now']['accessible'] && $node['access_now']['visible']);
        foreach ($locked as $ycmid => $ynode) {
            $direct = [];
            foreach ($ynode['prerequisites'] as $prereq) {
                $x = $prereq['cmid'];
                if (!isset($open[$x]) || isset($direct[$x])) {
                    continue;
                }
                $cache = [];
                $after = $this->cm_now($ycmid, $this->assume_done($state, $x), $cache);
                if ($after['status'] === condition_evaluator::STATUS_PASS) {
                    $direct[$x] = true;
                    $nodes[$x]['unlock_impact']['direct'][] = $ycmid;
                }
            }
            // Transitive prerequisites that are open now (breadth first, nearest first).
            $queue = array_column($ynode['prerequisites'], 'cmid');
            $seen = [];
            $nearest = null;
            while ($queue) {
                $x = array_shift($queue);
                if (isset($seen[$x]) || !isset($nodes[$x])) {
                    continue;
                }
                $seen[$x] = true;
                if (isset($open[$x])) {
                    $nearest = $nearest ?? $x;
                    if (!isset($direct[$x])) {
                        $nodes[$x]['unlock_impact']['indirect'][] = $ycmid;
                    }
                }
                foreach ($nodes[$x]['prerequisites'] as $prereq) {
                    $queue[] = $prereq['cmid'];
                }
            }
            $nodes[$ycmid]['unlock_impact']['recommended_unblock_cmid'] = !empty($direct) ? (int) array_key_first($direct)
                : $nearest;
        }
        foreach ($nodes as $cmid => $node) {
            sort($nodes[$cmid]['unlock_impact']['direct']);
            $nodes[$cmid]['unlock_impact']['indirect'] = array_values(array_unique($nodes[$cmid]['unlock_impact']['indirect']));
            sort($nodes[$cmid]['unlock_impact']['indirect']);
        }
    }

    /**
     * Whether an activity is done for the learner (completed; passed when a pass is required).
     *
     * @param array $node Node.
     * @return bool
     */
    private function is_done(array $node): bool {
        return evidence_graph::done($node);
    }

    /**
     * State in which an activity is completed and passed with full marks.
     *
     * @param learner_state $state State.
     * @param int $cmid Course module id.
     * @return learner_state
     */
    private function assume_done(learner_state $state, int $cmid): learner_state {
        $meta = $this->structure->meta->cmmeta[$cmid] ?? [];
        $completion = null;
        if (($this->structure->cms[$cmid]['completion'] ?? 0) > 0) {
            $completion = !empty($meta['has_pass_grade']) ? COMPLETION_COMPLETE_PASS : COMPLETION_COMPLETE;
        }
        $itemids = !empty($meta['grade_enabled']) ? ($this->structure->meta->gradeitemsbycmid[$cmid] ?? []) : [];
        return $state->with_activity_done($cmid, $completion, $itemids, !empty($meta['grade_enabled']));
    }
}
