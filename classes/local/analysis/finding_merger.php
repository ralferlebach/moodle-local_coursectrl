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
 * One identity and one deduplication for static and evidence-graph findings.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

/**
 * Merges findings of the static rule checks and of the evidence graph (#70, #71).
 *
 * Every finding gets a source ('static' or 'graph') and a stable finding id derived from
 * its identity: case class plus affected activities. When the static checks and the
 * evidence graph report the same reachability problem for the same activities, one card
 * remains: the graph finding (it carries status, cause, witness and actions), annotated
 * with the static rules that corroborate it. Date and structure rule checks describe
 * distinct issues of one activity and are never folded; exact duplicates are.
 */
final class finding_merger {
    /** @var string[] Case classes that describe reachability and can be folded across sources. */
    private const FOLDABLE = [
        'impossible_prerequisite',
        'group_conflict',
        'timing_deadlock',
        'deadline_too_early',
        'impossible_completion_criterion',
    ];

    /** @var array<string, int> Status strength for merging. */
    private const STATUS_RANK = ['confirmed' => 3, 'conditional' => 2, 'unknown' => 1, 'not_applicable' => 0];

    /** @var array<string, int> Severity strength for merging. */
    private const SEVERITY_RANK = ['error' => 3, 'warning' => 2, 'notice' => 1, 'info' => 0];

    /**
     * Identity of a finding: case class and the sorted affected activities.
     *
     * @param array $item Annotated finding.
     * @return string
     */
    public static function identity(array $item): string {
        $cmids = array_map('intval', $item['cmids'] ?? []);
        sort($cmids);
        return ($item['case_class'] ?? 'rule_check') . '|' . implode(',', $cmids);
    }

    /**
     * Source of a finding.
     *
     * @param array $item Finding.
     * @return string 'graph' or 'static'.
     */
    public static function source(array $item): string {
        return in_array($item['type'] ?? '', ['evidence_blockage', 'completion_unreachable', 'deadline_before_access'], true)
            ? 'graph' : 'static';
    }

    /**
     * Merge annotated findings from both sources.
     *
     * @param array[] $items Annotated findings (finding_migration::annotate()).
     * @return array[]
     */
    public static function merge(array $items): array {
        $out = [];
        $seen = [];
        $graphbyidentity = [];
        foreach ($items as $item) {
            $item['source'] = self::source($item);
            $identity = self::identity($item);
            $idsource = $item['source'] === 'graph' ? 'graph' : ($item['type'] ?? '');
            $item['finding_id'] = substr(sha1($identity . '|' . $idsource), 0, 16);
            $item['sources'] = [$item['source'] . ':' . ($item['type'] ?? 'unknown')];
            $exact = $identity . '|' . ($item['type'] ?? '') . '|' . md5(json_encode($item['message_params'] ?? []));
            if (isset($seen[$exact])) {
                // Exact duplicate (same rule, same activities, same parameters).
                continue;
            }
            $seen[$exact] = true;
            if ($item['source'] === 'graph' && in_array($item['case_class'] ?? '', self::FOLDABLE, true)) {
                $graphbyidentity[$identity] = count($out);
            }
            $out[] = $item;
        }
        // Fold corroborating static findings into the graph finding with the same identity.
        $result = [];
        foreach ($out as $index => $item) {
            $identity = self::identity($item);
            if (
                $item['source'] === 'static'
                && in_array($item['case_class'] ?? '', self::FOLDABLE, true)
                && isset($graphbyidentity[$identity])
            ) {
                $target = $graphbyidentity[$identity];
                $out[$target]['sources'][] = 'static:' . ($item['type'] ?? 'unknown');
                $out[$target]['corroborated_by'][] = $item['type'] ?? 'unknown';
                if ((self::STATUS_RANK[$item['status'] ?? 'unknown'] ?? 1) > (self::STATUS_RANK[$out[$target]['status']] ?? 1)) {
                    $out[$target]['status'] = $item['status'];
                    $out[$target]['status_source'] = 'static:' . ($item['type'] ?? 'unknown');
                }
                if (
                    (self::SEVERITY_RANK[$item['severity'] ?? 'notice'] ?? 1)
                    > (self::SEVERITY_RANK[$out[$target]['severity'] ?? 'notice'] ?? 1)
                ) {
                    $out[$target]['severity'] = $item['severity'];
                }
                $out[$target]['score'] = max((int) ($out[$target]['score'] ?? 0), (int) ($item['score'] ?? 0));
                continue;
            }
            $result[$index] = true;
        }
        $merged = [];
        foreach ($out as $index => $item) {
            if (isset($result[$index])) {
                $item['sources'] = array_values(array_unique($item['sources']));
                $merged[] = $item;
            }
        }
        return $merged;
    }
}
