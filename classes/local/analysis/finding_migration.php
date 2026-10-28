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

/**
 * Maps every finding type to the evidence model of issue #71 (migration old type → evidence code).
 *
 * New evidence findings already carry status and case class. Rule-check findings (dead ends,
 * consistency) and findings persisted by older versions are annotated here, so the report, the
 * export and old stored results use one vocabulary. The table is documented in
 * docs/deep-analysis.md.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class finding_migration {
    /** @var array<string, array{0: string, 1: string}> Old type => [case class, status]. */
    public const MAP = [
        'journey_unreachable' => ['unknown_behavior', 'conditional'],
        'journey_unreachable_group' => ['unknown_behavior', 'conditional'],
        'completion_unreachable' => ['impossible_completion_criterion', 'conditional'],
        'completion_reachable' => ['completion_reachable', 'not_applicable'],
        'remedial_path_available' => ['remedial_path', 'not_applicable'],
        'dep_on_hidden' => ['impossible_prerequisite', 'confirmed'],
        'hidden_with_dependents' => ['impossible_prerequisite', 'confirmed'],
        'circular_dep' => ['impossible_prerequisite', 'confirmed'],
        'circular_dep_transitive' => ['impossible_prerequisite', 'confirmed'],
        'completion_required_no_tracking' => ['impossible_prerequisite', 'confirmed'],
        'completion_no_tracking' => ['impossible_prerequisite', 'confirmed'],
        'dangling_dep' => ['impossible_prerequisite', 'confirmed'],
        'dangling_group' => ['group_conflict', 'confirmed'],
        'dangling_grouping' => ['group_conflict', 'confirmed'],
        'impossible_dep' => ['impossible_prerequisite', 'confirmed'],
        'deadline_before_dep_window' => ['deadline_too_early', 'confirmed'],
        'completionexpected_after_deadline' => ['deadline_too_early', 'confirmed'],
        'completionexpected_gap_exceeds_threshold' => ['date_consistency', 'confirmed'],
        'completionexpected_window' => ['deadline_too_early', 'confirmed'],
        'temporal_conflict' => ['timing_deadlock', 'confirmed'],
        'date_coupling' => ['date_consistency', 'confirmed'],
        'r0_after_course_end' => ['date_consistency', 'confirmed'],
        'r0_before_course_start' => ['date_consistency', 'confirmed'],
        'r0_deadline_in_past' => ['date_consistency', 'confirmed'],
        'r1_hidden' => ['impossible_prerequisite', 'confirmed'],
        'r1_not_accessible' => ['impossible_prerequisite', 'conditional'],
        'long_dep_chain' => ['structure_hint', 'not_applicable'],
    ];

    /**
     * Annotate a finding with status, case class, evidence code and certainty.
     *
     * @param array $item Finding.
     * @return array
     */
    public static function annotate(array $item): array {
        $type = (string) ($item['type'] ?? 'unknown');
        $legacy = array_key_exists('probability', $item);
        unset($item['probability']);
        if (isset($item['score_detail']['probability_points'])) {
            $item['score_detail']['status_points'] = $item['score_detail']['probability_points'];
            unset($item['score_detail']['probability_points']);
        }
        if (!empty($item['case_class']) && !empty($item['status']) && !$legacy) {
            $item['evidence_code'] = $item['evidence_code'] ?? ('evidence.' . $item['case_class']);
            return $item;
        }
        [$caseclass, $status] = self::MAP[$type] ?? ['rule_check', 'confirmed'];
        if ($legacy && in_array($type, ['journey_unreachable', 'journey_unreachable_group', 'completion_unreachable'], true)) {
            // Results of the old journey simulation cannot be re-interpreted reliably: run again.
            $item['legacy'] = true;
        }
        $item['case_class'] = $item['case_class'] ?? $caseclass;
        $item['status'] = $legacy || empty($item['status']) ? $status : $item['status'];
        $item['evidence_code'] = 'evidence.' . $item['case_class'];
        $item['certainty'] = $item['certainty'] ?? ($item['status'] === 'confirmed' ? 'certain' : 'uncertain');
        return $item;
    }
}
