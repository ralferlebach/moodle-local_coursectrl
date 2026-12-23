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
 * Tests for group_resolver.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\group_resolver::class)]
/**
 * Unit tests for group_resolver using the Moodle test DB.
 *
 * @covers \local_coursectrl\local\analysis\group_resolver
 */
final class group_resolver_test extends \advanced_testcase {
    /**
     * Returns false for a group that does not exist in the course.
     * @return void
     */
    public function test_group_exists_returns_false_for_unknown_group(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $resolver = new group_resolver((int) $course->id);
        $this->assertFalse($resolver->group_exists(99999));
    }

    /**
     * Returns true for a group that was created in the course.
     * @return void
     */
    public function test_group_exists_returns_true_for_known_group(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $resolver = new group_resolver((int) $course->id);
        $this->assertTrue($resolver->group_exists((int) $group->id));
    }

    /**
     * Returns false for a grouping that does not exist in the course.
     * @return void
     */
    public function test_grouping_exists_returns_false_for_unknown(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $resolver = new group_resolver((int) $course->id);
        $this->assertFalse($resolver->grouping_exists(99999));
    }

    /**
     * Returns true for a grouping that was created in the course.
     * @return void
     */
    public function test_grouping_exists_returns_true_for_known(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $grouping = $this->getDataGenerator()->create_grouping(['courseid' => $course->id]);
        $resolver = new group_resolver((int) $course->id);
        $this->assertTrue($resolver->grouping_exists((int) $grouping->id));
    }

    /**
     * get_groups_for_template returns all course groups as id/name pairs.
     * @return void
     */
    public function test_get_groups_for_template_returns_all_groups(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_group(['courseid' => $course->id, 'name' => 'Alpha']);
        $this->getDataGenerator()->create_group(['courseid' => $course->id, 'name' => 'Beta']);
        $resolver = new group_resolver((int) $course->id);
        $groups = $resolver->get_groups_for_template();
        $this->assertCount(2, $groups);
        $names = array_column($groups, 'name');
        $this->assertContains('Alpha', $names);
        $this->assertContains('Beta', $names);
    }

    /**
     * get_group_name returns null for an unknown group id.
     * @return void
     */
    public function test_get_group_name_returns_null_for_unknown(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $resolver = new group_resolver((int) $course->id);
        $this->assertNull($resolver->get_group_name(99999));
    }

    /**
     * get_group_name returns the group name for a known group.
     * @return void
     */
    public function test_get_group_name_returns_name(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group([
            'courseid' => $course->id,
            'name' => 'TestGroup',
        ]);
        $resolver = new group_resolver((int) $course->id);
        $this->assertSame('TestGroup', $resolver->get_group_name((int) $group->id));
    }

    /**
     * Data from a different course is not returned.
     * @return void
     */
    public function test_groups_are_scoped_to_course(): void {
        $this->resetAfterTest();
        $course1 = $this->getDataGenerator()->create_course();
        $course2 = $this->getDataGenerator()->create_course();
        $group = $this->getDataGenerator()->create_group(['courseid' => $course1->id]);
        $resolver = new group_resolver((int) $course2->id);
        $this->assertFalse($resolver->group_exists((int) $group->id));
    }

    /**
     * One rule for simulation, stored scenarios, deep analysis and graph: a group implies every
     * grouping containing it; groups of other courses imply nothing (#63).
     */
    public function test_derive_grouping_ids(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        [$g1, $g2, $g3] = array_map(
            fn () => (int) $gen->create_group(['courseid' => $course->id])->id,
            range(1, 3)
        );
        [$gg1, $gg2] = array_map(fn () => (int) $gen->create_grouping(['courseid' => $course->id])->id, range(1, 2));
        foreach ([[$gg1, $g1], [$gg2, $g1], [$gg1, $g2]] as [$groupingid, $groupid]) {
            $gen->create_grouping_group(['groupingid' => $groupingid, 'groupid' => $groupid]);
        }
        $foreign = (int) $gen->create_group(['courseid' => $gen->create_course()->id])->id;
        $expected = [
            [[], []], [[$g1], [$gg1, $gg2]], [[$g2], [$gg1]], [[$g3], []], [[$g1, $g2], [$gg1, $gg2]],
            [[$foreign], []], [[$g3, $foreign, 0], []],
        ];
        $resolver = new group_resolver((int) $course->id);
        $structure = \local_coursectrl\local\evidence\course_structure::load((int) $course->id);
        foreach ($expected as [$groups, $groupings]) {
            $this->assertSame($groupings, $resolver->derive_grouping_ids($groups));
            $this->assertSame($groupings, $structure->derive_groupings($groups));
            $payload = ['timestamp' => 1767225600, 'groupids' => $groups, 'groupingids' => [$gg1, $gg2]];
            $scenario = \local_coursectrl\local\simulation\simulation_scenario::from_payload(
                $payload,
                (int) $course->id,
                [],
                $resolver->get_group_ids(),
                $resolver->get_grouping_ids(),
                '1',
                $resolver->get_grouping_groups()
            )['scenario'];
            $this->assertSame($groupings, $scenario->groupingids);
        }
        // A changed assignment counts from the next request on.
        groups_unassign_grouping($gg2, $g1);
        $this->assertSame([$gg1], (new group_resolver((int) $course->id))->derive_grouping_ids([$g1]));
    }
}
