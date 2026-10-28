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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\real_learner_context::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\recovery::class)]
/**
 * Batch attempts and grade item mapping.
 *
 * @covers \local_coursectrl\local\evidence\real_learner_context
 * @covers \local_coursectrl\local\evidence\recovery
 */
final class batch_attempts_test extends \advanced_testcase {
    /**
     * Attempts of all quizzes are read in one query and match the single-activity count.
     */
    public function test_attempts_are_read_once_per_module_type(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $quizzes = [];
        for ($i = 0; $i < 6; $i++) {
            $quizzes[] = $gen->create_module('quiz', ['course' => $course->id, 'attempts' => 2]);
        }
        foreach ([[0, 1], [0, 2], [3, 1]] as [$index, $number]) {
            $DB->insert_record('quiz_attempts', (object) ['quiz' => $quizzes[$index]->id, 'userid' => $student->id,
                'attempt' => $number, 'uniqueid' => random_int(100000, 999999), 'layout' => '', 'currentpage' => 0,
                'preview' => 0, 'state' => 'finished', 'timestart' => time(), 'timefinish' => time(),
                'timemodified' => time(), 'timemodifiedoffline' => 0, 'sumgrades' => 1]);
        }
        recovery::reset_caches();
        $structure = course_structure::load((int) $course->id);
        $context = new real_learner_context($structure, (int) $student->id);
        recovery::prime(array_map(fn ($cm) => (string) $cm['modname'], $structure->cms));

        $reads = $DB->perf_get_reads();
        $first = $context->get_attempts_used((int) $quizzes[0]->cmid);
        $afterfirst = $DB->perf_get_reads();
        $all = array_map(fn ($q) => $context->get_attempts_used((int) $q->cmid), $quizzes);
        $this->assertSame(1, $afterfirst - $reads, 'One query for the attempts of all quizzes');
        $this->assertSame($afterfirst, $DB->perf_get_reads(), 'No further queries for the other quizzes');
        $this->assertSame(2, $first);
        $adapter = new \coursectrlmod_quiz\adapter();
        foreach ($quizzes as $i => $quiz) {
            $this->assertSame($adapter->count_attempts((int) $quiz->cmid, (int) $student->id), $all[$i]);
        }
    }

    /**
     * Assignment and lesson batch counts agree with the single counts.
     */
    public function test_assign_and_lesson_batch_match_single_counts(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course();
        $student = $gen->create_and_enrol($course, 'student');
        $a1 = $gen->create_module('assign', ['course' => $course->id]);
        $a2 = $gen->create_module('assign', ['course' => $course->id]);
        $DB->insert_record('assign_submission', (object) ['assignment' => $a1->id, 'userid' => $student->id,
            'status' => 'submitted', 'attemptnumber' => 1, 'latest' => 1, 'timecreated' => time(),
            'timemodified' => time(), 'groupid' => 0]);
        $l1 = $gen->create_module('lesson', ['course' => $course->id]);
        $DB->insert_record('lesson_grades', (object) ['lessonid' => $l1->id, 'userid' => $student->id, 'grade' => 50,
            'late' => 0, 'completed' => time()]);

        $assign = new \coursectrlmod_assign\adapter();
        $batch = $assign->count_attempts_batch([(int) $a1->cmid, (int) $a2->cmid], (int) $student->id);
        $this->assertSame([(int) $a1->cmid => 2, (int) $a2->cmid => 0], $batch);
        $this->assertSame($assign->count_attempts((int) $a1->cmid, (int) $student->id), $batch[(int) $a1->cmid]);
        $lesson = new \coursectrlmod_lesson\adapter();
        $this->assertSame([(int) $l1->cmid => 1], $lesson->count_attempts_batch([(int) $l1->cmid], (int) $student->id));
        $this->assertSame([], $lesson->count_attempts_batch([], (int) $student->id));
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
