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

use local_coursectrl\local\simulation\learner_state;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\real_learner_context::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\activity_evidence_graph_service::class)]
/**
 * Core access versus simulated access on the same facts (issue #70 DoD, issue #66 DoD2).
 *
 * A real student's data is read through core; the same facts are then fed to the engine as a
 * hypothetical profile. For every activity the engine must reach the decision core reached.
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\evidence\real_learner_context
 * @covers     \local_coursectrl\local\evidence\activity_evidence_graph_service
 */
final class core_comparison_test extends \advanced_testcase {
    /**
     * Availability JSON for AND conditions.
     *
     * @param array $c Conditions.
     * @param string $op Operator.
     * @return string
     */
    private static function tree(array $c, string $op = '&'): string {
        $tree = ['op' => $op, 'c' => $c];
        if ($op === '&' || $op === '!|') {
            $tree['showc'] = array_fill(0, count($c), true);
        } else {
            $tree['show'] = true;
        }
        return json_encode($tree);
    }

    /**
     * Same decisions as core for a realistic mix of conditions and learner facts.
     */
    public function test_engine_matches_core(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $student = $gen->create_and_enrol($course, 'student');
        $g1 = (int) $gen->create_group(['courseid' => $course->id])->id;
        $g2 = (int) $gen->create_group(['courseid' => $course->id])->id;
        $grouping = (int) $gen->create_grouping(['courseid' => $course->id])->id;
        $gen->create_grouping_group(['groupingid' => $grouping, 'groupid' => $g1]);
        $othergrouping = (int) $gen->create_grouping(['courseid' => $course->id])->id;
        $gen->create_grouping_group(['groupingid' => $othergrouping, 'groupid' => $g2]);
        $gen->create_group_member(['groupid' => $g1, 'userid' => $student->id]);

        $page = fn(string $name, ?string $availability = null, array $extra = []) => (int) $gen->create_module(
            'page',
            ['course' => $course->id, 'name' => $name, 'completion' => COMPLETION_TRACKING_MANUAL,
            'availability' => $availability] + $extra
        )->cmid;
        $done = $page('Done');
        $open = $page('Open');
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Graded', 'grade' => 100]);
        $ungraded = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Ungraded', 'grade' => 100]);
        $item = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'assign', 'iteminstance' => $assign->id]);
        $item2 = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'assign', 'iteminstance' => $ungraded->id]);
        $now = time();

        $cases = [
            'after done' => $page('After done', self::tree([['type' => 'completion', 'cm' => $done, 'e' => 1]])),
            'after open' => $page('After open', self::tree([['type' => 'completion', 'cm' => $open, 'e' => 1]])),
            'open must be incomplete' => $page('Not open', self::tree([['type' => 'completion', 'cm' => $open, 'e' => 0]])),
            'not done' => $page('Not done', self::tree([['type' => 'completion', 'cm' => $done, 'e' => 1]], '!&')),
            'date past' => $page('Date past', self::tree([['type' => 'date', 'd' => '>=', 't' => $now - DAYSECS]])),
            'date future' => $page('Date future', self::tree([['type' => 'date', 'd' => '>=', 't' => $now + DAYSECS]])),
            'until past' => $page('Until past', self::tree([['type' => 'date', 'd' => '<', 't' => $now - DAYSECS]])),
            'any group' => $page('Any group', self::tree([['type' => 'group']])),
            'group 1' => $page('Group 1', self::tree([['type' => 'group', 'id' => $g1]])),
            'group 2' => $page('Group 2', self::tree([['type' => 'group', 'id' => $g2]])),
            'grouping' => $page('Grouping', self::tree([['type' => 'grouping', 'id' => $grouping]])),
            'other grouping' => $page('Other grouping', self::tree([['type' => 'grouping', 'id' => $othergrouping]])),
            'own grouping' => $page(
                'Own grouping',
                self::tree([['type' => 'grouping', 'activity' => true]]),
                ['groupingid' => $grouping]
            ),
            'grade >= 50' => $page('Grade 50', self::tree([['type' => 'grade', 'id' => $item, 'min' => 50]])),
            'grade >= 90' => $page('Grade 90', self::tree([['type' => 'grade', 'id' => $item, 'min' => 90]])),
            'grade < 90' => $page('Below 90', self::tree([['type' => 'grade', 'id' => $item, 'max' => 90]])),
            'no grade yet' => $page('No grade', self::tree([['type' => 'grade', 'id' => $item2, 'min' => 10]])),
            'or' => $page('Or', self::tree([['type' => 'group', 'id' => $g2],
                ['type' => 'completion', 'cm' => $done, 'e' => 1]], '|')),
            'nor' => $page('Nor', self::tree([['type' => 'group', 'id' => $g2], ['type' => 'group', 'id' => $g1]], '!|')),
            'nested' => $page('Nested', json_encode(['op' => '&', 'showc' => [true, true], 'c' => [
                ['op' => '|', 'c' => [['type' => 'group', 'id' => $g2], ['type' => 'date', 'd' => '<', 't' => $now + DAYSECS]]],
                ['type' => 'completion', 'cm' => $open, 'e' => 0],
            ]])),
        ];

        // Learner facts: "Done" completed, graded 80 / 100 on "Graded".
        $completion = new \completion_info($course);
        $completion->update_state(get_fast_modinfo($course)->get_cm($done), COMPLETION_COMPLETE, $student->id);
        grade_update(
            'mod/assign',
            $course->id,
            'mod',
            'assign',
            $assign->id,
            0,
            ['userid' => $student->id, 'rawgrade' => 80]
        );
        rebuild_course_cache((int) $course->id, true);

        $structure = course_structure::load((int) $course->id);
        $service = new activity_evidence_graph_service($structure);
        $real = new real_learner_context($structure, (int) $student->id, $now);
        $realgraph = $service->build($real);
        $simulated = $service->build(new hypothetical_profile_context($structure, new learner_state(
            $now,
            $real->get_state()->completions,
            $real->get_state()->groupids,
            [],
            $real->get_state()->grades
        )));

        $table = [];
        $mismatch = false;
        foreach ($cases as $label => $cmid) {
            $core = $realgraph->get($cmid)['access_now']['accessible'];
            $engine = $simulated->get($cmid)['access_now']['accessible'];
            $table[] = sprintf('%-24s core=%-5s simulation=%-5s', $label, var_export($core, true), var_export($engine, true));
            $mismatch = $mismatch || $core !== $engine;
            $this->assertNotContains('core.disagreement', $realgraph->get($cmid)['evidence'], $label);
            $this->assertSame('core', $realgraph->get($cmid)['access_now']['source']);
        }
        $this->assertFalse($mismatch, "Core access vs. simulation:\n" . implode("\n", $table));

        // Spot checks of the expected decisions.
        $this->assertTrue($realgraph->get($cases['after done'])['access_now']['accessible']);
        $this->assertFalse($realgraph->get($cases['group 2'])['access_now']['accessible']);
        $this->assertTrue($realgraph->get($cases['grade >= 50'])['access_now']['accessible']);
        $this->assertFalse($realgraph->get($cases['no grade yet'])['access_now']['accessible']);
        $this->assertSame('real_learner', $realgraph->scope()['scope']);
        $this->assertArrayNotHasKey('userid', $realgraph->scope());
    }

    /**
     * Real context: hidden activities are excluded and hidden grades are not exposed.
     */
    public function test_real_context_privacy(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $student = $gen->create_and_enrol($course, 'student');
        $hidden = (int) $gen->create_module('page', ['course' => $course->id, 'name' => 'Secret', 'visible' => 0,
            'completion' => COMPLETION_TRACKING_MANUAL])->cmid;
        $after = (int) $gen->create_module('page', ['course' => $course->id, 'name' => 'After secret',
            'completion' => COMPLETION_TRACKING_MANUAL,
            'availability' => self::tree([['type' => 'completion', 'cm' => $hidden, 'e' => 1]])])->cmid;
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Hidden grade', 'grade' => 100]);
        grade_update(
            'mod/assign',
            $course->id,
            'mod',
            'assign',
            $assign->id,
            0,
            ['userid' => $student->id, 'rawgrade' => 40]
        );
        $DB->set_field('grade_items', 'hidden', 1, ['itemmodule' => 'assign', 'iteminstance' => $assign->id]);
        rebuild_course_cache((int) $course->id, true);

        $structure = course_structure::load((int) $course->id);
        $graph = (new activity_evidence_graph_service($structure))->build(
            new real_learner_context($structure, (int) $student->id)
        );
        $this->assertNull($graph->get($hidden));
        $node = $graph->get($after);
        $this->assertNotNull($node);
        $this->assertSame([], $node['prerequisites']);
        $this->assertContains('prerequisite.hidden', $node['evidence']);
        foreach ($node['future_access']['blocking_reasons'] as $reason) {
            $this->assertArrayNotHasKey('cmid', $reason);
        }
        $gradenode = $graph->get((int) $assign->cmid);
        $this->assertSame('hidden_or_unavailable', $gradenode['grade']['status']);
        $this->assertNull($gradenode['grade']['grade_pct']);
        $this->assertStringNotContainsString('Secret', json_encode($graph->to_array()));
    }
}
