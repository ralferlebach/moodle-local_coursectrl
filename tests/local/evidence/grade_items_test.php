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
 * Grade items: every item per activity, course total apart, core's percentage and condition (#47).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\simulation\condition_evaluator;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\course_meta::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(real_learner_context::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\condition_evaluator::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\learner_state::class)]
/**
 * Grade item model tests.
 *
 * @covers \local_coursectrl\local\simulation\course_meta
 * @covers \local_coursectrl\local\evidence\real_learner_context
 * @covers \local_coursectrl\local\simulation\condition_evaluator
 * @covers \local_coursectrl\local\simulation\learner_state
 */
final class grade_items_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * Course with a student.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * Grade item of a module.
     *
     * @param string $modname Module.
     * @param int $instance Instance id.
     * @param int $itemnumber Item number.
     * @return \grade_item
     */
    private function item(string $modname, int $instance, int $itemnumber = 0): \grade_item {
        return \grade_item::fetch(['courseid' => $this->course->id, 'itemtype' => 'mod', 'itemmodule' => $modname,
            'iteminstance' => $instance, 'itemnumber' => $itemnumber]);
    }

    /**
     * Workshop with two items, quiz with one, a course total apart; no item overwrites another.
     */
    public function test_items_per_activity_and_course_total(): void {
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $this->course->id]);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id, 'grade' => 10]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        $submission = $this->item('workshop', (int) $workshop->id, 0);
        $assessment = $this->item('workshop', (int) $workshop->id, 1);
        $course = \grade_item::fetch_course_item($this->course->id);

        $meta = course_structure::load((int) $this->course->id)->meta;

        $this->assertSame([(int) $submission->id, (int) $assessment->id], $meta->gradeitemsbycmid[(int) $workshop->cmid]);
        $this->assertSame([(int) $this->item('quiz', (int) $quiz->id)->id], $meta->gradeitemsbycmid[(int) $quiz->cmid]);
        $this->assertArrayNotHasKey((int) $page->cmid, $meta->gradeitemsbycmid, 'Not graded: no item.');
        $this->assertSame((int) $submission->id, $meta->gradeinfobycmid[(int) $workshop->cmid]['gradeitemid']);
        $this->assertSame((int) $workshop->cmid, $meta->gradeitems[(int) $assessment->id]['cmid']);
        $this->assertSame(1, $meta->gradeitems[(int) $assessment->id]['itemnumber']);
        $this->assertSame((int) $course->id, $meta->courseitemid);
        $this->assertSame('course', $meta->gradeitems[(int) $course->id]['itemtype']);
        $this->assertNull($meta->gradeitems[(int) $course->id]['cmid']);
        $this->assertSame(10.0, $meta->gradeitems[(int) $this->item('quiz', (int) $quiz->id)->id]['grademax']);
    }

    /**
     * Real grades follow core's grade condition for main and secondary items, the course total,
     * scales, overrides, the range limits, a changed maximum and an item of another course.
     */
    public function test_condition_results_match_core(): void {
        $scale = $this->getDataGenerator()->create_scale(['scale' => 'Bad,Fair,Good']);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id, 'grade' => 100]);
        $scaled = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id, 'grade' => -$scale->id]);
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $this->course->id]);
        $othercourse = $this->getDataGenerator()->create_course();
        $foreign = $this->getDataGenerator()->create_module('assign', ['course' => $othercourse->id, 'grade' => 100]);

        $main = $this->item('assign', (int) $assign->id);
        $scaleitem = $this->item('assign', (int) $scaled->id);
        $assessment = $this->item('workshop', (int) $workshop->id, 1);
        $foreignitem = \grade_item::fetch(['courseid' => $othercourse->id, 'itemmodule' => 'assign',
            'iteminstance' => $foreign->id]);
        $main->update_final_grade($this->student->id, 50, 'test');
        $scaleitem->update_final_grade($this->student->id, 2, 'test');
        $assessment->update_final_grade($this->student->id, 15, 'test');
        // Override: the teacher's overridden grade counts, as in core.
        $grade = \grade_grade::fetch(['itemid' => $main->id, 'userid' => $this->student->id]);
        $grade->set_overridden(true);
        $grade->finalgrade = 80;
        $grade->update();
        // A maximum changed after grading: core uses the grade's own raw range.
        $main->grademax = 200;
        $main->update();
        $course = \grade_item::fetch_course_item($this->course->id);
        \grade_regrade_final_grades($this->course->id);

        $conditions = [
            'main 80% >= 80' => ['id' => (int) $main->id, 'min' => 80],
            'main 80% < 80 exclusive' => ['id' => (int) $main->id, 'max' => 80],
            'scale Fair = 50% >= 50' => ['id' => (int) $scaleitem->id, 'min' => 50],
            'scale Fair < 50 exclusive' => ['id' => (int) $scaleitem->id, 'max' => 50],
            'secondary workshop item' => ['id' => (int) $assessment->id, 'min' => 50],
            'course total' => ['id' => (int) $course->id, 'min' => 1],
            'item of another course' => ['id' => (int) $foreignitem->id, 'min' => 0],
        ];
        foreach ($conditions as $label => $condition) {
            $json = json_encode(['op' => '&', 'showc' => [true], 'c' => [['type' => 'grade'] + $condition]]);
            $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'availability' => $json]);
            rebuild_course_cache((int) $this->course->id, true);
            \cache::make('availability_grade', 'scores')->purge();
            $core = get_fast_modinfo($this->course, $this->student->id)->get_cm((int) $page->cmid)->available;

            $structure = course_structure::load((int) $this->course->id);
            $state = (new real_learner_context($structure, (int) $this->student->id))->get_state();
            $ours = (new condition_evaluator($structure->meta->gradeitemmap))->evaluate($json, $state)['status'];

            $this->assertSame($core ? 'pass' : 'fail', $ours, $label);
        }
    }

    /**
     * Hidden grades are not disclosed to the learner; a teacher who may see hidden grades sees them.
     */
    public function test_hidden_grade_is_redacted(): void {
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id, 'grade' => 100]);
        $item = $this->item('assign', (int) $assign->id);
        $item->update_final_grade($this->student->id, 70, 'test');
        $item->set_hidden(1);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $structure = course_structure::load((int) $this->course->id);

        $this->assertTrue((new real_learner_context($structure, (int) $this->student->id))
            ->is_grade_hidden((int) $assign->cmid));
        $this->assertFalse((new real_learner_context($structure, (int) $teacher->id))
            ->is_grade_hidden((int) $assign->cmid));
    }

    /**
     * Roles and context: the site administrator sees hidden grades; a teacher for whom the course
     * prohibits moodle/grade:viewhidden does not (#47 DoD2).
     */
    public function test_hidden_grade_by_role_and_context_override(): void {
        global $DB;
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id, 'grade' => 100]);
        $item = $this->item('assign', (int) $assign->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        // The context user's own hidden grade is what the redaction concerns, so both get one.
        foreach ([(int) get_admin()->id, (int) $teacher->id] as $userid) {
            $item->update_final_grade($userid, 70, 'test');
        }
        $item->set_hidden(1);
        $structure = course_structure::load((int) $this->course->id);

        $this->assertFalse((new real_learner_context($structure, (int) get_admin()->id))
            ->is_grade_hidden((int) $assign->cmid));
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/grade:viewhidden', CAP_PROHIBIT, $role, \context_course::instance($this->course->id));
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertTrue((new real_learner_context($structure, (int) $teacher->id))
            ->is_grade_hidden((int) $assign->cmid));
    }
}
