<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace local_coursectrl\local\provider;

use local_coursectrl\local\evidence\activity_evidence_graph_service;
use local_coursectrl\local\evidence\completion_model;
use local_coursectrl\local\evidence\course_structure;
use local_coursectrl\local\evidence\real_learner_context;
use local_coursectrl\local\learner\learner_service;

#[\PHPUnit\Framework\Attributes\CoversClass(core_grade_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(core_completion_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(core_availability_provider::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(real_learner_context::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(learner_service::class)]
/**
 * Read-only learner providers: hidden results, gradebook parity, no writes (#46, #47, #51).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\provider\core_grade_provider
 * @covers     \local_coursectrl\local\provider\core_completion_provider
 * @covers     \local_coursectrl\local\provider\core_availability_provider
 * @covers     \local_coursectrl\local\evidence\real_learner_context
 * @covers     \local_coursectrl\local\learner\learner_service
 */
final class provider_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /**
     * Course with completion.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/gradelib.php');
        require_once($CFG->libdir . '/completionlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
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
     * Everything a learner can receive: the learner API and the whole evidence graph.
     *
     * @param int $userid Learner.
     * @param int $now Time base.
     * @return array
     */
    private function answer(int $userid, int $now): array {
        rebuild_course_cache((int) $this->course->id, true);
        \cache::make('availability_grade', 'scores')->purge();
        $structure = course_structure::load((int) $this->course->id);
        $graph = (new activity_evidence_graph_service($structure))->build(new real_learner_context($structure, $userid, $now));
        return [(new learner_service())->get_overview((int) $this->course->id, $userid, $now),
            ['activities' => $graph->to_array()['activities']]];
    }

    /**
     * Ways to hide a grade, with the completion settings that depend on it.
     *
     * @return array
     */
    public static function hidden_provider(): array {
        return [
            'item hidden, pass required' => ['item', 1, 1],
            'single grades hidden, pass required' => ['grade', 1, 1],
            'item hidden until later, pass required' => ['until', 1, 1],
            'item hidden, any grade completes' => ['item', 1, 0],
            'item hidden, no completion rule' => ['item', 0, 0],
            'item hidden and locked, pass required' => ['item', 1, 1, 'item'],
            'single grades hidden and locked, pass required' => ['grade', 1, 1, 'grade'],
            'item hidden, single grades locked' => ['item', 1, 0, 'grade'],
        ];
    }

    /**
     * A learner with a hidden pass and one with a hidden fail receive the same answer.
     *
     * The gated activities also wait for a date, so core locks them for both.
     *
     * @dataProvider hidden_provider
     * @param string $how Kind of hiding.
     * @param int $usegrade Completion by grade.
     * @param int $passgrade Completion by pass grade.
     * @param string $lock What is locked: '', 'item' or 'grade'.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hidden_provider')]
    public function test_hidden_result_is_not_inferable(string $how, int $usegrade, int $passgrade, string $lock = ''): void {
        $now = time();
        $gen = $this->getDataGenerator();
        $assign = $gen->create_module('assign', ['course' => $this->course->id, 'name' => 'Exam', 'grade' => 100,
            'gradepass' => 50, 'completion' => $usegrade ? COMPLETION_TRACKING_AUTOMATIC : COMPLETION_TRACKING_NONE,
            'completionusegrade' => $usegrade, 'completionpassgrade' => $passgrade]);
        $item = $this->item('assign', (int) $assign->id);
        $total = \grade_item::fetch_course_item($this->course->id);
        $gates = [['type' => 'grade', 'id' => (int) $item->id, 'min' => 50],
            ['type' => 'grade', 'id' => (int) $item->id, 'max' => 50], ['type' => 'grade', 'id' => (int) $total->id, 'min' => 50]];
        if ($usegrade) {
            $gates[] = ['type' => 'completion', 'cm' => (int) $assign->cmid, 'e' => COMPLETION_COMPLETE_PASS];
            $gates[] = ['type' => 'completion', 'cm' => (int) $assign->cmid, 'e' => COMPLETION_COMPLETE_FAIL];
            $gates[] = ['type' => 'completion', 'cm' => (int) $assign->cmid, 'e' => COMPLETION_INCOMPLETE];
        }
        foreach ($gates as $gate) {
            $gen->create_module('page', ['course' => $this->course->id, 'completion' => COMPLETION_TRACKING_MANUAL,
                'availability' => json_encode(['op' => '&', 'showc' => [true, true], 'c' => [$gate,
                    ['type' => 'date', 'd' => '>=', 't' => $now + DAYSECS]]])]);
        }
        if ($how !== 'grade') {
            $item->set_hidden($how === 'until' ? $now + WEEKSECS : 1);
        }
        $users = [];
        foreach (['pass' => 90, 'fail' => 10] as $label => $value) {
            $users[$label] = (int) $gen->create_and_enrol($this->course, 'student')->id;
            if ($how === 'grade') {
                $grade = new \grade_grade(['itemid' => $item->id, 'userid' => $users[$label]]);
                $grade->insert('test');
                $grade->set_hidden(1);
            }
            grade_update(
                'mod/assign',
                $this->course->id,
                'mod',
                'assign',
                $assign->id,
                0,
                ['userid' => $users[$label], 'rawgrade' => $value]
            );
        }
        grade_regrade_final_grades($this->course->id);
        if ($lock === 'item') {
            // Core locks an item only without pending regrading, so after the grades are in.
            $this->assertTrue($this->item('assign', (int) $assign->id)->set_locked(1));
        } else if ($lock === 'grade') {
            foreach ($users as $userid) {
                $this->assertTrue(\grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid])->set_locked(1));
            }
        }

        $pass = $this->answer($users['pass'], $now);
        $this->assertEquals($pass, $this->answer($users['fail'], $now));
        $activity = array_column($pass[0]['activities'], null, 'cmid')[(int) $assign->cmid];
        $this->assertSame('hidden', $activity['grade']);
        $this->assertSame('pass_unknown', $activity['outcome']);
        $this->assertStringNotContainsString('90', json_encode(array_column($pass[1]['activities'], 'grade')));

        // The fixture can tell the two apart: once published, the answers differ.
        $this->item('assign', (int) $assign->id)->set_hidden(0, true);
        foreach ($users as $userid) {
            (new \completion_info($this->course))->update_state(
                get_fast_modinfo($this->course)->get_cm($assign->cmid),
                COMPLETION_UNKNOWN,
                $userid
            );
        }
        $outcomes = [];
        foreach ($users as $label => $userid) {
            $overview = $this->answer($userid, $now)[0];
            $outcomes[$label] = array_column($overview['activities'], 'outcome', 'cmid')[(int) $assign->cmid];
        }
        $this->assertSame('succeeded', $outcomes['pass']);
        $this->assertStringStartsWith('failed', $outcomes['fail']);
    }

    /**
     * A locked grade is not a hidden one: the learner sees its value as in Moodle's own report. Only the
     * advice changes, because no new attempt can change the grade; the lock itself is not reported.
     *
     * @dataProvider lock_provider
     * @param string $lock What is locked.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('lock_provider')]
    public function test_locked_grade_stays_visible_and_ends_retries(string $lock): void {
        $now = time();
        $gen = $this->getDataGenerator();
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Test', 'grade' => 10, 'gradepass' => 5,
            'attempts' => 0, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1, 'completionpassgrade' => 1]);
        $item = $this->item('quiz', (int) $quiz->id);
        $item->gradepass = 5;
        $item->update();
        $users = [];
        foreach (['pass' => 9, 'fail' => 2] as $label => $value) {
            $users[$label] = (int) $gen->create_and_enrol($this->course, 'student')->id;
            $grades = ['userid' => $users[$label], 'rawgrade' => $value];
            grade_update('mod/quiz', $this->course->id, 'mod', 'quiz', $quiz->id, 0, $grades);
        }
        grade_regrade_final_grades($this->course->id);
        $before = [];
        foreach ($users as $label => $userid) {
            $before[$label] = $this->locked_answer($userid, $now);
        }
        $this->assertSame('possible', $before['fail'][1][(int) $quiz->cmid]['recovery']['status']);

        if ($lock === 'item') {
            $this->assertTrue($this->item('quiz', (int) $quiz->id)->set_locked(1));
        } else {
            foreach ($users as $userid) {
                $this->assertTrue(\grade_grade::fetch(['itemid' => $item->id, 'userid' => $userid])->set_locked(1));
            }
        }
        // The gradebook refuses a better result now; that is why "try again" would be wrong advice.
        $grades = ['userid' => $users['fail'], 'rawgrade' => 10];
        grade_update('mod/quiz', $this->course->id, 'mod', 'quiz', $quiz->id, 0, $grades);
        $api = grade_get_grades($this->course->id, 'mod', 'quiz', $quiz->id, array_values($users))->items[0];

        foreach ($users as $label => $userid) {
            $graph = $this->locked_answer($userid, $now)[1];
            $this->assertEquals($label === 'pass' ? 9 : 2, (float) $api->grades[$userid]->grade);
            $activity = $graph[(int) $quiz->cmid];
            $old = $before[$label][1][(int) $quiz->cmid];
            $this->assertEquals($old['grade'], $activity['grade'], $label);
            $this->assertSame($label === 'pass' ? 'not_needed' : 'teacher_dependent', $activity['recovery']['status']);
            $this->assertStringNotContainsStringIgnoringCase('locked', json_encode($activity));
        }
        $this->assertEquals($before['pass'][1], $this->locked_answer($users['pass'], $now)[1]);

        // Nobody else learns of the grade, and a teacher who unlocks it opens the way again.
        $other = (int) $gen->create_and_enrol($this->course, 'student')->id;
        $this->assertNull($this->locked_answer($other, $now)[1][(int) $quiz->cmid]['grade']['grade_pct'] ?? null);
        if ($lock === 'item') {
            $this->item('quiz', (int) $quiz->id)->set_locked(0);
        } else {
            \grade_grade::fetch(['itemid' => $item->id, 'userid' => $users['fail']])->set_locked(0);
        }
        $this->assertSame(
            'possible',
            $this->locked_answer($users['fail'], $now)[1][(int) $quiz->cmid]['recovery']['status']
        );
    }

    /**
     * The learner API and the graph by course module.
     *
     * @param int $userid Learner.
     * @param int $now Time base.
     * @return array
     */
    private function locked_answer(int $userid, int $now): array {
        [$overview, $graph] = $this->answer($userid, $now);
        return [$overview, array_column($graph['activities'], null, 'cmid')];
    }

    /**
     * What can be locked.
     *
     * @return array
     */
    public static function lock_provider(): array {
        return ['grade item' => ['item'], 'single grades' => ['grade']];
    }

    /**
     * Final grade, percentage and pass result equal the gradebook API for value, scale,
     * override, several items, whole-forum grading and "not graded".
     */
    public function test_facts_match_gradebook_api(): void {
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $courseid = (int) $this->course->id;
        $scale = $gen->create_scale(['scale' => 'Bad,Fair,Good']);
        $quiz = $gen->create_module('quiz', ['course' => $courseid, 'grade' => 30]);
        $scaled = $gen->create_module('assign', ['course' => $courseid, 'grade' => -$scale->id]);
        $override = $gen->create_module('assign', ['course' => $courseid, 'grade' => 100]);
        $workshop = $gen->create_module('workshop', ['course' => $courseid]);
        $forum = $gen->create_module('forum', ['course' => $courseid, 'grade_forum' => 10]);
        $empty = $gen->create_module('assign', ['course' => $courseid, 'grade' => 100]);
        // A third is where a rounded percentage would decide differently from core.
        $grades = [
            ['quiz', $quiz, 0, 10.0, 10.0],
            ['assign', $scaled, 0, 2.0, 3.0],
            ['assign', $override, 0, 80.0, 50.0],
            ['workshop', $workshop, 1, 15.0, 0.0],
            ['forum', $forum, 1, 7.0, 7.0],
            ['assign', $empty, 0, null, 50.0],
        ];
        foreach ($grades as [$mod, $instance, $number, $final, $gradepass]) {
            $item = $this->item($mod, (int) $instance->id, $number);
            $item->gradepass = $gradepass;
            $item->update();
            if ($final !== null) {
                $item->update_final_grade($student->id, $instance === $override ? 20 : $final, 'test');
            }
            if ($instance === $override) {
                $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $student->id]);
                $grade->set_overridden(true);
                $grade->finalgrade = $final;
                $grade->update();
            }
        }
        $structure = course_structure::load($courseid);
        $facts = (new core_grade_provider())->get_facts($structure->meta, (int) $student->id, time());
        foreach ($grades as [$mod, $instance, $number, $final, $gradepass]) {
            $item = $this->item($mod, (int) $instance->id, $number);
            $api = grade_get_grades($courseid, 'mod', $mod, $instance->id, $student->id)->items[$number];
            $value = $api->grades[$student->id]->grade;
            $fact = $facts[(int) $item->id];
            $label = $mod . ' ' . $number;
            if ($final === null) {
                $this->assertNull($value, $label);
                $this->assertSame(['status' => 'none', 'pct' => null, 'passed' => null, 'locked' => false], $fact, $label);
                continue;
            }
            $this->assertEqualsWithDelta($final, (float) $value, 0.00001, $label);
            $pct = ((float) $value - $api->grademin) * 100 / ($api->grademax - $api->grademin);
            $this->assertEqualsWithDelta($pct, $fact['pct'], 0.0001, $label);
            $passed = $gradepass > 0 ? (float) $value >= (float) $api->gradepass : null;
            $this->assertSame($passed, $fact['passed'], $label);
        }
        // The forum is judged by its only item, number 1.
        $main = $structure->meta->gradeinfobycmid[(int) $forum->cmid]['gradeitemid'];
        $this->assertSame(1, $structure->meta->gradeitems[$main]['itemnumber']);
        // Not graded and feedback only: no grade of the activity.
        $item = $this->item('assign', (int) $empty->id);
        $item->gradetype = GRADE_TYPE_TEXT;
        $item->update();
        $this->assertArrayNotHasKey((int) $empty->cmid, course_structure::load($courseid)->meta->gradeinfobycmid);
    }

    /**
     * Only grades of this course and this learner; a teacher sees hidden ones.
     */
    public function test_scope_of_user_course_and_role(): void {
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $other = $gen->create_and_enrol($this->course, 'student');
        $assign = $gen->create_module('assign', ['course' => $this->course->id, 'grade' => 100]);
        $item = $this->item('assign', (int) $assign->id);
        $item->update_final_grade($other->id, 70, 'test');
        $foreigncourse = $gen->create_course();
        $gen->enrol_user($student->id, $foreigncourse->id, 'student');
        $foreign = $gen->create_module('assign', ['course' => $foreigncourse->id, 'grade' => 100]);
        $foreignitem = \grade_item::fetch(['courseid' => $foreigncourse->id, 'itemmodule' => 'assign',
            'iteminstance' => $foreign->id]);
        $foreignitem->update_final_grade($student->id, 60, 'test');
        $meta = course_structure::load((int) $this->course->id)->meta;
        $provider = new core_grade_provider();
        $facts = $provider->get_facts($meta, (int) $student->id, time());
        $this->assertArrayNotHasKey((int) $foreignitem->id, $facts);
        $this->assertSame('none', $facts[(int) $item->id]['status']);

        $teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $item->update_final_grade($teacher->id, 40, 'test');
        $item->set_hidden(1);
        $meta = course_structure::load((int) $this->course->id)->meta;
        $this->assertSame('graded', $provider->get_facts($meta, (int) $teacher->id, time())[(int) $item->id]['status']);
        $this->assertSame('undisclosed', $provider->get_facts($meta, (int) $student->id, time())[(int) $item->id]['status']);
    }

    /**
     * Reading writes nothing: no course grade item, grade, completion record or stored cache appears.
     */
    public function test_reading_does_not_write(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $DB->delete_records('grade_items', ['courseid' => $this->course->id]);
        $DB->delete_records('grade_categories', ['courseid' => $this->course->id]);
        $writes = $DB->perf_get_writes();
        $model = completion_model::load((int) $this->course->id);
        $structure = course_structure::load((int) $this->course->id);
        $context = new real_learner_context($structure, (int) $student->id);
        (new activity_evidence_graph_service($structure))->build($context);
        (new core_completion_provider())->get_course_state((int) $this->course->id, (int) $student->id);
        $this->assertSame($writes, $DB->perf_get_writes());
        $this->assertNull($model->coursegrade);
        $this->assertFalse($DB->record_exists('grade_items', ['courseid' => $this->course->id]));
    }

    /**
     * The course is complete only when core says so, whatever the activities look like.
     */
    public function test_course_completion_comes_from_core(): void {
        global $CFG;
        require_once($CFG->dirroot . '/completion/criteria/completion_criteria_activity.php');
        require_once($CFG->dirroot . '/completion/criteria/completion_criteria_self.php');
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $state = fn () => (new learner_service())->get_overview((int) $this->course->id, (int) $student->id)['coursecompletion'];
        $this->assertSame('untracked', $state());
        $data = (object) ['id' => $this->course->id, 'criteria_activity' => [$page->cmid => 1], 'criteria_self' => 1];
        (new \completion_criteria_activity())->update_config($data);
        (new \completion_criteria_self())->update_config($data);
        $this->assertSame('incomplete', $state());
        // Every activity is done, but core has not recorded the course completion.
        $info = new \completion_info($this->course);
        $info->update_state(get_fast_modinfo($this->course)->get_cm($page->cmid), COMPLETION_COMPLETE, $student->id);
        $this->assertSame('incomplete', $state());
        (new \completion_completion(['course' => $this->course->id, 'userid' => $student->id]))->mark_complete();
        $this->assertSame('complete', $state());
    }

    /**
     * After backup and restore the model describes the copy: its own items and settings, no grades.
     */
    public function test_restored_course_has_its_own_model(): void {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $assign = $gen->create_module('assign', ['course' => $this->course->id, 'grade' => 100, 'gradepass' => 50,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1, 'completionpassgrade' => 1]);
        $item = $this->item('assign', (int) $assign->id);
        $item->update_final_grade($student->id, 80, 'test');
        $item->set_hidden(1);

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(false);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $file->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            make_backup_temp_directory($backupid)
        );
        $copy = $gen->create_course(['enablecompletion' => 1]);
        $gen->enrol_user($student->id, $copy->id, 'student');
        $rc = new \restore_controller(
            $backupid,
            $copy->id,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_EXISTING_ADDING
        );
        $rc->execute_precheck();
        $rc->execute_plan();
        $rc->destroy();

        $original = course_structure::load((int) $this->course->id)->meta;
        $restored = course_structure::load((int) $copy->id)->meta;
        $this->assertSame([], array_intersect_key($original->gradeitems, $restored->gradeitems));
        $settings = fn (array $info) => array_diff_key($info, ['gradeitemid' => 0, 'cmid' => 0]);
        $this->assertSame(
            array_map($settings, array_values($original->gradeinfobycmid)),
            array_map($settings, array_values($restored->gradeinfobycmid))
        );
        foreach ((new core_grade_provider())->get_facts($restored, (int) $student->id, time()) as $fact) {
            $this->assertNull($fact['pct']);
            $this->assertNotSame('graded', $fact['status']);
        }
    }
}
