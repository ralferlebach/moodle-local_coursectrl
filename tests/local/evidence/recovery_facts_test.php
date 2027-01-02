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
 * Tests of the recovery facts of the module adapters against Moodle core.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\contract\recovery_facts;
use local_coursectrl\local\contract\recovery_provider;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\recovery::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\contract\recovery_facts::class)]
/**
 * What the providers report has to be what the module itself applies to the learner.
 *
 * @covers \local_coursectrl\local\evidence\recovery
 * @covers \local_coursectrl\local\contract\recovery_facts
 */
final class recovery_facts_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Learner. */
    private \stdClass $student;

    /** @var int Time base. */
    private int $now;

    /**
     * Course with one learner in two groups.
     *
     * @return int[] Group ids.
     */
    private function prepare(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->now = time();
        $this->course = $gen->create_course();
        $this->student = $gen->create_and_enrol($this->course, 'student');
        $groups = [];
        foreach (['A', 'B'] as $name) {
            $group = $gen->create_group(['courseid' => $this->course->id, 'name' => $name]);
            groups_add_member($group, $this->student);
            $groups[] = (int) $group->id;
        }
        return $groups;
    }

    /**
     * Facts of one activity for the learner.
     *
     * @param string $modname Module.
     * @param int $cmid Course module id.
     * @param bool $structural Without learner.
     * @return array
     */
    private function facts(string $modname, int $cmid, bool $structural = false): array {
        $class = "\\coursectrlmod_{$modname}\\adapter";
        return (new $class())->get_recovery_facts([$cmid], $structural ? null : (int) $this->student->id, $this->now)[$cmid];
    }

    /**
     * Quiz: attempts, opening and closing follow the overrides exactly as quiz applies them.
     */
    public function test_quiz_overrides_match_core(): void {
        global $DB;
        [$a, $b] = $this->prepare();
        $n = $this->now;
        $cases = [
            'no override' => [],
            'user' => [['userid' => $this->student->id, 'attempts' => 5, 'timeopen' => $n + 500, 'timeclose' => $n + 900]],
            'groups' => [['groupid' => $a, 'attempts' => 2, 'timeopen' => $n + 300, 'timeclose' => $n + 700],
                ['groupid' => $b, 'attempts' => 4, 'timeopen' => $n + 200, 'timeclose' => $n + 800]],
            'unlimited group' => [['groupid' => $a, 'attempts' => 0, 'timeclose' => 0], ['groupid' => $b, 'attempts' => 3]],
            'user before group' => [['groupid' => $a, 'attempts' => 9, 'timeclose' => $n + 9000],
                ['userid' => $this->student->id, 'attempts' => 1]],
        ];
        foreach ($cases as $name => $overrides) {
            $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id, 'attempts' => 1,
                'timeopen' => $n - 100, 'timeclose' => $n + 400]);
            foreach ($overrides as $override) {
                $DB->insert_record('quiz_overrides', (object) ($override + ['quiz' => $quiz->id]));
            }
            $core = \mod_quiz\quiz_settings::create((int) $quiz->id, (int) $this->student->id)->get_quiz();
            $facts = $this->facts('quiz', (int) $quiz->cmid);
            $this->assertSame((int) $core->attempts, $facts['attempts_allowed'], $name);
            $window = recovery_facts::window($core->timeopen, $core->timeclose, $n);
            $this->assertSame($window, ['window' => $facts['window'], 'opens' => $facts['opens']], $name);
            $this->assertSame(1, $this->facts('quiz', (int) $quiz->cmid, true)['attempts_allowed'], 'Policy without learner');
        }
    }

    /**
     * Quiz: previews do not count, a running attempt can be continued, the waiting time delays the next one.
     */
    public function test_quiz_attempts_and_delay(): void {
        global $DB;
        $this->prepare();
        $n = $this->now;
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id, 'attempts' => 3,
            'delay1' => 3600, 'timeclose' => $n + 7200]);
        $attempt = function (int $number, string $state, int $finish, int $preview = 0) use ($DB, $quiz): void {
            $DB->insert_record('quiz_attempts', (object) ['quiz' => $quiz->id, 'userid' => $this->student->id,
                'attempt' => $number, 'uniqueid' => 5000 + $number, 'layout' => '', 'currentpage' => 0, 'preview' => $preview,
                'state' => $state, 'timestart' => $finish - 10, 'timefinish' => $finish, 'timemodified' => $finish,
                'timemodifiedoffline' => 0, 'sumgrades' => 1]);
        };
        $attempt(9, 'finished', $n - 60, 1);
        $this->assertSame(0, $this->facts('quiz', (int) $quiz->cmid)['attempts_used'], 'A preview is no attempt');
        $attempt(1, 'finished', $n - 600);
        $facts = $this->facts('quiz', (int) $quiz->cmid);
        $this->assertSame(1, $facts['attempts_used']);
        $this->assertSame([recovery_facts::WINDOW_LATER, $n + 3000], [$facts['window'], $facts['opens']]);
        // The waiting time ends after the quiz closes.
        $DB->set_field('quiz', 'timeclose', $n + 1000, ['id' => $quiz->id]);
        $this->assertSame(recovery_facts::WINDOW_CLOSED, $this->facts('quiz', (int) $quiz->cmid)['window']);
        $attempt(2, 'inprogress', 0);
        $this->assertTrue($this->facts('quiz', (int) $quiz->cmid)['can_continue']);
    }

    /**
     * Assignment: overrides as in assign, extension, lock, reopening and offline assignments.
     */
    public function test_assign_matches_core(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');
        [$a, $b] = $this->prepare();
        $n = $this->now;
        $cases = [
            'no override' => [],
            'two groups' => [['groupid' => $a, 'sortorder' => 2, 'cutoffdate' => $n + 100],
                ['groupid' => $b, 'sortorder' => 1, 'cutoffdate' => $n - 100, 'allowsubmissionsfromdate' => $n - 900]],
            'group and user' => [['groupid' => $a, 'sortorder' => 1, 'cutoffdate' => $n - 100],
                ['userid' => $this->student->id, 'allowsubmissionsfromdate' => $n + 50, 'cutoffdate' => $n + 900]],
        ];
        $cases = ['user override without cut-off' => [['groupid' => $a, 'sortorder' => 1, 'cutoffdate' => $n - 100],
            ['userid' => $this->student->id, 'allowsubmissionsfromdate' => $n - 50]]] + $cases;
        foreach ($cases as $name => $overrides) {
            $module = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
                'assignsubmission_onlinetext_enabled' => 1, 'attemptreopenmethod' => 'manual', 'maxattempts' => 2,
                'allowsubmissionsfromdate' => $n - 500, 'cutoffdate' => $n + 500]);
            foreach ($overrides as $override) {
                $DB->insert_record('assign_overrides', (object) ($override + ['assignid' => $module->id]));
            }
            [$course, $cm] = get_course_and_cm_from_instance($module->id, 'assign');
            $assign = new \assign(\context_module::instance($cm->id), $cm, $course);
            $assign->update_effective_access((int) $this->student->id);
            $core = $assign->get_instance((int) $this->student->id);
            $facts = $this->facts('assign', (int) $cm->id);
            $window = recovery_facts::window($core->allowsubmissionsfromdate, $core->cutoffdate, $n);
            $this->assertSame($window, ['window' => $facts['window'], 'opens' => $facts['opens']], $name);
            $this->assertSame(
                [2, recovery_provider::REOPEN_MANUAL, 0, true],
                [$facts['attempts_allowed'], $facts['reopen'], $facts['attempts_used'], $facts['can_continue']],
                $name
            );
            // Core answers this question with the dates of the current user.
            $this->setUser($this->student);
            $assign = new \assign(\context_module::instance($cm->id), $cm, $course);
            $assign->update_effective_access((int) $this->student->id);
            $open = $assign->submissions_open((int) $this->student->id);
            $this->setAdminUser();
            $this->assertSame($facts['window'] === recovery_facts::WINDOW_OPEN, $open, $name);
        }
        // Last case: an extension reopens a closed assignment, a lock closes it.
        $DB->set_field('assign_overrides', 'cutoffdate', $n - 10, ['assignid' => $module->id, 'userid' => $this->student->id]);
        $DB->set_field('assign_overrides', 'allowsubmissionsfromdate', $n - 50, ['assignid' => $module->id,
            'userid' => $this->student->id]);
        $this->assertSame(recovery_facts::WINDOW_CLOSED, $this->facts('assign', (int) $module->cmid)['window']);
        $flag = $DB->insert_record('assign_user_flags', (object) ['assignment' => $module->id,
            'userid' => $this->student->id, 'extensionduedate' => $n + 1000, 'locked' => 0]);
        $this->assertSame(recovery_facts::WINDOW_OPEN, $this->facts('assign', (int) $module->cmid)['window']);
        $DB->set_field('assign_user_flags', 'locked', 1, ['id' => $flag]);
        $this->assertSame(recovery_facts::WINDOW_CLOSED, $this->facts('assign', (int) $module->cmid)['window']);

        // A submitted first attempt is used; a reopened second one can be worked on.
        $open = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
            'assignsubmission_onlinetext_enabled' => 1, 'attemptreopenmethod' => 'manual', 'maxattempts' => -1]);
        $row = ['assignment' => $open->id, 'userid' => $this->student->id, 'timecreated' => $n, 'timemodified' => $n,
            'groupid' => 0];
        $first = $DB->insert_record('assign_submission', (object) ($row + ['attemptnumber' => 0, 'latest' => 1,
            'status' => 'submitted']));
        $facts = $this->facts('assign', (int) $open->cmid);
        $this->assertSame([0, 1, false], [$facts['attempts_allowed'], $facts['attempts_used'], $facts['can_continue']]);
        $DB->set_field('assign_submission', 'latest', 0, ['id' => $first]);
        $DB->insert_record('assign_submission', (object) ($row + ['attemptnumber' => 1, 'latest' => 1, 'status' => 'reopened']));
        $facts = $this->facts('assign', (int) $open->cmid);
        $this->assertSame([1, true], [$facts['attempts_used'], $facts['can_continue']]);

        // Without an online submission nobody can tell how often the learner may try.
        $offline = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
            'assignsubmission_onlinetext_enabled' => 0, 'assignsubmission_file_enabled' => 0]);
        $this->assertNull($this->facts('assign', (int) $offline->cmid)['attempts_allowed']);
    }

    /**
     * Assignment for teams: the team's submission is the learner's submission.
     */
    public function test_assign_team_submission(): void {
        global $DB;
        [$a] = $this->prepare();
        $DB->delete_records_select('groups_members', 'groupid <> ? AND userid = ?', [$a, $this->student->id]);
        \cache_helper::purge_by_definition('core', 'user_group_groupings');
        $n = $this->now;
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
            'assignsubmission_onlinetext_enabled' => 1, 'attemptreopenmethod' => 'manual', 'teamsubmission' => 1]);
        $DB->insert_record('assign_submission', (object) ['assignment' => $assign->id, 'userid' => 0, 'groupid' => $a,
            'attemptnumber' => 0, 'latest' => 1, 'status' => 'submitted', 'timecreated' => $n, 'timemodified' => $n]);
        $facts = $this->facts('assign', (int) $assign->cmid);
        $this->assertSame([1, false], [$facts['attempts_used'], $facts['can_continue']]);
    }

    /**
     * Lesson: retake, start and deadline as in lesson::update_effective_access().
     */
    public function test_lesson_matches_core(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/lesson/locallib.php');
        [$a, $b] = $this->prepare();
        $n = $this->now;
        $cases = [
            'no override' => [],
            'user allows retake' => [['userid' => $this->student->id, 'retake' => 1, 'deadline' => $n + 5000]],
            'one group allows retake' => [['groupid' => $a, 'retake' => 0, 'available' => $n + 20],
                ['groupid' => $b, 'retake' => 1, 'available' => $n + 10]],
        ];
        foreach ($cases as $name => $overrides) {
            $module = $this->getDataGenerator()->create_module('lesson', ['course' => $this->course->id, 'retake' => 0,
                'deadline' => $n + 100]);
            foreach ($overrides as $override) {
                $DB->insert_record('lesson_overrides', (object) ($override + ['lessonid' => $module->id]));
            }
            $core = new \lesson($DB->get_record('lesson', ['id' => $module->id]));
            $core->update_effective_access((int) $this->student->id);
            $facts = $this->facts('lesson', (int) $module->cmid);
            $this->assertSame($core->retake ? 0 : 1, $facts['attempts_allowed'], $name);
            $window = recovery_facts::window($core->available, $core->deadline, $n);
            $this->assertSame($window, ['window' => $facts['window'], 'opens' => $facts['opens']], $name);
        }
        $DB->insert_record('lesson_grades', (object) ['lessonid' => $module->id, 'userid' => $this->student->id, 'grade' => 5,
            'late' => 0, 'completed' => $n]);
        $this->assertSame(1, $this->facts('lesson', (int) $module->cmid)['attempts_used']);
    }

    /**
     * SCORM, H5P and workshop: limits, grading and what the module leaves open.
     */
    public function test_scorm_h5p_and_workshop(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/scorm/locallib.php');
        $this->prepare();
        $n = $this->now;
        $gen = $this->getDataGenerator();
        $scorm = $gen->create_module('scorm', ['course' => $this->course->id, 'maxattempt' => 2, 'whatgrade' => 2,
            'lastattemptlock' => 0, 'timeclose' => $n + 100]);
        foreach ([1, 2] as $number) {
            $DB->insert_record('scorm_attempt', (object) ['scormid' => $scorm->id, 'userid' => $this->student->id,
                'attempt' => $number]);
        }
        $facts = $this->facts('scorm', (int) $scorm->cmid);
        $record = $DB->get_record('scorm', ['id' => $scorm->id]);
        $this->assertSame((int) scorm_get_attempt_count($this->student->id, $record), $facts['attempts_used']);
        $this->assertSame([2, 'first', false], [$facts['attempts_allowed'], $facts['grade_method'], $facts['final_when_used']]);

        $h5p = $gen->create_module('h5pactivity', ['course' => $this->course->id]);
        foreach ([1 => 1, 2 => 0] as $number => $completed) {
            $DB->insert_record('h5pactivity_attempts', (object) ['h5pactivityid' => $h5p->id, 'userid' => $this->student->id,
                'timecreated' => $n, 'timemodified' => $n, 'attempt' => $number, 'rawscore' => 1, 'maxscore' => 2,
                'scaled' => 0.5, 'completion' => $completed]);
        }
        $facts = $this->facts('h5pactivity', (int) $h5p->cmid);
        $manager = \mod_h5pactivity\local\manager::create_from_instance($DB->get_record('h5pactivity', ['id' => $h5p->id]));
        $this->assertSame($manager->count_attempts((int) $this->student->id), $facts['attempts_used']);
        $this->assertSame(1, $facts['attempts_used'], 'An attempt that was not finished is not used');
        $this->assertSame([0, 'highest'], [$facts['attempts_allowed'], $facts['grade_method']]);
        $DB->set_field('h5pactivity', 'enabletracking', 0, ['id' => $h5p->id]);
        $this->assertNull($this->facts('h5pactivity', (int) $h5p->cmid)['attempts_allowed'], 'Without tracking nothing is known');

        $workshop = $gen->create_module('workshop', ['course' => $this->course->id, 'submissionend' => $n - 10]);
        $this->assertNull($this->facts('workshop', (int) $workshop->cmid)['attempts_allowed'], 'Setup phase');
        $DB->set_field('workshop', 'phase', 20, ['id' => $workshop->id]);
        $facts = $this->facts('workshop', (int) $workshop->cmid);
        $this->assertSame([0, recovery_facts::WINDOW_CLOSED], [$facts['attempts_allowed'], $facts['window']]);
        // Assessment phase: an assessment that is still to be written is a task of this learner.
        $DB->set_field('workshop', 'phase', 30, ['id' => $workshop->id]);
        $this->assertFalse($this->facts('workshop', (int) $workshop->cmid)['open_task']);
        $author = $gen->create_and_enrol($this->course, 'student');
        $submission = $DB->insert_record('workshop_submissions', (object) ['workshopid' => $workshop->id, 'example' => 0,
            'authorid' => $author->id, 'timecreated' => $n, 'timemodified' => $n, 'title' => 'S']);
        $DB->insert_record('workshop_assessments', (object) ['submissionid' => $submission,
            'reviewerid' => $this->student->id, 'weight' => 1, 'timecreated' => 0, 'timemodified' => 0]);
        $this->assertTrue($this->facts('workshop', (int) $workshop->cmid)['open_task']);
    }

    /**
     * Truth table of the assessment.
     *
     * @dataProvider assessments
     * @param array $input Situation: meta, state, grade, hidden, passed, facts.
     * @param string $status Expected status.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('assessments')]
    public function test_assessment(array $input, string $status): void {
        $input += ['state' => 3, 'grade' => 20.0, 'hidden' => false, 'passed' => false, 'graded' => true, 'facts' => []];
        $facts = $input['facts'] === null ? null : recovery_facts::make($input['facts'] + ['attempts_allowed' => 0,
            'attempts_used' => 1]);
        $result = recovery::assess(
            ['grade_enabled' => $input['graded'], 'has_pass_grade' => $input['graded'], 'requires_pass' => false],
            $input['state'],
            $input['grade'],
            $input['hidden'],
            $input['passed'],
            $facts,
            'provider'
        );
        $this->assertSame($status, $result['status']);
        if ($input['hidden']) {
            $this->assertNull($result['attempts_used'], 'Attempts of a hidden result stay hidden');
        }
        $this->assertSame($status === recovery::POSSIBLE_LATER ? 77 : null, $result['opens']);
    }

    /**
     * Situations: a learner who failed with 20 %, one attempt used, unless stated otherwise.
     *
     * @return array
     */
    public static function assessments(): array {
        $later = ['window' => recovery_facts::WINDOW_LATER, 'opens' => 77];
        $closed = ['window' => recovery_facts::WINDOW_CLOSED];
        $manual = ['reopen' => recovery_provider::REOPEN_MANUAL];
        $fresh = ['state' => 0, 'grade' => null, 'passed' => null];
        return [
            'not graded' => [['graded' => false, 'state' => 0], recovery::NOT_APPLICABLE],
            'not graded, completed' => [['graded' => false, 'state' => 1], recovery::NOT_NEEDED],
            'passed' => [['state' => 2, 'passed' => true], recovery::NOT_NEEDED],
            'hidden result' => [['hidden' => true], recovery::UNKNOWN],
            'unlimited attempts' => [[], recovery::POSSIBLE],
            'attempts left' => [['facts' => ['attempts_allowed' => 2]], recovery::POSSIBLE],
            'attempts used up' => [['facts' => ['attempts_allowed' => 1]], recovery::EXHAUSTED],
            'used up, module does not enforce it' => [['facts' => ['attempts_allowed' => 1, 'final_when_used' => false]],
                recovery::UNKNOWN],
            'used up, teacher can reopen' => [['facts' => ['attempts_allowed' => 1] + $manual], recovery::TEACHER_DEPENDENT],
            'failed, teacher has to reopen' => [['facts' => $manual], recovery::TEACHER_DEPENDENT],
            'reopened by the teacher' => [['facts' => ['can_continue' => true] + $manual], recovery::POSSIBLE],
            'running last attempt' => [['facts' => ['attempts_allowed' => 1, 'can_continue' => true]], recovery::POSSIBLE],
            'only the first attempt counts' => [['facts' => ['grade_method' => 'first']], recovery::EXHAUSTED],
            'first counts, not tried yet' => [$fresh + ['facts' => ['grade_method' => 'first', 'attempts_used' => 0]],
                recovery::POSSIBLE],
            'average counts' => [['facts' => ['grade_method' => 'average', 'attempts_allowed' => 2]], recovery::POSSIBLE],
            'closed' => [['facts' => $closed], recovery::TEACHER_DEPENDENT],
            'closed, not tried yet' => [$fresh + ['facts' => ['attempts_used' => 0] + $closed], recovery::TEACHER_DEPENDENT],
            'waiting time' => [['facts' => $later], recovery::POSSIBLE_LATER],
            'waiting time without attempts left' => [['facts' => ['attempts_allowed' => 1] + $later], recovery::EXHAUSTED],
            'limit known, use unknown' => [['facts' => ['attempts_allowed' => 2, 'attempts_used' => null]], recovery::UNKNOWN],
            'rules unknown, but a draft is open' => [['facts' => ['attempts_allowed' => null, 'can_continue' => true]],
                recovery::POSSIBLE],
            'rules unknown and closed' => [['facts' => ['attempts_allowed' => null] + $closed], recovery::TEACHER_DEPENDENT],
            'rules unknown' => [['facts' => ['attempts_allowed' => null]], recovery::UNKNOWN],
            'no provider, failed' => [['facts' => null], recovery::UNKNOWN],
            'no provider, not tried yet' => [$fresh + ['facts' => null], recovery::POSSIBLE],
        ];
    }
}
