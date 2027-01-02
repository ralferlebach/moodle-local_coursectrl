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

namespace local_coursectrl\local\shift;

use local_coursectrl\external\execute_bulk_action;
use local_coursectrl\external\preview_bulk_action;
use local_coursectrl\local\strict_json;
use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\preview_manager;

#[\PHPUnit\Framework\Attributes\CoversClass(change_plan::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(preview_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(strict_json::class)]
/**
 * One plan for preview and execution: refused requests leave no trace, partial results are defined
 * (#42, #43).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\shift\change_plan
 * @covers     \local_coursectrl\manager\batch_manager
 * @covers     \local_coursectrl\manager\preview_manager
 * @covers     \local_coursectrl\local\strict_json
 */
final class change_plan_test extends \advanced_testcase {
    /** @var int Base timestamp. */
    private const BASE = 1893456000;

    /** @var \stdClass Course with completion. */
    private \stdClass $course;

    /** @var int Assignment with opening, due date, completionexpected and an availability date. */
    private int $assign;

    /** @var int Second assignment. */
    private int $second;

    /** @var int Page (no adapter dates) with completionexpected and an availability date. */
    private int $page;

    /** @var int Label (no adapter) with completionexpected and an availability date. */
    private int $label;

    /**
     * Course with adapter and non-adapter activities.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['enablecompletion' => 1]);
        $dates = ['course' => $this->course->id, 'allowsubmissionsfromdate' => self::BASE,
            'duedate' => self::BASE + 7 * DAYSECS];
        $this->assign = (int) $generator->create_module('assign', $dates)->cmid;
        $this->second = (int) $generator->create_module('assign', $dates)->cmid;
        $this->page = (int) $generator->create_module('page', ['course' => $this->course->id])->cmid;
        $this->label = (int) $generator->create_module('label', ['course' => $this->course->id])->cmid;
        $availability = json_encode(['op' => '&', 'showc' => [true], 'c' => [
            ['type' => 'date', 'd' => '>=', 't' => self::BASE + DAYSECS]]]);
        foreach ([$this->assign, $this->page, $this->label] as $cmid) {
            $DB->update_record('course_modules', (object) ['id' => $cmid, 'availability' => $availability,
                'completionexpected' => self::BASE + 5 * DAYSECS]);
        }
    }

    /**
     * Everything a request could change.
     *
     * @return array
     */
    private function state(): array {
        global $DB;
        $state = ['assign' => $DB->get_records('assign', [], 'id'),
            'cm' => $DB->get_records('course_modules', [], 'id', 'id, completionexpected, availability, visible')];
        foreach (['batch', 'batch_item', 'snapshot'] as $table) {
            $state[$table] = $DB->count_records('local_coursectrl_' . $table);
        }
        $state['tasks'] = $DB->count_records('task_adhoc');
        $state['events'] = $DB->count_records('event');
        return $state;
    }

    /**
     * Target descriptor.
     *
     * @param int $cmid Course module id.
     * @param string $field Field.
     * @param string|null $source Source, null = matching the field.
     * @return array
     */
    private static function target(int $cmid, string $field, ?string $source = null): array {
        $source ??= \local_coursectrl\local\dto\shift_target::resolve_source($field);
        return ['cmid' => $cmid, 'source' => $source, 'field' => $field, 'timestamp' => self::BASE];
    }

    /**
     * Values of a preview by cmid and field, as the browser sends them back.
     *
     * @param array $preview Result of preview_manager::build().
     * @param string $key old or new.
     * @return array
     */
    private static function values(array $preview, string $key): array {
        $values = [];
        foreach ($preview['changes'] as $cmid => $change) {
            foreach ($change->get_fields() as $field => $fd) {
                if (!empty($fd['shifted'])) {
                    $values[$cmid][$field] = $fd[$key];
                }
            }
        }
        return $values;
    }

    /**
     * Current values in the same shape.
     *
     * @param array $like Values to look up.
     * @return array
     */
    private function current(array $like): array {
        global $DB;
        $current = [];
        foreach ($like as $cmid => $fields) {
            $cm = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
            $row = $DB->get_record($cm->modname, ['id' => $cm->instance]);
            $availability = availability_dates::list($cm->availability);
            foreach (array_keys($fields) as $field) {
                $current[$cmid][$field] = (int) ($availability[$field] ?? $cm->{$field} ?? $row->{$field});
            }
        }
        return $current;
    }

    /**
     * Requests that must be refused as a whole; %a, %l, %p and %x stand for course modules.
     *
     * @return array
     */
    public static function refused_provider(): array {
        return [
            'unknown field without adapter' => [['fields' => ['nosuchfield']], ['label']],
            'module field without adapter' => [['fields' => ['duedate']], ['label']],
            'unknown field next to a valid activity' => [['fields' => ['duedate']], ['assign', 'label']],
            'empty field list without adapter' => [['fields' => []], ['label']],
            'field list is a string' => [['fields' => 'duedate'], ['label', 'assign']],
            'module field forged as cm' => [['targets' => [['assign', 'duedate', 'cm']]], []],
            'unknown field forged as cm' => [['targets' => [['label', 'visible', 'cm']]], []],
            'unknown source' => [['targets' => [['assign', 'duedate', 'sql']]], []],
            'availability key that does not exist' => [['targets' => [['label', 'availability_from_7', null]]], []],
            'availability direction that does not exist' => [['targets' => [['label', 'availability_until_0', null]]], []],
            'unknown module field' => [['targets' => [['assign', 'nosuchfield', null]]], []],
            'date that is not set' => [['targets' => [['assign', 'cutoffdate', null]]], []],
            'valid target next to an unknown one' => [['targets' => [['assign', 'duedate', null],
                ['label', 'availability_from_7', null]]], []],
            'foreign course module' => [['targets' => [['assign', 'duedate', null], ['foreign', 'duedate', null]]], []],
            'empty target list' => [['targets' => []], ['assign']],
            'targets are no list' => [['targets' => 'all'], ['assign']],
            'targets are null' => [['targets' => null], ['assign']],
            'preview values are null' => [['expected' => null], ['assign']],
        ];
    }

    /**
     * A refused request changes nothing: no date, batch, item, snapshot, event, task.
     *
     * @dataProvider refused_provider
     * @param array $payload Payload; targets as [activity, field, source].
     * @param string[] $activities Activities by property name.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_provider')]
    public function test_refused_requests_leave_no_trace(array $payload, array $activities): void {
        $foreign = $this->getDataGenerator()->create_module('assign', ['course' => $this->getDataGenerator()->create_course()->id,
            'duedate' => self::BASE]);
        $ids = ['assign' => $this->assign, 'label' => $this->label, 'foreign' => (int) $foreign->cmid];
        if (is_array($payload['targets'] ?? null)) {
            $payload['targets'] = array_map(fn ($t) => self::target($ids[$t[0]], $t[1], $t[2]), $payload['targets']);
        }
        $payload['delta'] = DAYSECS;
        $cmids = array_map(fn ($name) => $ids[$name], $activities);
        $before = $this->state();
        $sink = $this->redirectEvents();
        $attempts = [
            'manager' => fn () => (new batch_manager())->execute((int) $this->course->id, 'shift_dates', $payload, $cmids, 2),
            'web service' => fn () => execute_bulk_action::execute(
                (int) $this->course->id,
                'shift_dates',
                json_encode($payload),
                $cmids
            ),
        ];
        foreach ($attempts as $path => $attempt) {
            try {
                $attempt();
                $this->fail($path . ' accepted the request');
            } catch (\moodle_exception $e) {
                $this->assertContains($e->errorcode, ['error_nothing_executable', 'invalid_targets', 'invalidcmid',
                    'stale_preview', 'invalid_expected'], $path);
                $this->assertNotSame('[[' . $e->errorcode . ']]', $e->getMessage());
            }
            $this->assertEquals($before, $this->state(), $path);
        }
        $this->assertSame([], array_filter($sink->get_events(), fn ($e) => $e->component === 'local_coursectrl'));

        // The preview of the same payload announces no change.
        if (!array_key_exists('expected', $payload)) {
            try {
                $preview = (new preview_manager())->build((int) $this->course->id, 'shift_dates', $payload, $cmids);
                $this->assertSame([], $preview['changes']);
                $this->assertNotEmpty($preview['errors']);
            } catch (\moodle_exception $e) {
                $this->assertContains($e->errorcode, ['invalid_targets', 'invalidcmid']);
            }
        }
    }

    /**
     * Malformed or ambiguous JSON is refused by both web services instead of being read as empty.
     */
    public function test_web_services_refuse_malformed_json(): void {
        $before = $this->state();
        foreach (['', '{', '"x"', '5', '{"delta":86400,"delta":0}'] as $json) {
            foreach ([execute_bulk_action::class, preview_bulk_action::class] as $service) {
                try {
                    $service::execute((int) $this->course->id, 'shift_dates', $json, [$this->assign]);
                    $this->fail($service . ' accepted ' . $json);
                } catch (\moodle_exception $e) {
                    $this->assertSame('invalid_payload', $e->errorcode);
                }
            }
        }
        $this->assertEquals($before, $this->state());
    }

    /**
     * Repeated keys are found per object, also in escaped spelling, and not in string values.
     */
    public function test_strict_json(): void {
        $this->assertSame(['a' => 1, 'b' => ['a' => 2]], strict_json::decode_array('{"a":1,"b":{"a":2}}'));
        $this->assertSame([['a' => 1], ['a' => 2]], strict_json::decode_array('[{"a":1},{"a":2}]'));
        $this->assertSame(['a' => '"a":1,"a":2}'], strict_json::decode_array('{"a":"\\"a\\":1,\\"a\\":2}"}'));
        $this->assertSame(['0' => 1, 'x' => ['0' => 2]], strict_json::decode_array('{"0":1,"x":{"0":2}}'));
        $this->assertNull(strict_json::decode_array('{"a":1,"a":1}'));
        $this->assertNull(strict_json::decode_array('{"x":[{"a":1, "\\u0061" : 2}]}'));
        $this->assertNull(strict_json::decode_array('null'));
        $this->assertNull(strict_json::decode_array('[1'));
    }

    /**
     * Shifting whole activities: the preview names every date the execution writes, including
     * completionexpected and availability dates.
     */
    public function test_preview_of_activities_lists_course_module_dates(): void {
        $cmids = [$this->assign, $this->second, $this->page, $this->label];
        $payload = ['delta' => 2 * DAYSECS];
        $preview = (new preview_manager())->build((int) $this->course->id, 'shift_dates', $payload, $cmids);
        $planned = self::values($preview, 'new');
        $this->assertSame(['completionexpected', 'availability_from_0'], array_keys($planned[$this->label]));
        $this->assertArrayHasKey('completionexpected', $planned[$this->assign]);
        $everything = $this->state();

        $batchid = (new batch_manager())->execute(
            (int) $this->course->id,
            'shift_dates',
            $preview['payload'] + ['expected' => self::values($preview, 'old')],
            $cmids,
            2
        );

        $this->assertEquals($planned, $this->current($planned));
        // And nothing else: moving the written values back yields the state before.
        $restored = (new \local_coursectrl\manager\rollback_manager())->rollback_batch((int) $this->course->id, $batchid, 2);
        $this->assertTrue($restored['success']);
        $after = $this->state();
        $strip = fn ($rows) => array_map(fn ($row) => array_diff_key((array) $row, ['timemodified' => 1]), $rows);
        $this->assertEquals($strip($everything['assign']), $strip($after['assign']));
        $this->assertEquals($everything['cm'], $after['cm']);
    }

    /**
     * Changes made after the preview, on one of two activities.
     *
     * @return array
     */
    public static function change_after_preview_provider(): array {
        return [
            'previewed date moved' => ['assign', 'duedate', self::BASE + 8 * DAYSECS],
            'previewed date removed' => ['assign', 'duedate', 0],
            'further date added' => ['assign', 'cutoffdate', self::BASE + 9 * DAYSECS],
            'completionexpected moved' => ['course_modules', 'completionexpected', self::BASE + 6 * DAYSECS],
            'completionexpected removed' => ['course_modules', 'completionexpected', 0],
        ];
    }

    /**
     * One outdated value refuses the confirmed preview as a whole, also for the unchanged activity.
     *
     * @dataProvider change_after_preview_provider
     * @param string $table Changed table.
     * @param string $field Changed field.
     * @param int $value New value.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('change_after_preview_provider')]
    public function test_change_after_preview_refuses_all_activities(string $table, string $field, int $value): void {
        global $DB;
        $cmids = [$this->second, $this->assign];
        $preview = (new preview_manager())->build((int) $this->course->id, 'shift_dates', ['delta' => DAYSECS], $cmids);
        $this->assertCount(2, $preview['changes']);
        $id = $table === 'assign' ? get_coursemodule_from_id('assign', $this->assign)->instance : $this->assign;
        $DB->set_field($table, $field, $value, ['id' => $id]);
        $before = $this->state();
        $sink = $this->redirectEvents();
        try {
            (new batch_manager())->execute(
                (int) $this->course->id,
                'shift_dates',
                $preview['payload'] + ['expected' => self::values($preview, 'old')],
                $cmids,
                2
            );
            $this->fail('outdated preview executed');
        } catch (\moodle_exception $e) {
            $this->assertSame('stale_preview', $e->errorcode);
        }
        $this->assertEquals($before, $this->state());
        $this->assertSame([], $sink->get_events());
    }

    /**
     * Defined partial result: an activity whose resulting dates would be invalid stays completely
     * unchanged (also its course-module dates) and is reported; the others are shifted.
     */
    public function test_invalid_result_keeps_the_whole_activity(): void {
        global $DB;
        $targets = [
            self::target($this->assign, 'allowsubmissionsfromdate'),
            self::target($this->assign, 'completionexpected'),
            self::target($this->second, 'allowsubmissionsfromdate'),
            self::target($this->second, 'duedate'),
            self::target($this->label, 'completionexpected'),
        ];
        // Ten days forward: the first assignment would open after its due date.
        $payload = ['delta' => 10 * DAYSECS, 'targets' => $targets];
        $preview = (new preview_manager())->build((int) $this->course->id, 'shift_dates', $payload);
        $this->assertEqualsCanonicalizing([$this->second, $this->label], array_keys($preview['changes']));
        $this->assertSame([$this->assign], array_column($preview['errors'], 'cmid'));
        $first = $this->current([$this->assign => ['allowsubmissionsfromdate' => 0, 'completionexpected' => 0]]);
        $planned = self::values($preview, 'new');

        $batchid = (new batch_manager())->execute(
            (int) $this->course->id,
            'shift_dates',
            $payload + ['expected' => self::values($preview, 'old')],
            [],
            2
        );

        $this->assertSame($first, $this->current($first));
        $this->assertEquals($planned, $this->current($planned));
        $items = $DB->get_records('local_coursectrl_batch_item', ['batchid' => $batchid], 'id');
        $errors = array_filter($items, fn ($i) => $i->status === 'error');
        $this->assertSame([(string) $this->assign], array_values(array_map(fn ($i) => (string) $i->entityid, $errors)));
        $this->assertSame('date_order_violation', json_decode(reset($errors)->resultjson, true)['code']);
        $this->assertCount(3, $items);
        $this->assertSame('failed', $DB->get_field('local_coursectrl_batch', 'status', ['id' => $batchid]));

        // With only the invalid activity left nothing is executed at all.
        $before = $this->state();
        try {
            (new batch_manager())->execute(
                (int) $this->course->id,
                'shift_dates',
                ['delta' => 10 * DAYSECS, 'targets' => array_slice($targets, 0, 2)],
                [],
                2
            );
            $this->fail('invalid shift executed');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_nothing_executable', $e->errorcode);
        }
        $this->assertEquals($before, $this->state());
    }

    /**
     * Two field groups of one adapter in one request: both activities are refreshed in the calendar (#53).
     */
    public function test_calendar_refresh_covers_every_field_group(): void {
        global $DB;
        $targets = [self::target($this->assign, 'duedate'), self::target($this->second, 'duedate'),
            self::target($this->second, 'allowsubmissionsfromdate')];
        (new batch_manager())->execute((int) $this->course->id, 'shift_dates', ['delta' => DAYSECS, 'targets' => $targets], [], 2);
        foreach ([$this->assign, $this->second] as $cmid) {
            $instance = get_coursemodule_from_id('assign', $cmid)->instance;
            $this->assertEquals(self::BASE + 8 * DAYSECS, $DB->get_field('event', 'timestart', ['modulename' => 'assign',
                'instance' => $instance, 'eventtype' => 'due']), "cmid $cmid");
        }
    }

    /**
     * The same request sent twice is carried out once and answers with the same batch; a changed
     * request with the same page key, another user and a request without key are new requests (#50).
     */
    public function test_repeated_request_returns_the_first_batch(): void {
        $courseid = (int) $this->course->id;
        $teacher = (int) $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher')->id;
        $payload = ['delta' => DAYSECS, 'requestkey' => 'Zq3bT8wLk2Xn5Rv7'];
        $run = fn (array $payload, int $userid = 2) => (new batch_manager())
            ->execute($courseid, 'shift_dates', $payload, [$this->second], $userid);
        $first = $run($payload);
        $after = $this->state();
        $sink = $this->redirectEvents();
        $this->assertSame($first, $run($payload));
        $this->assertSame([], $sink->get_events());
        $sink->close();
        $this->assertEquals($after, $this->state());

        $ids = [$first, $run(['delta' => 2 * DAYSECS] + $payload), $run($payload, $teacher), $run(['delta' => DAYSECS]),
            $run(['delta' => DAYSECS])];
        $this->assertCount(5, array_unique($ids));

        // Removing dates uses the same rule.
        $unset = ['fields' => ['duedate'], 'requestkey' => 'Zq3bT8wLk2Xn5Rv7'];
        $manager = new batch_manager();
        $removed = $manager->execute($courseid, 'unset_dates', $unset, [$this->second], 2);
        $this->assertSame($removed, $manager->execute($courseid, 'unset_dates', $unset, [$this->second], 2));

        foreach (['', 'short', 'Zq3bT8wLk2Xn5Rv7 ', ['x'], null] as $bad) {
            try {
                $run(['delta' => DAYSECS, 'requestkey' => $bad]);
                $this->fail('request key accepted');
            } catch (\moodle_exception $e) {
                $this->assertSame('invalid_payload', $e->errorcode);
            }
        }
    }

    /**
     * A confirmed preview cannot be executed twice, even without a request key.
     */
    public function test_confirmed_preview_is_used_up_by_its_execution(): void {
        $preview = (new preview_manager())->build((int) $this->course->id, 'shift_dates', ['delta' => DAYSECS], [$this->second]);
        $payload = $preview['payload'] + ['expected' => self::values($preview, 'old')];
        (new batch_manager())->execute((int) $this->course->id, 'shift_dates', $payload, [$this->second], 2);
        $before = $this->state();
        try {
            (new batch_manager())->execute((int) $this->course->id, 'shift_dates', $payload, [$this->second], 2);
            $this->fail('preview executed twice');
        } catch (\moodle_exception $e) {
            $this->assertSame('stale_preview', $e->errorcode);
        }
        $this->assertEquals($before, $this->state());
    }

    /**
     * Fixed seeds: whatever subset of targets, delta and mode, the database afterwards equals the
     * preview for every named date and is unchanged for all others.
     */
    public function test_random_targets_write_exactly_the_preview(): void {
        $fields = [];
        foreach (
            [[$this->assign, ['allowsubmissionsfromdate', 'duedate', 'completionexpected', 'availability_from_0']],
            [$this->second, ['allowsubmissionsfromdate', 'duedate']],
            [$this->page, ['completionexpected', 'availability_from_0']],
            [$this->label, ['completionexpected', 'availability_from_0']]] as [$cmid, $names]
        ) {
            foreach ($names as $name) {
                $fields[] = [$cmid, $name];
            }
        }
        $all = [];
        foreach ($fields as [$cmid, $name]) {
            $all[$cmid][$name] = 0;
        }
        mt_srand(20261222);
        $executed = 0;
        for ($round = 0; $round < 25; $round++) {
            $chosen = array_values(array_filter($fields, fn () => mt_rand(0, 1) === 1)) ?: [$fields[0]];
            $payload = ['delta' => mt_rand(-60, 60) * 5 * HOURSECS, 'timezone' => 'Europe/Berlin',
                'shiftmode' => mt_rand(0, 1) ? 'calendar' : 'seconds',
                'targets' => array_map(fn ($f) => self::target($f[0], $f[1]), $chosen)];
            $before = $this->current($all);
            $preview = (new preview_manager())->build((int) $this->course->id, 'shift_dates', $payload);
            $planned = self::values($preview, 'new');
            try {
                (new batch_manager())->execute(
                    (int) $this->course->id,
                    'shift_dates',
                    $preview['payload'] + ['expected' => self::values($preview, 'old')],
                    [],
                    2
                );
                $executed++;
            } catch (\moodle_exception $e) {
                $this->assertSame([], $planned, "round $round: " . $e->getMessage());
            }
            $this->assertEquals(array_replace_recursive($before, $planned), $this->current($all), "round $round");
        }
        $this->assertGreaterThan(15, $executed);
    }

    /** @var int Course module the simulated foreign process changes. */
    private static int $foreigncmid = 0;

    /**
     * Another process changes a date after planning, right before the write.
     *
     * @return void
     */
    public static function change_date_elsewhere(): void {
        global $DB;
        $DB->set_field('course_modules', 'completionexpected', self::BASE + 99 * DAYSECS, ['id' => self::$foreigncmid]);
    }

    /**
     * A change between planning and writing is not overwritten and undoes the whole batch (#42).
     */
    public function test_change_between_plan_and_write_is_not_overwritten(): void {
        // The rollback under test must be a real one, not nested in the transaction of the test.
        $this->preventResetByRollback();
        $before = $this->current([$this->label => ['completionexpected' => 0]]);
        self::$foreigncmid = $this->page;
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => '\local_coursectrl\event\batch_created',
            'callback' => [self::class, 'change_date_elsewhere'],
            'internal' => true,
        ]]);
        try {
            (new batch_manager())->execute((int) $this->course->id, 'shift_dates', ['delta' => DAYSECS,
                'targets' => [self::target($this->label, 'completionexpected'),
                    self::target($this->page, 'completionexpected')]], [], 2);
            $this->fail('A concurrent change must refuse the request.');
        } catch (\moodle_exception $e) {
            $this->assertSame('stale_preview', $e->errorcode);
        }
        $this->assertSame($before, $this->current([$this->label => ['completionexpected' => 0]]));
    }
}
