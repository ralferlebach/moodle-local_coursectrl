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
 * Tests for rollback_manager.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\local\persistent\batch;
use local_coursectrl\local\persistent\snapshot;
use local_coursectrl\local\shift\entity_state;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\rollback_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\shift\entity_state::class)]
/**
 * Unit tests for rollback_manager.
 *
 * These tests use the real database (advanced_testcase) to exercise the full
 * persistence stack without mocking Moodle's $DB.
 *
 * @covers \local_coursectrl\manager\rollback_manager
 * @covers \local_coursectrl\local\shift\entity_state
 */
final class rollback_manager_test extends \advanced_testcase {
    /**
     * Create a batch record and return its id.
     *
     * @param int    $courseid Course id.
     * @param string $status   Batch status constant.
     * @return int Batch id.
     */
    private function create_batch(int $courseid, string $status = batch::STATUS_EXECUTED): int {
        global $DB;
        return (int) $DB->insert_record('local_coursectrl_batch', (object)[
            'courseid' => $courseid,
            'userid' => 2,
            'action' => 'shift_dates',
            'payloadjson' => '{}',
            'status' => $status,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);
    }

    /**
     * Create a snapshot record for a batch.
     *
     * @param int    $batchid   Batch id.
     * @param int    $entityid  Entity (cmid) id.
     * @param string $component Frankenstyle component.
     * @param array  $state     State to serialise.
     * @param bool   $recordafter Record the current state as post-batch state (false = batch before 1.4.1).
     */
    private function create_snapshot(
        int $batchid,
        int $entityid,
        string $component,
        array $state = [],
        bool $recordafter = true
    ): void {
        global $DB;
        // Like batch_manager::record_after_states(): the state right after the batch.
        if ($recordafter && !array_key_exists(entity_state::AFTER_KEY, $state)) {
            $after = entity_state::read($component, $entityid, new \local_coursectrl\manager\registry());
            if ($after !== null) {
                $state[entity_state::AFTER_KEY] = $after;
            }
        }
        $DB->insert_record('local_coursectrl_snapshot', (object)[
            'batchid' => $batchid,
            'entitytype' => 'cm',
            'entityid' => $entityid,
            'component' => $component,
            'statejson' => json_encode($state),
            'timecreated' => time(),
        ]);
    }

    /**
     * get_course_batches returns empty array when no batches exist.
     */
    public function test_get_course_batches_empty(): void {
        $this->resetAfterTest();
        $manager = new rollback_manager();
        $this->assertSame([], $manager->get_course_batches(999));
    }

    /**
     * get_course_batches returns batches for the course newest-first.
     */
    public function test_get_course_batches_returns_newest_first(): void {
        $this->resetAfterTest();
        $courseid = 1;
        $id1 = $this->create_batch($courseid);
        sleep(1);
        $id2 = $this->create_batch($courseid);

        $manager = new rollback_manager();
        $batches = $manager->get_course_batches($courseid);

        $this->assertCount(2, $batches);
        // Newest first.
        $this->assertSame($id2, $batches[0]['id']);
        $this->assertSame($id1, $batches[1]['id']);
    }

    /**
     * can_rollback is true only for executed batches that have snapshots.
     */
    public function test_can_rollback_flag(): void {
        $this->resetAfterTest();
        $courseid = 1;
        $batchid = $this->create_batch($courseid, batch::STATUS_EXECUTED);
        $this->create_snapshot($batchid, 10, 'mod_assign', ['duedate' => 1000]);

        $manager = new rollback_manager();
        $batches = $manager->get_course_batches($courseid);

        $this->assertTrue($batches[0]['has_snapshots']);
        $this->assertTrue($batches[0]['can_rollback']);
    }

    /**
     * can_rollback is false for a batch without snapshots.
     */
    public function test_no_snapshots_cannot_rollback(): void {
        $this->resetAfterTest();
        $batchid = $this->create_batch(1, batch::STATUS_EXECUTED);
        unset($batchid);

        $manager = new rollback_manager();
        $batches = $manager->get_course_batches(1);

        $this->assertFalse($batches[0]['has_snapshots']);
        $this->assertFalse($batches[0]['can_rollback']);
    }

    /**
     * rollback_batch returns error result for non-existent batch.
     */
    public function test_rollback_nonexistent_batch_returns_error(): void {
        $this->resetAfterTest();
        $manager = new rollback_manager();
        $result = $manager->rollback_batch(0, 999999, 2);
        $this->assertFalse($result['success']);
        $this->assertSame('batch_not_found', $result['error']);
    }

    /**
     * rollback_batch rejects batches not in 'executed' status.
     */
    public function test_rollback_non_executed_batch_rejected(): void {
        $this->resetAfterTest();
        $batchid = $this->create_batch(1, batch::STATUS_ROLLED_BACK);
        $manager = new rollback_manager();
        $result = $manager->rollback_batch(1, $batchid, 2);
        $this->assertFalse($result['success']);
        $this->assertSame('batch_not_rollbackable', $result['error']);
    }

    /**
     * rollback_batch returns error when no snapshots exist for the batch.
     */
    public function test_rollback_with_no_snapshots_returns_error(): void {
        $this->resetAfterTest();
        $batchid = $this->create_batch(1, batch::STATUS_EXECUTED);
        $manager = new rollback_manager();
        $result = $manager->rollback_batch(1, $batchid, 2);
        $this->assertFalse($result['success']);
        $this->assertSame('no_snapshots', $result['error']);
    }

    /**
     * A snapshot whose course module is not in the course is refused.
     */
    public function test_rollback_foreign_cm_is_refused(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $other->id]);
        $batchid = $this->create_batch((int) $course->id);
        $this->create_snapshot(
            $batchid,
            (int) $assign->cmid,
            'mod_assign',
            ['component' => 'mod_assign', 'cmid' => (int) $assign->cmid, 'fields' => ['duedate' => 1]]
        );

        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertFalse($result['success']);
        $this->assertSame('rollback_incomplete', $result['error']);
        $this->assertSame(0, $result['restored']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame('failed', $result['items'][0]['status']);
        $this->assertSame('cm_not_in_course', $result['items'][0]['message']);
        $this->assert_batch_status($batchid, batch::STATUS_EXECUTED);
    }

    /**
     * A snapshot for a module type without adapter is a failure, not a success.
     */
    public function test_rollback_missing_adapter_recorded_as_error(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $label = $this->getDataGenerator()->create_module('label', ['course' => $course->id]);
        $batchid = $this->create_batch((int) $course->id);
        $this->create_snapshot($batchid, (int) $label->cmid, 'mod_label', ['cmid' => (int) $label->cmid]);

        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertFalse($result['success']);
        $this->assertSame(0, $result['restored']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame('failed', $result['items'][0]['status']);
        $this->assertSame('no_adapter', $result['items'][0]['message']);
        $this->assert_batch_status($batchid, batch::STATUS_EXECUTED);
    }

    /**
     * Adapter results that are not a verified success are never counted as restored.
     *
     * @dataProvider failing_adapter_results
     * @param array|null $adapterresult Result the fake adapter returns; null = throw.
     * @param string     $code          Expected failure code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failing_adapter_results')]
    public function test_rollback_failing_adapter_changes_nothing(?array $adapterresult, string $code): void {
        global $DB;
        $this->resetAfterTest();
        // Real transactions: the test must observe the database rollback itself.
        $this->preventResetByRollback();
        $sink = $this->redirectEvents();
        [$course, $assign, $batchid, $shifted, $original] = $this->mixed_batch();

        $registry = $this->fake_registry($adapterresult);
        $result = (new rollback_manager($registry))->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertFalse($result['success']);
        $this->assertSame('rollback_incomplete', $result['error']);
        $this->assertSame(0, $result['restored']);
        $this->assertSame(1, $result['failed']);
        $statuses = array_column($result['items'], 'status', 'component');
        $this->assertSame('not_applied', $statuses['core_coursemodule']);
        $this->assertSame('failed', $statuses['mod_assign']);
        $messages = array_column($result['items'], 'message', 'component');
        $this->assertSame($code, $messages['mod_assign']);

        // All-or-nothing: the restorable core_coursemodule entry was not written either.
        $this->assertSame($shifted, (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid]));
        $this->assertNotSame($original, $shifted);
        $this->assert_batch_status($batchid, batch::STATUS_EXECUTED);
        foreach ($sink->get_events() as $event) {
            $this->assertNotInstanceOf(\local_coursectrl\event\batch_rolled_back::class, $event);
        }
    }

    /**
     * Failing adapter results and their expected codes.
     *
     * @return array
     */
    public static function failing_adapter_results(): array {
        return [
            'explicit failed' => [['status' => 'failed', 'code' => 'invalid_snapshot'], 'invalid_snapshot'],
            'failed without code' => [['status' => 'failed'], 'restore_failed'],
            'legacy error' => [['status' => 'error', 'code' => 'cmid_unresolved'], 'cmid_unresolved'],
            'empty result' => [[], 'restore_not_supported'],
            'unknown status' => [['status' => 'partially'], 'unknown_restore_status'],
            'missing status' => [['cmid' => 1], 'unknown_restore_status'],
            'exception' => [null, 'restore_exception'],
            'claims restored but value differs' => [['status' => 'restored', 'restored' => ['duedate' => 1]], 'verify_mismatch'],
        ];
    }

    /**
     * A real shift and its rollback: all values come back, events and status follow.
     */
    public function test_rollback_after_real_shift_restores_everything_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $assign, $due, $expected] = $this->create_assign_with_completion_date();

        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => 7 * DAYSECS],
            [(int) $assign->cmid],
            2
        );
        $this->assertSame($due + 7 * DAYSECS, (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
        $this->assertSame(
            $expected + 7 * DAYSECS,
            (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid])
        );
        $this->assertSame($expected + 7 * DAYSECS, $this->completion_event_time((int) $assign->id));

        $sink = $this->redirectEvents();
        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertTrue($result['success'], json_encode($result));
        $this->assertSame(0, $result['failed']);
        $this->assertGreaterThanOrEqual(2, $result['restored']);
        $this->assertSame($due, (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
        $this->assertSame($expected, (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid]));
        $this->assertSame($due, (int) $DB->get_field(
            'event',
            'timestart',
            ['modulename' => 'assign', 'instance' => $assign->id, 'eventtype' => 'due']
        ));
        $this->assertSame($expected, $this->completion_event_time((int) $assign->id));
        $this->assert_batch_status($batchid, batch::STATUS_ROLLED_BACK);
        $events = array_filter(
            $sink->get_events(),
            fn ($e) => $e instanceof \local_coursectrl\event\batch_rolled_back
        );
        $this->assertCount(1, $events);

        // A second rollback of the same batch is refused and changes nothing.
        $again = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);
        $this->assertFalse($again['success']);
        $this->assertSame('batch_not_rollbackable', $again['error']);
    }

    /**
     * A core_coursemodule snapshot that already matches is a no-op, not a failure.
     */
    public function test_rollback_core_coursemodule_already_matching_is_noop(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $batchid = $this->create_batch((int) $course->id);
        $this->create_snapshot(
            $batchid,
            (int) $assign->cmid,
            'core_coursemodule',
            ['completionexpected' => 0, 'availability' => '']
        );

        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertTrue($result['success']);
        $this->assertSame(0, $result['restored']);
        $this->assertSame('noop', $result['items'][0]['status']);
        $this->assert_batch_status($batchid, batch::STATUS_ROLLED_BACK);
    }

    /**
     * A core_coursemodule snapshot with malformed values is refused.
     */
    public function test_rollback_core_coursemodule_rejects_malformed_values(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $batchid = $this->create_batch((int) $course->id);
        $this->create_snapshot(
            $batchid,
            (int) $assign->cmid,
            'core_coursemodule',
            ['completionexpected' => '1e200', 'availability' => '{broken']
        );

        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertFalse($result['success']);
        $this->assertSame('invalid_snapshot', $result['items'][0]['message']);
        $this->assertSame(0, (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid]));
    }

    /**
     * Course, assignment, batch with a restorable core entry and an assign entry.
     *
     * @return array [course, assign, batchid, shifted completionexpected, original completionexpected]
     */
    private function mixed_batch(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => mktime(12, 0, 0, 6, 1, 2026)]);
        $original = mktime(9, 0, 0, 6, 1, 2026);
        $shifted = $original + DAYSECS;
        $DB->set_field('course_modules', 'completionexpected', $shifted, ['id' => $assign->cmid]);
        $batchid = $this->create_batch((int) $course->id);
        $this->create_snapshot(
            $batchid,
            (int) $assign->cmid,
            'core_coursemodule',
            ['completionexpected' => $original, 'availability' => '']
        );
        $this->create_snapshot($batchid, (int) $assign->cmid, 'mod_assign', [
            'component' => 'mod_assign', 'cmid' => (int) $assign->cmid, 'instanceid' => (int) $assign->id,
            'fields' => ['duedate' => 1], 'version' => 1,
        ]);
        return [$course, $assign, $batchid, $shifted, $original];
    }

    /**
     * Registry whose mod_assign adapter returns a fixed result (or throws).
     *
     * @param array|null $adapterresult Result to return; null throws.
     * @return registry
     */
    private function fake_registry(?array $adapterresult): registry {
        $adapter = new class ($adapterresult) extends \coursectrlmod_assign\adapter {
            /** @var array|null */
            private ?array $fixed;

            /**
             * Constructor.
             *
             * @param array|null $fixed Result to return; null throws.
             */
            public function __construct(?array $fixed) {
                $this->fixed = $fixed;
            }

            /**
             * Return the fixed result without writing.
             *
             * @param array $state Snapshot.
             * @return array
             */
            public function restore_state(array $state): array {
                if ($this->fixed === null) {
                    throw new \coding_exception('injected failure');
                }
                return $this->fixed;
            }
        };
        return new class ($adapter) extends registry {
            /** @var \local_coursectrl\local\contract\activity_adapter */
            private $adapter;

            /**
             * Constructor.
             *
             * @param \local_coursectrl\local\contract\activity_adapter $adapter Adapter.
             */
            public function __construct($adapter) {
                parent::__construct([]);
                $this->adapter = $adapter;
            }

            /**
             * Return the injected adapter for mod_assign.
             *
             * @param string $component Component.
             * @return \local_coursectrl\local\contract\activity_adapter|null
             */
            public function get_for_component(string $component): ?\local_coursectrl\local\contract\activity_adapter {
                return $component === 'mod_assign' ? $this->adapter : null;
            }
        };
    }

    /**
     * Assert the stored batch status.
     *
     * @param int    $batchid Batch id.
     * @param string $status  Expected status.
     */
    private function assert_batch_status(int $batchid, string $status): void {
        global $DB;
        $this->assertSame($status, $DB->get_field('local_coursectrl_batch', 'status', ['id' => $batchid]));
    }

    /**
     * Start time of the "expected completion" calendar event of an assignment.
     *
     * @param int $instanceid Assignment id.
     * @return int 0 when no event exists.
     */
    private function completion_event_time(int $instanceid): int {
        global $DB;
        return (int) $DB->get_field('event', 'timestart', ['modulename' => 'assign', 'instance' => $instanceid,
            'eventtype' => \core_completion\api::COMPLETION_EVENT_TYPE_DATE_COMPLETION_EXPECTED]);
    }

    /**
     * rollback_batch restores core_coursemodule snapshot without an adapter.
     * Verifies P0 fix: completionexpected and availability are written back
     * directly to course_modules; no adapter is required.
     */
    public function test_rollback_core_coursemodule_restores_fields(): void {
        global $DB;
        $this->resetAfterTest();

        $course  = $this->getDataGenerator()->create_course();
        $assign  = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cmid    = (int) $assign->cmid;
        $oldval  = mktime(9, 0, 0, 6, 1, 2026);
        $newval  = $oldval + 86400;

        // Simulate a CM-level shift: set completionexpected to the shifted value.
        $DB->set_field('course_modules', 'completionexpected', $newval, ['id' => $cmid]);

        // Create a batch and a core_coursemodule snapshot with the old value.
        $batchid = $this->create_batch($course->id, batch::STATUS_EXECUTED);
        $this->create_snapshot(
            $batchid,
            $cmid,
            'core_coursemodule',
            ['completionexpected' => $oldval, 'availability' => '']
        );

        $manager = new rollback_manager();
        $result  = $manager->rollback_batch($course->id, $batchid, 2);

        $this->assertTrue($result['success'], 'Rollback must succeed');
        $this->assertSame(1, $result['restored']);
        $this->assertSame(0, $result['failed']);

        // Verify the DB row was actually restored.
        $restored = $DB->get_field('course_modules', 'completionexpected', ['id' => $cmid]);
        $this->assertSame($oldval, (int) $restored, 'completionexpected must be rolled back');

        // No no_adapter errors.
        foreach ($result['items'] as $item) {
            $this->assertNotSame('no_adapter', $item['message']);
        }
    }

    /**
     * Rollback refuses when a field the batch wrote was changed afterwards (Local #41).
     *
     * @dataProvider later_change_provider
     * @param string $table Table changed after the batch: assign or course_modules.
     * @param string $field Field changed after the batch.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('later_change_provider')]
    public function test_rollback_refuses_after_later_change(string $table, string $field): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $assign, $due, $expected] = $this->create_assign_with_completion_date();
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => 7 * DAYSECS],
            [(int) $assign->cmid],
            2
        );

        // A teacher edits the date by hand after the shift.
        $manual = mktime(9, 0, 0, 7, 1, 2026);
        $id = $table === 'assign' ? (int) $assign->id : (int) $assign->cmid;
        $DB->set_field($table, $field, $manual, ['id' => $id]);
        $before = [
            'duedate' => (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]),
            'completionexpected' => (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid]),
        ];

        $sink = $this->redirectEvents();
        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertFalse($result['success']);
        $this->assertSame('changed_since_batch', $result['error']);
        $this->assertSame(0, $result['restored']);
        $this->assertSame(1, $result['failed']);
        $this->assertSame((int) $assign->cmid, $result['items'][0]['entityid']);
        $this->assertSame([$field], $result['items'][0]['fields']);
        // Nothing was written: the later change and the other shifted field stay.
        $this->assertSame($before['duedate'], (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
        $this->assertSame(
            $before['completionexpected'],
            (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid])
        );
        $this->assert_batch_status($batchid, batch::STATUS_EXECUTED);
        $this->assertEmpty(array_filter(
            $sink->get_events(),
            fn ($e) => $e instanceof \local_coursectrl\event\batch_rolled_back
        ));

        // Once the hand edit is reverted to the batch result, the rollback works again.
        $DB->set_field(
            $table,
            $field,
            $table === 'assign' ? $due + 7 * DAYSECS : $expected + 7 * DAYSECS,
            ['id' => $id]
        );
        $retry = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);
        $this->assertTrue($retry['success'], json_encode($retry));
        $this->assertSame($due, (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
    }

    /**
     * Fields changed between batch and rollback.
     *
     * @return array
     */
    public static function later_change_provider(): array {
        return [
            'activity date' => ['assign', 'duedate'],
            'course module date' => ['course_modules', 'completionexpected'],
        ];
    }

    /**
     * Every snapshot of an executed batch records the state the batch left behind.
     */
    public function test_batch_records_after_state(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $due = mktime(12, 0, 0, 6, 1, 2026);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => $due]);
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => DAYSECS],
            [(int) $assign->cmid],
            2
        );
        $snaps = $DB->get_records('local_coursectrl_snapshot', ['batchid' => $batchid]);
        $this->assertNotEmpty($snaps);
        foreach ($snaps as $snap) {
            $state = json_decode($snap->statejson, true);
            $this->assertArrayHasKey(\local_coursectrl\local\shift\entity_state::AFTER_KEY, $state, $snap->component);
            if ($snap->component === 'mod_assign') {
                $this->assertSame($due + DAYSECS, $state['after']['duedate']);
                $this->assertSame($due, (int) $state['duedate']);
            }
        }
    }
    /**
     * A snapshot without recorded post-batch state is not restored blindly (Local #41, AK3).
     */
    public function test_rollback_refuses_unverifiable_snapshot(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cmid = (int) $assign->cmid;
        $shifted = mktime(9, 0, 0, 6, 2, 2026);
        $DB->set_field('course_modules', 'completionexpected', $shifted, ['id' => $cmid]);
        $batchid = $this->create_batch((int) $course->id);
        // A batch from before 1.4.1: no post-batch state.
        $this->create_snapshot(
            $batchid,
            $cmid,
            'core_coursemodule',
            ['completionexpected' => $shifted - 86400, 'availability' => ''],
            false
        );

        $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);

        $this->assertFalse($result['success']);
        $this->assertSame('snapshot_unverifiable', $result['error']);
        $this->assertSame(0, $result['restored']);
        $this->assertSame('snapshot_unverifiable', $result['items'][0]['message']);
        $this->assertSame($shifted, (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cmid]));
        $this->assert_batch_status($batchid, batch::STATUS_EXECUTED);
    }

    /**
     * While another change or undo holds the course, a rollback is refused and writes nothing;
     * once the course is free it succeeds exactly once (Local #41, AK3/DoD3: concurrent rollback).
     */
    public function test_concurrent_rollback_is_refused(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        // PostgreSQL advisory locks are re-entrant within one connection; the record lock
        // factory behaves like a second process holding the lock.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cmid = (int) $assign->cmid;
        $old = mktime(9, 0, 0, 6, 1, 2026);
        $DB->set_field('course_modules', 'completionexpected', $old + 86400, ['id' => $cmid]);
        $batchid = $this->create_batch((int) $course->id);
        $this->create_snapshot($batchid, $cmid, 'core_coursemodule', ['completionexpected' => $old, 'availability' => '']);

        $held = \local_coursectrl\local\shift\course_change_lock::acquire((int) $course->id);
        $this->assertNotNull($held);
        try {
            $result = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);
        } finally {
            $held->release();
        }
        $this->assertFalse($result['success']);
        $this->assertSame('course_change_running', $result['error']);
        $this->assertSame($old + 86400, (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cmid]));
        $this->assert_batch_status($batchid, batch::STATUS_EXECUTED);

        $first = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);
        $second = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);
        $this->assertTrue($first['success']);
        $this->assertFalse($second['success']);
        $this->assertSame('batch_not_rollbackable', $second['error']);
        $this->assertSame($old, (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cmid]));
    }

    /**
     * A new batch on a course whose undo is running is refused before anything is written.
     */
    public function test_batch_refused_while_course_change_runs(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => mktime(9, 0, 0, 6, 1, 2026)]);
        $batches = $DB->count_records('local_coursectrl_batch');
        $held = \local_coursectrl\local\shift\course_change_lock::acquire((int) $course->id);
        try {
            (new \local_coursectrl\manager\batch_manager())->execute(
                (int) $course->id,
                'shift_dates',
                ['delta' => 86400],
                [(int) $assign->cmid],
                2
            );
            $this->fail('A batch must not start while the course is locked');
        } catch (\moodle_exception $e) {
            $this->assertSame('course_change_running', $e->errorcode);
        } finally {
            $held->release();
        }
        $this->assertSame($batches, $DB->count_records('local_coursectrl_batch'));
        $this->assertSame(mktime(9, 0, 0, 6, 1, 2026), (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
    }

    /**
     * Course with completion and one assign with due date and expected completion date.
     *
     * @return array [course, assign, duedate, completionexpected]
     */
    private function create_assign_with_completion_date(): array {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $due = mktime(12, 0, 0, 6, 1, 2026);
        $expected = mktime(12, 0, 0, 6, 2, 2026);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => $due, 'completion' => COMPLETION_TRACKING_MANUAL, 'completionexpected' => $expected]);
        return [$course, $assign, $due, $expected];
    }
}
