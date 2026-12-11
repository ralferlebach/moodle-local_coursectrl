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
 * Tests for group profile extraction with groups in several groupings (#65).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

use local_coursectrl\local\inventory\inventory_service;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\group_profile_extractor::class)]
/**
 * Unit tests for group_profile_extractor.
 *
 * @covers \local_coursectrl\local\analysis\group_profile_extractor
 */
final class group_profile_extractor_test extends \advanced_testcase {
    /**
     * Availability JSON for one condition.
     *
     * @param string $type 'group' or 'grouping'.
     * @param int    $id   Group or grouping id (0 = any group).
     * @return string
     */
    private function only(string $type, int $id): string {
        return json_encode(['op' => '&', 'showc' => [true], 'c' => [['type' => $type, 'id' => $id]]]);
    }

    /**
     * Profiles of a course.
     *
     * @param int $courseid Course id.
     * @param int $cap      Profile cap.
     * @return array [profiles, truncated]
     */
    private function profiles(int $courseid, int $cap = 64): array {
        $extractor = new group_profile_extractor($cap);
        $cms = (new inventory_service())->build_for_course($courseid)->cms;
        return [$extractor->extract($courseid, $cms), $extractor->is_truncated()];
    }

    /**
     * A group in two groupings keeps both memberships.
     */
    public function test_group_in_two_groupings_keeps_both(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $g1 = $gen->create_group(['courseid' => $course->id, 'name' => 'G1']);
        $gg1 = $gen->create_grouping(['courseid' => $course->id, 'name' => 'GG1']);
        $gg2 = $gen->create_grouping(['courseid' => $course->id, 'name' => 'GG2']);
        $gen->create_grouping_group(['groupingid' => $gg1->id, 'groupid' => $g1->id]);
        $gen->create_grouping_group(['groupingid' => $gg2->id, 'groupid' => $g1->id]);
        $gen->create_module('page', ['course' => $course->id, 'availability' => $this->only('grouping', (int) $gg1->id)]);
        $gen->create_module('page', ['course' => $course->id, 'availability' => $this->only('grouping', (int) $gg2->id)]);

        [$profiles, $truncated] = $this->profiles((int) $course->id);

        // The interactive simulation and the evidence graph derive both groupings from G1 as well.
        $structure = \local_coursectrl\local\evidence\course_structure::load((int) $course->id);
        $derived = $structure->derive_groupings([(int) $g1->id]);
        sort($derived);
        $expectedgroupings = [(int) $gg1->id, (int) $gg2->id];
        sort($expectedgroupings);
        $this->assertSame($expectedgroupings, $derived);
        $meta = \local_coursectrl\local\simulation\course_meta::load((int) $course->id);
        $this->assertContains((int) $g1->id, $meta->groupinggroups[(int) $gg1->id]);
        $this->assertContains((int) $g1->id, $meta->groupinggroups[(int) $gg2->id]);

        $this->assertFalse($truncated);
        $withg1 = array_values(array_filter($profiles, fn ($p) => $p['groupids'] === [(int) $g1->id]));
        $this->assertCount(1, $withg1);
        $expected = [(int) $gg1->id, (int) $gg2->id];
        sort($expected);
        $this->assertSame($expected, $withg1[0]['groupingids']);
        $this->assertSame([], $profiles[0]['groupids'], 'No-group profile first');
    }

    /**
     * Learners in two groups of the same grouping are covered (no "exactly one per grouping" assumption).
     */
    public function test_multiple_memberships_in_one_grouping_are_covered(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $gg = $gen->create_grouping(['courseid' => $course->id]);
        $g1 = $gen->create_group(['courseid' => $course->id]);
        $g2 = $gen->create_group(['courseid' => $course->id]);
        $gen->create_grouping_group(['groupingid' => $gg->id, 'groupid' => $g1->id]);
        $gen->create_grouping_group(['groupingid' => $gg->id, 'groupid' => $g2->id]);
        $both = json_encode(['op' => '&', 'showc' => [true, true], 'c' => [
            ['type' => 'group', 'id' => (int) $g1->id], ['type' => 'group', 'id' => (int) $g2->id],
        ]]);
        $gen->create_module('page', ['course' => $course->id, 'availability' => $both]);

        [$profiles, $truncated] = $this->profiles((int) $course->id);

        $this->assertFalse($truncated);
        $sets = array_map(fn ($p) => $p['groupids'], $profiles);
        $this->assertContains([(int) $g1->id], $sets);
        $this->assertContains([(int) $g2->id], $sets);
        $this->assertContains([(int) $g1->id, (int) $g2->id], $sets);
    }

    /**
     * Interchangeable groups of a grouping are folded into one representative.
     */
    public function test_interchangeable_groups_are_folded(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $gg = $gen->create_grouping(['courseid' => $course->id]);
        for ($i = 0; $i < 20; $i++) {
            $g = $gen->create_group(['courseid' => $course->id]);
            $gen->create_grouping_group(['groupingid' => $gg->id, 'groupid' => $g->id]);
        }
        $gen->create_module('page', ['course' => $course->id, 'availability' => $this->only('grouping', (int) $gg->id)]);

        [$profiles, $truncated] = $this->profiles((int) $course->id);

        $this->assertFalse($truncated, '20 equivalent groups are one class, not 2^20 profiles');
        $this->assertCount(2, $profiles);
    }

    /**
     * Too many distinguishable groups: the set is capped and flagged.
     */
    public function test_cap_is_flagged(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        for ($i = 0; $i < 7; $i++) {
            $g = $gen->create_group(['courseid' => $course->id]);
            $gen->create_module('page', ['course' => $course->id, 'availability' => $this->only('group', (int) $g->id)]);
        }
        [$profiles, $truncated] = $this->profiles((int) $course->id, 64);
        $this->assertTrue($truncated);
        $this->assertCount(64, $profiles);
        // Every single-group learner is still covered before the cap applies.
        $singles = array_filter($profiles, fn ($p) => count($p['groupids']) === 1);
        $this->assertCount(7, $singles);
    }

    /**
     * The deep analysis does not report an activity of the second grouping as impossible (#65).
     */
    public function test_deep_analysis_sees_second_grouping(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $g1 = $gen->create_group(['courseid' => $course->id]);
        $gg1 = $gen->create_grouping(['courseid' => $course->id]);
        $gg2 = $gen->create_grouping(['courseid' => $course->id]);
        $gen->create_grouping_group(['groupingid' => $gg1->id, 'groupid' => $g1->id]);
        $gen->create_grouping_group(['groupingid' => $gg2->id, 'groupid' => $g1->id]);
        $p1 = $gen->create_module('page', ['course' => $course->id, 'name' => 'First grouping',
            'completion' => COMPLETION_TRACKING_MANUAL, 'availability' => $this->only('grouping', (int) $gg1->id)]);
        $p2 = $gen->create_module('page', ['course' => $course->id, 'name' => 'Second grouping',
            'completion' => COMPLETION_TRACKING_MANUAL, 'availability' => $this->only('grouping', (int) $gg2->id)]);

        $snapshot = (new inventory_service())->build_for_course((int) $course->id);
        $items = (new risk_assessment_runner())->run(
            $snapshot->cms,
            new dependency_index($snapshot->cms),
            [],
            (int) $course->id
        );
        foreach ($items as $item) {
            if (in_array((int) ($item['cmid'] ?? 0), [(int) $p1->cmid, (int) $p2->cmid], true)) {
                $this->assertNotSame('confirmed', $item['status'] ?? '', json_encode($item));
            }
        }
    }
}
