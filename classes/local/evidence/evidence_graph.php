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

/**
 * Result of activity_evidence_graph_service::build(): one versioned DTO per activity.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class evidence_graph {
    /** @var string Filter: every activity the context may see. */
    public const FILTER_ALL_VISIBLE = 'all_visible';

    /** @var string Filter: visible and accessible now or later (includes activities that unlock later). */
    public const FILTER_STILL_REACHABLE = 'still_reachable';

    /** @var string Filter: visible, accessible now and still to be done (not succeeded, not finally failed). */
    public const FILTER_STILL_OPEN = 'still_open';

    /** @var string Outcome: completed successfully (passed where a pass is configured). */
    public const OUTCOME_SUCCEEDED = 'succeeded';

    /** @var string Outcome: failed, another attempt is possible or may be granted. */
    public const OUTCOME_FAILED_RECOVERABLE = 'failed_recoverable';

    /** @var string Outcome: failed, no further attempt possible. */
    public const OUTCOME_FAILED_FINAL = 'failed_final';

    /** @var string Outcome: completed or graded, but whether it was passed is not known to the learner. */
    public const OUTCOME_PASS_UNKNOWN = 'pass_unknown';

    /** @var string Outcome: not done yet. */
    public const OUTCOME_OPEN = 'open';

    /** @var array<int, array> cmid => DTO. */
    private array $nodes;

    /** @var array Analysis scope. */
    private array $scope;

    /**
     * Constructor.
     *
     * @param array $nodes Nodes.
     * @param array $scope Analysis scope.
     */
    public function __construct(array $nodes, array $scope) {
        $this->nodes = $nodes;
        $this->scope = $scope;
    }

    /**
     * DTO of one activity.
     *
     * @param int $cmid Course module id.
     * @return array|null
     */
    public function get(int $cmid): ?array {
        return $this->nodes[$cmid] ?? null;
    }

    /**
     * All DTOs, optionally filtered.
     *
     * @param string $filter One of the FILTER_* constants.
     * @return array<int, array>
     */
    public function nodes(string $filter = self::FILTER_ALL_VISIBLE): array {
        switch ($filter) {
            case self::FILTER_STILL_REACHABLE:
                // Accessible now or later; may include activities that unlock in the future.
                return array_filter($this->nodes, fn($n) => $n['access_now']['visible']
                    && in_array($n['future_access']['value'], ['pass', 'later'], true));
            case self::FILTER_STILL_OPEN:
                // Something the learner can act on now (#61): accessible now, not succeeded,
                // not finally failed. Locked activities that only open later are excluded.
                return array_filter($this->nodes, fn($n) => self::actionable($n));
            default:
                return array_filter($this->nodes, fn($n) => $n['access_now']['visible']);
        }
    }

    /**
     * Next actionable activities: accessible now, trackable or gradable, not done.
     *
     * @return int[] cmids in course order.
     */
    public function next_steps(): array {
        $out = [];
        foreach ($this->nodes as $cmid => $node) {
            if ($node['access_now']['accessible'] && $node['completion']['tracking'] !== 'none' && !self::done($node)) {
                $out[] = $cmid;
            }
        }
        return $out;
    }

    /**
     * Visible but currently locked activities.
     *
     * @return int[]
     */
    public function blocked(): array {
        return array_keys(array_filter($this->nodes, fn($n) => $n['access_now']['visible'] && !$n['access_now']['accessible']));
    }

    /**
     * Analysis scope (scope, time base, profile label, truncation).
     *
     * @return array
     */
    public function scope(): array {
        return $this->scope;
    }

    /**
     * Whether an activity is done: completed successfully, i.e. passed where a pass grade is configured.
     *
     * A received grade alone is not success, and neither is a completion whose grade is below the
     * pass grade (#61). Only learner-visible information is used.
     *
     * @param array $node Node.
     * @return bool
     */
    public static function done(array $node): bool {
        return self::outcome($node) === self::OUTCOME_SUCCEEDED;
    }

    /**
     * Whether the learner can act on an activity now.
     *
     * @param array $node Node.
     * @return bool
     */
    public static function actionable(array $node): bool {
        return $node['access_now']['visible'] && $node['access_now']['accessible']
            && !in_array(self::outcome($node), [self::OUTCOME_SUCCEEDED, self::OUTCOME_FAILED_FINAL], true);
    }

    /**
     * Learner outcome of an activity from the public DTO fields.
     *
     * @param array $node Node.
     * @return string One of the OUTCOME_* constants.
     */
    public static function outcome(array $node): string {
        if (isset($node['outcome']) && is_string($node['outcome'])) {
            return $node['outcome'];
        }
        return self::compute_outcome($node['completion'], $node['grade'], $node['recovery']['status'] ?? recovery::UNKNOWN);
    }

    /**
     * Derive the outcome from completion, grade and recovery (all already redacted for the learner).
     *
     * @param array  $completion Completion block of the DTO.
     * @param array  $grade      Grade block of the DTO.
     * @param string $recovery   Recovery status.
     * @return string
     */
    public static function compute_outcome(array $completion, array $grade, string $recovery): string {
        $haspass = $grade['gradepass_pct'] !== null;
        $passed = $completion['passed'] ?? null;
        $failed = false;
        if ($completion['tracking'] !== 'none') {
            $state = $completion['state'];
            if ($state === 2) {
                return self::OUTCOME_SUCCEEDED;
            }
            if ($state === 3) {
                $failed = true;
            } else if ($state === 1) {
                if (!$haspass || $passed === true) {
                    return self::OUTCOME_SUCCEEDED;
                }
                if ($passed === null) {
                    return self::OUTCOME_PASS_UNKNOWN;
                }
                $failed = true;
            } else if ($grade['status'] === 'received_failed') {
                $failed = true;
            }
        } else {
            switch ($grade['status']) {
                case 'received_passed':
                    return self::OUTCOME_SUCCEEDED;
                case 'received_failed':
                    $failed = true;
                    break;
                case 'received_unknown_pass_status':
                case 'hidden_or_unavailable':
                    return self::OUTCOME_PASS_UNKNOWN;
            }
        }
        if ($failed) {
            return $recovery === recovery::EXHAUSTED ? self::OUTCOME_FAILED_FINAL : self::OUTCOME_FAILED_RECOVERABLE;
        }
        return self::OUTCOME_OPEN;
    }

    /**
     * Machine-readable export.
     *
     * @return array
     */
    public function to_array(): array {
        return ['analysis_scope' => $this->scope, 'activities' => array_values($this->nodes)];
    }
}
