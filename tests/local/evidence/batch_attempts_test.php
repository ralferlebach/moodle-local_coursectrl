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
 * Batched attempt reads and secondary grade items (#47, performance).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\simulation\learner_state;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\activity_evidence_graph_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\recovery::class)]
/**
 * Batch attempts and grade item mapping.
 *
 * @covers \local_coursectrl\local\evidence\activity_evidence_graph_service
 * @covers \local_coursectrl\local\evidence\recovery
 */
final class batch_attempts_test extends \advanced_testcase {
    /**
     * Attempts of all quizzes are read at once: more quizzes cost no further queries.
     */
    public function test_facts_are_read_once_per_module_type(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $student = $gen->create_user();
        $reads = [];
        foreach ([2, 12] as $number) {
            $course = $gen->create_course();
            $gen->enrol_user($student->id, $course->id, 'student');
            $cmids = [];
            for ($i = 0; $i < $number; $i++) {
                $cmids[] = (int) $gen->create_module('quiz', ['course' => $course->id, 'attempts' => 2])->cmid;
            }
            // The first call fills core's group cache.
            (new \coursectrlmod_quiz\adapter())->get_recovery_facts($cmids, (int) $student->id, time());
            $before = $DB->perf_get_reads();
            $facts = (new \coursectrlmod_quiz\adapter())->get_recovery_facts($cmids, (int) $student->id, time());
            $reads[] = $DB->perf_get_reads() - $before;
            $this->assertCount($number, $facts);
        }
        $this->assertSame($reads[0], $reads[1]);
    }

    /**
     * Conditions on secondary grade items and the course total are unknown, never borrowed from the main grade (#47).
     */
    public function test_secondary_grade_items_are_unknown(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $workshop = $gen->create_module('workshop', ['course' => $course->id]);
        $secondary = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'workshop',
            'iteminstance' => $workshop->id, 'itemnumber' => 1]);
        $main = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'workshop',
            'iteminstance' => $workshop->id, 'itemnumber' => 0]);
        $total = (int) \grade_item::fetch_course_item((int) $course->id)->id;
        $tree = fn (int $id) => json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'grade', 'id' => $id, 'min' => 10]]]);
        $onsecondary = $gen->create_module('page', ['course' => $course->id, 'availability' => $tree($secondary)]);
        $ontotal = $gen->create_module('page', ['course' => $course->id, 'availability' => $tree($total)]);
        $onmain = $gen->create_module('page', ['course' => $course->id, 'availability' => $tree($main)]);

        $structure = course_structure::load((int) $course->id);
        $this->assertNull($structure->meta->gradeitemmap[$secondary]['cmid']);
        $this->assertSame((int) $workshop->cmid, $structure->meta->gradeitemmap[$main]['cmid']);
        $graded = new learner_state(time(), [], [], [], [(int) $workshop->cmid => 90.0]);
        $graph = (new activity_evidence_graph_service($structure))->build(new hypothetical_profile_context($structure, $graded));
        $this->assertSame('unknown', $graph->get((int) $onsecondary->cmid)['access_now']['status']);
        $this->assertSame('unknown', $graph->get((int) $ontotal->cmid)['access_now']['status']);
        $this->assertTrue($graph->get((int) $onmain->cmid)['access_now']['accessible']);
    }
}
