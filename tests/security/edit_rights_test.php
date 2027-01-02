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

namespace local_coursectrl\security;

use local_coursectrl\local\access\edit_rights;
use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\preview_manager;
use local_coursectrl\manager\rollback_manager;
use local_coursectrl\manager\textreview_manager;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\access\edit_rights::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\rollback_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\textreview_manager::class)]
/**
 * What Moodle does not let a teacher edit stays unchanged in every writing path.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_coursectrl\local\access\edit_rights
 * @covers \local_coursectrl\manager\batch_manager
 * @covers \local_coursectrl\manager\rollback_manager
 * @covers \local_coursectrl\manager\textreview_manager
 */
final class edit_rights_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;
    /** @var \stdClass Teacher with all default permissions. */
    private \stdClass $teacher;
    /** @var \stdClass Assignment Moodle will not let the teacher edit. */
    private \stdClass $denied;
    /** @var \stdClass Assignment the teacher may edit. */
    private \stdClass $open;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['summary' => 'From 15.03.2027', 'summaryformat' => FORMAT_HTML]);
        $this->teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $assign = ['course' => $this->course->id, 'duedate' => strtotime('2027-03-20 12:00 UTC'), 'visible' => 0,
            'intro' => 'Hand in by 20.03.2027', 'introformat' => FORMAT_HTML];
        $this->denied = $generator->create_module('assign', $assign + ['name' => 'Denied']);
        $this->open = $generator->create_module('assign', $assign + ['name' => 'Open']);
        $this->setUser($this->teacher);
    }

    /**
     * Forbid something in the context of the first assignment.
     *
     * @param string $how frozen, or the capability that is prohibited there.
     */
    private function forbid(string $how): void {
        global $DB;
        $context = \context_module::instance($this->denied->cmid);
        if ($how === 'frozen') {
            set_config('contextlocking', 1);
            $context->set_locked(true);
        } else {
            $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
            assign_capability($how, CAP_PROHIBIT, $role, $context->id, true);
        }
    }

    /**
     * Current value of an assignment.
     *
     * @param \stdClass $assign Assignment.
     * @param string $field Field.
     * @return string
     */
    private function value(\stdClass $assign, string $field): string {
        global $DB;
        return (string) $DB->get_field('assign', $field, ['id' => $assign->id], MUST_EXIST);
    }

    /**
     * Numbers of everything a change records.
     *
     * @return int[]
     */
    private function records(): array {
        global $DB;
        return array_map(
            fn ($table) => $DB->count_records('local_coursectrl_' . $table),
            ['batch', 'batch_item', 'snapshot']
        );
    }

    /**
     * Ways in which Moodle forbids to edit an activity.
     *
     * @return array[]
     */
    public static function forbidden_provider(): array {
        return ['frozen activity' => ['frozen'], 'missing permission' => [edit_rights::SETTINGS]];
    }

    /**
     * A shift leaves the activity out, names it, and still shifts the others; the preview says the same.
     *
     * @dataProvider forbidden_provider
     * @param string $how See forbid().
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('forbidden_provider')]
    public function test_shift_leaves_out_what_moodle_forbids(string $how): void {
        global $DB;
        $this->forbid($how);
        $cmids = [(int) $this->denied->cmid, (int) $this->open->cmid];
        $courseid = (int) $this->course->id;
        $preview = (new preview_manager())->build($courseid, 'shift_dates', ['delta' => DAYSECS], $cmids);
        $this->assertSame([(int) $this->open->cmid], array_keys($preview['changes']));
        $this->assertSame([edit_rights::CODE], array_column($preview['errors'], 'code'));

        $batchid = (new batch_manager())->execute($courseid, 'shift_dates', ['delta' => DAYSECS], $cmids, (int) $this->teacher->id);
        $this->assertSame((int) $this->denied->duedate, (int) $this->value($this->denied, 'duedate'));
        $this->assertSame($this->open->duedate + DAYSECS, (int) $this->value($this->open, 'duedate'));
        $item = $DB->get_record('local_coursectrl_batch_item', ['batchid' => $batchid, 'entityid' => $this->denied->cmid]);
        $this->assertSame('error', $item->status);
        $this->assertSame(edit_rights::CODE, json_decode($item->resultjson, true)['code']);
    }

    /**
     * Nothing is recorded when no activity is left, for a selection, for single dates and for removing dates.
     *
     * @dataProvider forbidden_provider
     * @param string $how See forbid().
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('forbidden_provider')]
    public function test_refused_when_nothing_is_left(string $how): void {
        $this->forbid($how);
        $cmid = (int) $this->denied->cmid;
        $target = ['cmid' => $cmid, 'source' => 'adapter', 'field' => 'duedate', 'timestamp' => $this->denied->duedate];
        $before = $this->records();
        foreach (
            [
                ['shift_dates', ['delta' => DAYSECS]],
                ['shift_dates', ['delta' => DAYSECS, 'targets' => [$target]]],
                ['unset_dates', ['fields' => ['duedate']]],
            ] as [$action, $payload]
        ) {
            try {
                (new batch_manager())->execute((int) $this->course->id, $action, $payload, [$cmid], (int) $this->teacher->id);
                $this->fail($action . ' was not refused.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error_no_permission', $e->errorcode);
            }
        }
        $this->assertSame($before, $this->records());
        $this->assertSame((int) $this->denied->duedate, (int) $this->value($this->denied, 'duedate'));
    }

    /**
     * Showing an activity needs the permission of core to show it; one without refuses the whole request.
     */
    public function test_unhide_needs_the_permission_of_core(): void {
        global $DB;
        $cmids = [(int) $this->denied->cmid, (int) $this->open->cmid];
        $execute = fn () => (new batch_manager())->execute(
            (int) $this->course->id,
            batch_manager::ACTION_UNHIDE,
            [],
            $cmids,
            (int) $this->teacher->id
        );
        $this->forbid(edit_rights::VISIBILITY);
        $before = $this->records();
        try {
            $execute();
            $this->fail('Not refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_no_permission', $e->errorcode);
        }
        $this->assertSame($before, $this->records());
        [$insql, $params] = $DB->get_in_or_equal($cmids);
        $this->assertSame(0, $DB->count_records_select('course_modules', "visible = 1 AND id $insql", $params));

        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        unassign_capability(edit_rights::VISIBILITY, $role, \context_module::instance($this->denied->cmid));
        $execute();
        $this->assertSame(2, $DB->count_records_select('course_modules', "visible = 1 AND id $insql", $params));
    }

    /**
     * Texts need the permission for exactly this text.
     */
    public function test_texts_need_the_permission_of_core(): void {
        global $DB;
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:changesummary', CAP_PROHIBIT, $role, \context_course::instance($this->course->id), true);
        $this->forbid(edit_rights::SETTINGS);
        $manager = new textreview_manager();
        $manager->scan_course((int) $this->course->id);
        $hitids = array_map(fn ($hit) => (int) $hit->get('id'), $manager->get_hits((int) $this->course->id));
        $this->assertCount(3, $hitids);

        $result = $manager->apply_changes((int) $this->course->id, $hitids, DAYSECS);
        $this->assertSame(1, $result['applied']);
        $this->assertSame([edit_rights::CODE, edit_rights::CODE], array_column($result['errors'], 'code'));
        $this->assertSame('From 15.03.2027', $DB->get_field('course', 'summary', ['id' => $this->course->id]));
        $this->assertStringContainsString('20.03.2027', $this->value($this->denied, 'intro'));
        $this->assertStringContainsString('21.03.2027', $this->value($this->open, 'intro'));
    }

    /**
     * Names of a course have permissions of their own.
     */
    public function test_course_names_have_their_own_permissions(): void {
        global $DB;
        $courseid = (int) $this->course->id;
        $may = fn (string $field) => edit_rights::may_change_text($courseid, 'course', $courseid, $field, (int) $this->teacher->id);
        $this->assertTrue($may('fullname'));
        $this->assertTrue($may('shortname'));
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('moodle/course:changeshortname', CAP_PROHIBIT, $role, \context_course::instance($courseid), true);
        $this->assertTrue($may('fullname'));
        $this->assertFalse($may('shortname'));
        $this->assertFalse(edit_rights::may_change_text($courseid, 'cm', -1, 'intro', (int) $this->teacher->id));
    }

    /**
     * An undo touches nothing when one of its activities was frozen in the meantime.
     */
    public function test_undo_needs_the_permission_of_core(): void {
        $courseid = (int) $this->course->id;
        $cmids = [(int) $this->denied->cmid, (int) $this->open->cmid];
        $batchid = (new batch_manager())->execute($courseid, 'shift_dates', ['delta' => DAYSECS], $cmids, (int) $this->teacher->id);
        $this->forbid('frozen');
        $result = (new rollback_manager())->rollback_batch($courseid, $batchid, (int) $this->teacher->id);
        $this->assertFalse($result['success']);
        $this->assertSame(edit_rights::CODE, $result['error']);
        foreach ([$this->denied, $this->open] as $assign) {
            $this->assertSame($assign->duedate + DAYSECS, (int) $this->value($assign, 'duedate'));
        }
        \context_module::instance($this->denied->cmid)->set_locked(false);
        $this->assertTrue((new rollback_manager())->rollback_batch($courseid, $batchid, (int) $this->teacher->id)['success']);
        $this->assertSame((int) $this->denied->duedate, (int) $this->value($this->denied, 'duedate'));
    }

    /**
     * The check does not ask the database once for every activity.
     */
    public function test_number_of_queries_does_not_depend_on_the_activities(): void {
        global $DB;
        $count = function (): int {
            global $DB;
            $cmids = $DB->get_fieldset_select('course_modules', 'id', 'course = ?', [$this->course->id]);
            accesslib_clear_all_caches_for_unit_testing();
            $this->setUser($this->teacher);
            has_capability('moodle/course:view', \context_course::instance($this->course->id));
            $before = $DB->perf_get_reads();
            $this->assertSame([], edit_rights::denied_cms((int) $this->course->id, $cmids, (int) $this->teacher->id));
            return $DB->perf_get_reads() - $before;
        };
        $few = $count();
        for ($i = 0; $i < 20; $i++) {
            $this->getDataGenerator()->create_module('page', ['course' => $this->course->id]);
        }
        $this->assertSame($few, $count());
    }
}
