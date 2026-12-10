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
 * Core calendar events follow shift and rollback; refresh failures are recorded and retried (#53).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\calendar;

use local_coursectrl\local\persistent\batch;
use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\rollback_manager;

#[\PHPUnit\Framework\Attributes\CoversClass(calendar_refresh::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(completion_calendar_sync::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\task\refresh_calendar::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\contract\abstract_activity_adapter::class)]
/**
 * Calendar consistency tests.
 *
 * @covers \local_coursectrl\local\calendar\calendar_refresh
 * @covers \local_coursectrl\local\calendar\completion_calendar_sync
 * @covers \local_coursectrl\task\refresh_calendar
 * @covers \local_coursectrl\local\contract\abstract_activity_adapter
 */
final class calendar_refresh_test extends \advanced_testcase {
    /** @var int Base timestamp in the future, so that every module creates its events. */
    private const BASE = 1893456000;

    /**
     * Module events of an instance, keyed by event type.
     *
     * @param string $modname Module name.
     * @param int $instance Instance id.
     * @return array<string, int>
     */
    private function events(string $modname, int $instance): array {
        global $DB;
        $events = [];
        foreach ($DB->get_records('event', ['modulename' => $modname, 'instance' => $instance], 'eventtype') as $e) {
            $this->assertArrayNotHasKey($e->eventtype, $events, "Duplicate {$e->eventtype} event of $modname");
            $events[$e->eventtype] = (int) $e->timestart;
        }
        return $events;
    }

    /**
     * Shift, a second shift and the undo keep every core event in line with the module dates.
     *
     * @dataProvider module_provider
     * @param string $modname Module name.
     * @param array $dates Date fields => offset from BASE.
     * @param string[] $types Event types that must exist.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('module_provider')]
    public function test_events_follow_shift_repeat_and_undo(string $modname, array $dates, array $types): void {
        $this->resetAfterTest();
        global $DB;
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $record = ['course' => $course->id];
        foreach ($dates as $field => $offset) {
            $record[$field] = self::BASE + $offset;
        }
        $created = $this->getDataGenerator()->create_module($modname, $record);
        // Some third-party generators return a domain object; take ids from the course module.
        $cmid = (int) ($created->cmid ?? $DB->get_field_sql(
            'SELECT MAX(id) FROM {course_modules} WHERE course = ?',
            [$course->id]
        ));
        $module = (object) ['cmid' => $cmid, 'id' => (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid])];
        $before = $this->events($modname, (int) $module->id);
        foreach ($types as $type) {
            $this->assertArrayHasKey($type, $before, "$modname creates no $type event");
        }

        $manager = new batch_manager();
        $first = $manager->execute((int) $course->id, 'shift_dates', ['delta' => 3 * DAYSECS], [(int) $module->cmid], 2);
        $after = $this->events($modname, (int) $module->id);
        $this->assertSame(array_keys($before), array_keys($after));
        foreach ($before as $type => $time) {
            $this->assertSame($time + 3 * DAYSECS, $after[$type], "$modname $type after the shift");
        }
        $this->assertSame([], calendar_refresh::recorded(new batch($first)));

        // Running the same shift again moves the events again; still one event per type.
        $second = $manager->execute((int) $course->id, 'shift_dates', ['delta' => 3 * DAYSECS], [(int) $module->cmid], 2);
        $again = $this->events($modname, (int) $module->id);
        foreach ($before as $type => $time) {
            $this->assertSame($time + 6 * DAYSECS, $again[$type], "$modname $type after the second shift");
        }

        // Undo both, newest first: the original events come back.
        $rollback = new rollback_manager();
        $this->assertTrue($rollback->rollback_batch((int) $course->id, $second, 2)['success']);
        $this->assertTrue($rollback->rollback_batch((int) $course->id, $first, 2)['success']);
        $this->assertSame($before, $this->events($modname, (int) $module->id), "$modname after the undo");
    }

    /**
     * Quiz, assign, forum and workshop (the issue), plus choice and scorm whose events stayed stale
     * before the default refresh called core.
     *
     * @return array
     */
    public static function module_provider(): array {
        return [
            'assign' => ['assign', ['allowsubmissionsfromdate' => 0, 'duedate' => 7 * DAYSECS,
                'gradingduedate' => 9 * DAYSECS], ['due', 'gradingdue']],
            'quiz' => ['quiz', ['timeopen' => 0, 'timeclose' => 7 * DAYSECS], ['open', 'close']],
            'forum' => ['forum', ['duedate' => 7 * DAYSECS, 'cutoffdate' => 9 * DAYSECS], ['due']],
            'workshop' => ['workshop', ['submissionstart' => 0, 'submissionend' => 3 * DAYSECS,
                'assessmentstart' => 4 * DAYSECS, 'assessmentend' => 7 * DAYSECS],
                ['opensubmission', 'closesubmission', 'openassessment', 'closeassessment']],
            'choice' => ['choice', ['timeopen' => 0, 'timeclose' => 7 * DAYSECS], ['open', 'close']],
            'scorm' => ['scorm', ['timeopen' => 0, 'timeclose' => 7 * DAYSECS], ['open', 'close']],
        ];
    }

    /**
     * Questionnaire (third party) rebuilds its open/close events through its own function.
     */
    public function test_questionnaire_events_follow_shift(): void {
        global $CFG;
        if (!file_exists($CFG->dirroot . '/mod/questionnaire/version.php')) {
            $this->markTestSkipped('mod_questionnaire is not installed on this site.');
        }
        $this->test_events_follow_shift_repeat_and_undo(
            'questionnaire',
            ['opendate' => 0, 'closedate' => 7 * DAYSECS],
            ['close']
        );
    }

    /**
     * An injected refresh failure is recorded on the batch, shown as pending, queued as a task,
     * and the task repairs the event and marks the entry as recovered.
     */
    public function test_failure_is_recorded_and_retried(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => self::BASE + 7 * DAYSECS]);
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => DAYSECS],
            [(int) $assign->cmid],
            2
        );
        // A later direct write leaves the event behind, as a failed refresh would.
        $DB->set_field('assign', 'duedate', self::BASE + 20 * DAYSECS, ['id' => $assign->id]);

        $failing = new class extends \coursectrlmod_assign\adapter {
            /**
             * Injected fault.
             *
             * @param int[] $cmids Course module ids.
             * @return void
             */
            public function refresh_calendar_for_cmids(array $cmids): void {
                throw new \coding_exception('injected calendar failure');
            }
        };
        $failures = calendar_refresh::run(
            ['mod_assign' => ['adapter' => $failing, 'cmids' => [(int) $assign->cmid]]],
            [],
            $batchid,
            'execute'
        );

        $this->assertCount(1, $failures);
        $this->assertSame('mod_assign', $failures[0]['component']);
        $this->assertStringContainsString('injected calendar failure', $failures[0]['message']);
        $batch = new batch($batchid);
        $this->assertSame(1, calendar_refresh::pending_count($batch));
        $this->assertSame(batch::STATUS_EXECUTED, $batch->get('status'), 'The committed dates stay executed.');
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks('\\local_coursectrl\\task\\refresh_calendar'));
        $this->assertSame(self::BASE + 8 * DAYSECS, $this->events('assign', (int) $assign->id)['due']);

        $this->runAdhocTasks('\\local_coursectrl\\task\\refresh_calendar');

        $this->assertSame(self::BASE + 20 * DAYSECS, $this->events('assign', (int) $assign->id)['due']);
        $batch = new batch($batchid);
        $this->assertSame(0, calendar_refresh::pending_count($batch));
        $this->assertSame(calendar_refresh::STATE_RECOVERED, calendar_refresh::recorded($batch)[0]['state']);
        $this->assertCount(0, \core\task\manager::get_adhoc_tasks('\\local_coursectrl\\task\\refresh_calendar'));
    }

    /**
     * A retry that fails again keeps the entry pending and throws, so the task is rescheduled.
     */
    public function test_failed_retry_stays_pending(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => self::BASE + 7 * DAYSECS]);
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => DAYSECS],
            [(int) $assign->cmid],
            2
        );
        $batch = new batch($batchid);
        $batch->set('sideeffectsjson', json_encode(['calendar' => [['component' => 'mod_missing',
            'cmids' => [(int) $assign->cmid], 'message' => 'x', 'phase' => 'execute',
            'state' => calendar_refresh::STATE_PENDING, 'time' => time()]]]));
        $batch->update();

        try {
            calendar_refresh::retry($batchid, 'mod_missing', [(int) $assign->cmid], 'execute');
            $this->fail('A retry without adapter must throw.');
        } catch (\moodle_exception $e) {
            $this->assertSame('calendar_refresh_failed', $e->errorcode);
        }
        $this->assertSame(1, calendar_refresh::pending_count(new batch($batchid)));
    }

    /**
     * The history marks pending and recovered calendar updates.
     */
    public function test_history_shows_calendar_state(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => self::BASE + 7 * DAYSECS]);
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => DAYSECS],
            [(int) $assign->cmid],
            2
        );
        $batch = new batch($batchid);
        $entry = ['component' => 'mod_assign', 'cmids' => [(int) $assign->cmid], 'message' => 'x', 'phase' => 'execute',
            'state' => calendar_refresh::STATE_PENDING, 'time' => time()];
        $batch->set('sideeffectsjson', json_encode(['calendar' => [$entry]]));
        $batch->update();

        $row = (new \local_coursectrl\output\history_page((int) $course->id))
            ->export_for_template($PAGE->get_renderer('core'))['batchrows'][0];
        $this->assertTrue($row['calendarpending']);
        $this->assertFalse($row['calendarrecovered']);

        calendar_refresh::retry($batchid, 'mod_assign', [(int) $assign->cmid], 'execute');
        $row = (new \local_coursectrl\output\history_page((int) $course->id))
            ->export_for_template($PAGE->get_renderer('core'))['batchrows'][0];
        $this->assertFalse($row['calendarpending']);
        $this->assertTrue($row['calendarrecovered']);
    }

    /**
     * A shifted course that is backed up and restored keeps its events in line with the dates,
     * and undoing the batch in the original afterwards leaves the copy untouched (#53 B1.4).
     */
    public function test_backup_and_restore_after_shift_stay_consistent(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->enablecompletion = 1;
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => self::BASE + 7 * DAYSECS]);
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => 2 * DAYSECS],
            [(int) $assign->cmid],
            2
        );

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $course->id,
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
        $path = make_backup_temp_directory($backupid);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);
        $copy = $this->getDataGenerator()->create_course();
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
        // Core rebuilds module events of a restore in an adhoc task (it reports each module).
        $this->expectOutputRegex('/Refreshing events for assign/');
        $this->runAdhocTasks();

        $restored = $DB->get_record('assign', ['course' => $copy->id], '*', MUST_EXIST);
        $this->assertSame(self::BASE + 9 * DAYSECS, (int) $restored->duedate);
        $this->assertSame((int) $restored->duedate, $this->events('assign', (int) $restored->id)['due']);

        $this->assertTrue((new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2)['success']);
        $this->assertSame(self::BASE + 7 * DAYSECS, $this->events('assign', (int) $assign->id)['due']);
        $this->assertSame(self::BASE + 9 * DAYSECS, $this->events('assign', (int) $restored->id)['due']);
    }
}
