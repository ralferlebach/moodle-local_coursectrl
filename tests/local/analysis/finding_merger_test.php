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
 * Tests for merging static and evidence-graph findings.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

use local_coursectrl\local\inventory\inventory_service;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\finding_merger::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\risk_assessment_runner::class)]
/**
 * Unit tests for finding_merger.
 *
 * @covers \local_coursectrl\local\analysis\finding_merger
 * @covers \local_coursectrl\local\analysis\risk_assessment_runner
 */
final class finding_merger_test extends \advanced_testcase {
    /**
     * The same problem from both sources becomes one card that names both sources.
     */
    public function test_same_problem_from_both_sources_is_one_card(): void {
        $static = finding_migration::annotate(['type' => 'dep_on_hidden', 'cmids' => [7], 'severity' => 'error',
            'score' => 80, 'probability' => 1.0]);
        $graph = ['type' => 'evidence_blockage', 'cmids' => [7], 'case_class' => 'impossible_prerequisite',
            'status' => 'conditional', 'severity' => 'warning', 'score' => 50, 'riskid' => 0];
        $merged = finding_merger::merge([$static, finding_migration::annotate($graph)]);

        $this->assertCount(1, $merged);
        $card = $merged[0];
        $this->assertSame('evidence_blockage', $card['type']);
        $this->assertSame('graph', $card['source']);
        $this->assertSame(['graph:evidence_blockage', 'static:dep_on_hidden'], $card['sources']);
        $this->assertSame(['dep_on_hidden'], $card['corroborated_by']);
        $this->assertSame('confirmed', $card['status'], 'A deterministic rule upgrades the status');
        $this->assertSame('static:dep_on_hidden', $card['status_source']);
        $this->assertSame('error', $card['severity']);
        $this->assertSame(80, $card['score']);
        $this->assertSame(16, strlen($card['finding_id']));
    }

    /**
     * Distinct date issues of one activity are not folded; exact duplicates are.
     */
    public function test_date_rules_stay_separate_but_exact_duplicates_collapse(): void {
        $a = finding_migration::annotate(['type' => 'date_coupling', 'cmids' => [3], 'message_params' => ['f' => 'a']]);
        $b = finding_migration::annotate(['type' => 'r0_deadline_in_past', 'cmids' => [3]]);
        $merged = finding_merger::merge([$a, $b, $a]);
        $this->assertCount(2, $merged);
        $this->assertSame(['static'], array_values(array_unique(array_column($merged, 'source'))));
    }

    /**
     * Static findings without a graph counterpart remain, with their own source.
     */
    public function test_static_only_finding_remains(): void {
        $static = finding_migration::annotate(['type' => 'circular_dep', 'cmids' => [1, 2]]);
        $graph = finding_migration::annotate(['type' => 'evidence_blockage', 'cmids' => [9],
            'case_class' => 'impossible_prerequisite', 'status' => 'confirmed']);
        $merged = finding_merger::merge([$static, $graph]);
        $this->assertCount(2, $merged);
        $this->assertSame(['static:circular_dep'], $merged[0]['sources']);
        $this->assertNotSame($merged[0]['finding_id'], $merged[1]['finding_id']);
    }

    /**
     * End to end: an activity behind a hidden prerequisite yields one card in the persisted result.
     */
    public function test_runner_reports_hidden_prerequisite_once(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $hidden = $gen->create_module('page', ['course' => $course->id, 'visible' => 0,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $after = $gen->create_module('page', ['course' => $course->id, 'completion' => COMPLETION_TRACKING_MANUAL,
            'availability' => json_encode(['op' => '&', 'showc' => [true],
                'c' => [['type' => 'completion', 'cm' => (int) $hidden->cmid, 'e' => 1]]])]);
        $snapshot = (new inventory_service())->build_for_course((int) $course->id);
        $items = (new risk_assessment_runner())->run(
            $snapshot->cms,
            new dependency_index($snapshot->cms),
            [],
            (int) $course->id
        );

        $cards = array_filter($items, fn ($i) => ($i['case_class'] ?? '') === 'impossible_prerequisite'
            && in_array((int) $after->cmid, array_map('intval', $i['cmids'] ?? []), true)
            && count($i['cmids']) === 1);
        $this->assertCount(1, $cards, json_encode(array_values($cards)));
        $card = reset($cards);
        $this->assertContains('graph:evidence_blockage', $card['sources']);
        foreach ($items as $item) {
            $this->assertArrayHasKey('finding_id', $item);
            $this->assertContains($item['source'], ['static', 'graph']);
        }
    }
}
