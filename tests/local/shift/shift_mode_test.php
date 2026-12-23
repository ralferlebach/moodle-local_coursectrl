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
 * Shift mode and time zone: defaults, pinning, daylight saving dates and stored epochs (#44).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

use local_coursectrl\local\text\text_datetime_parser;
use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\preview_manager;

#[\PHPUnit\Framework\Attributes\CoversClass(shift_plan::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\preview_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\external\preview_bulk_action::class)]
/**
 * Tests for the two time semantics of a date shift.
 *
 * @covers \local_coursectrl\local\shift\shift_plan
 * @covers \local_coursectrl\manager\batch_manager
 * @covers \local_coursectrl\manager\preview_manager
 * @covers \local_coursectrl\external\preview_bulk_action
 */
final class shift_mode_test extends \advanced_testcase {
    /**
     * Local wall-clock time of a timestamp.
     *
     * @param int $ts Timestamp.
     * @param string $zone Time zone.
     * @return string
     */
    private static function local(int $ts, string $zone): string {
        return (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i');
    }

    /**
     * Timestamp of a local wall-clock time.
     *
     * @param string $local Local time.
     * @param string $zone Time zone.
     * @return int
     */
    private static function ts(string $local, string $zone): int {
        return (new \DateTimeImmutable($local, new \DateTimeZone($zone)))->getTimestamp();
    }

    /**
     * One day forward over the 2026 clock changes, in both modes and three zones.
     *
     * @dataProvider dst_provider
     * @param string $zone Time zone.
     * @param string $start Local start time.
     * @param int $delta Delta in seconds.
     * @param string $calendar Expected local time in calendar mode.
     * @param string $seconds Expected local time in elapsed-time mode.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('dst_provider')]
    public function test_modes_across_clock_changes(
        string $zone,
        string $start,
        int $delta,
        string $calendar,
        string $seconds
    ): void {
        $old = self::ts($start, $zone);
        $cal = shift_plan::from_delta($delta, shift_plan::MODE_CALENDAR, $zone);
        $sec = shift_plan::from_delta($delta, shift_plan::MODE_SECONDS, $zone);
        $this->assertSame($calendar, self::local($cal->shift($old), $zone));
        $this->assertSame($seconds, self::local($sec->shift($old), $zone));
        // Elapsed time is exactly the delta, whatever the zone.
        $this->assertSame($old + $delta, $sec->shift($old));
    }

    /**
     * Clock-change dates: Europe/Berlin 29.03. and 25.10.2026, America/New_York 08.03. and
     * 01.11.2026, Asia/Tokyo without daylight saving.
     *
     * @return array
     */
    public static function dst_provider(): array {
        return [
            'Berlin spring forward' => ['Europe/Berlin', '2026-03-28 09:00', DAYSECS, '2026-03-29 09:00', '2026-03-29 10:00'],
            'Berlin spring back' => ['Europe/Berlin', '2026-03-29 09:00', -DAYSECS, '2026-03-28 09:00', '2026-03-28 08:00'],
            'Berlin autumn forward' => ['Europe/Berlin', '2026-10-24 09:00', DAYSECS, '2026-10-25 09:00', '2026-10-25 08:00'],
            'Berlin autumn back' => ['Europe/Berlin', '2026-10-25 09:00', -DAYSECS, '2026-10-24 09:00', '2026-10-24 10:00'],
            'Berlin week with hours' => ['Europe/Berlin', '2026-03-27 09:00', 7 * DAYSECS + 2 * HOURSECS,
                '2026-04-03 11:00', '2026-04-03 12:00'],
            'New York spring' => ['America/New_York', '2026-03-07 09:00', DAYSECS, '2026-03-08 09:00', '2026-03-08 10:00'],
            'New York autumn' => ['America/New_York', '2026-10-31 09:00', DAYSECS, '2026-11-01 09:00', '2026-11-01 08:00'],
            'New York on the Berlin date' => ['America/New_York', '2026-03-28 09:00', DAYSECS, '2026-03-29 09:00',
                '2026-03-29 09:00'],
            'Tokyo on the Berlin date' => ['Asia/Tokyo', '2026-03-28 09:00', DAYSECS, '2026-03-29 09:00', '2026-03-29 09:00'],
            'Tokyo autumn' => ['Asia/Tokyo', '2026-10-24 09:00', DAYSECS, '2026-10-25 09:00', '2026-10-25 09:00'],
        ];
    }

    /**
     * Calendar mode applies the entered days first, then hours and minutes as elapsed time (E9).
     *
     * @dataProvider mixed_provider
     * @param string $start Local start time in Berlin.
     * @param int $days Calendar days.
     * @param int $rest Remaining seconds.
     * @param string $expected Expected local time.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mixed_provider')]
    public function test_mixed_days_and_hours_across_clock_changes(
        string $start,
        int $days,
        int $rest,
        string $expected
    ): void {
        $zone = 'Europe/Berlin';
        $old = self::ts($start, $zone);
        $payload = ['delta' => $days * DAYSECS + $rest, 'shiftmode' => 'calendar', 'timezone' => $zone, 'calendardays' => $days];
        $plan = shift_plan::for_request($payload);
        $this->assertSame($expected, self::local($plan->shift($old), $zone));
        // The adapters rebuild the plan from the pinned payload and get the same result.
        $pinned = $plan->pin_payload([]);
        $this->assertSame($days, $pinned['calendardays']);
        $again = shift_plan::from_payload($pinned, ['duedate']);
        $this->assertSame($plan->shift($old), $again['plan']->shift($old));
    }

    /**
     * Mixed deltas. The clock moves at 02:00 on 29.03.2026 and at 03:00 on 25.10.2026.
     *
     * @return array
     */
    public static function mixed_provider(): array {
        return [
            'spring: +1 day -1 hour' => ['2026-03-28 09:00', 1, -HOURSECS, '2026-03-29 08:00'],
            'spring: +23 hours' => ['2026-03-28 09:00', 0, 23 * HOURSECS, '2026-03-29 09:00'],
            'autumn: +1 day -1 hour' => ['2026-10-24 09:00', 1, -HOURSECS, '2026-10-25 08:00'],
            'autumn: +23 hours' => ['2026-10-24 09:00', 0, 23 * HOURSECS, '2026-10-25 07:00'],
            'spring back: -1 day +1 hour' => ['2026-03-29 09:00', -1, HOURSECS, '2026-03-28 10:00'],
            'spring: +1 day +30 hours' => ['2026-03-27 09:00', 1, 30 * HOURSECS, '2026-03-29 16:00'],
            'spring: +1 day -24 hours' => ['2026-03-28 09:00', 1, -DAYSECS, '2026-03-28 08:00'],
        ];
    }

    /**
     * Calendar days are validated like the delta and mean nothing for elapsed time; stored batches
     * and requests without them use the whole days of the delta, as before.
     */
    public function test_calendar_days_are_validated_and_optional(): void {
        foreach (['1e1', 1.5, '1 ', null, 4000, []] as $bad) {
            $payload = ['delta' => DAYSECS, 'shiftmode' => 'calendar', 'calendardays' => $bad];
            $this->assertSame('invalid_delta', shift_plan::from_payload($payload, [])['errors'][0]['code']);
            try {
                shift_plan::for_request($payload);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\moodle_exception $e) {
                $this->assertSame('invalid_delta', $e->errorcode);
            }
        }
        $elapsed = shift_plan::for_request(['delta' => DAYSECS, 'shiftmode' => 'seconds', 'calendardays' => 7]);
        $this->assertSame(self::ts('2026-03-28 09:00', 'UTC') + DAYSECS, $elapsed->shift(self::ts('2026-03-28 09:00', 'UTC')));
        $this->assertArrayNotHasKey('calendardays', $elapsed->pin_payload(['calendardays' => 7]));
        $old = shift_plan::for_request(['delta' => 2 * DAYSECS + HOURSECS, 'shiftmode' => 'calendar', 'timezone' => 'UTC']);
        $this->assertSame(2, $old->pin_payload([])['calendardays']);
    }

    /**
     * A wall-clock time that does not exist moves forward by the gap and is flagged; an ambiguous
     * one resolves to its first occurrence (summer time), as PHP DateTime does.
     */
    public function test_gap_and_ambiguous_wall_clock(): void {
        $plan = shift_plan::from_delta(DAYSECS, shift_plan::MODE_CALENDAR, 'Europe/Berlin');
        $gap = self::ts('2026-03-28 02:30', 'Europe/Berlin');
        $this->assertSame('2026-03-29 03:30', self::local($plan->shift($gap), 'Europe/Berlin'));
        $this->assertTrue($plan->hits_dst_gap($gap));
        $this->assertFalse($plan->hits_dst_gap(self::ts('2026-03-28 09:00', 'Europe/Berlin')));

        $ambiguous = $plan->shift(self::ts('2026-10-24 02:30', 'Europe/Berlin'));
        $this->assertSame('2026-10-25T02:30:00+02:00', (new \DateTimeImmutable('@' . $ambiguous))
            ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('c'));
        $this->assertFalse($plan->hits_dst_gap(self::ts('2026-10-24 02:30', 'Europe/Berlin')));

        $elapsed = shift_plan::from_delta(DAYSECS, shift_plan::MODE_SECONDS, 'Europe/Berlin');
        $this->assertFalse($elapsed->hits_dst_gap($gap));
    }

    /**
     * Without an explicit mode the shift keeps the semantics of earlier releases (elapsed time, E9).
     */
    public function test_default_mode_is_elapsed_time(): void {
        $this->assertSame(shift_plan::MODE_SECONDS, shift_plan::DEFAULT_MODE);
        $plan = shift_plan::for_request(['delta' => DAYSECS, 'timezone' => 'Europe/Berlin']);
        $this->assertSame(shift_plan::MODE_SECONDS, $plan->get_mode());
        $old = self::ts('2026-03-28 09:00', 'Europe/Berlin');
        $this->assertSame($old + DAYSECS, $plan->shift($old));
        $this->assertSame(shift_plan::MODE_SECONDS, shift_plan::from_payload(['delta' => DAYSECS], ['x'])['plan']->get_mode());
    }

    /**
     * Pinning writes delta, mode and zone; invalid modes and zones are refused.
     */
    public function test_for_request_and_pin_payload(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('forcetimezone', 'Asia/Tokyo');
        $plan = shift_plan::for_request(['delta' => '86400', 'shiftmode' => 'calendar']);
        $this->assertSame('Asia/Tokyo', $plan->get_timezone_name());
        $this->assertSame(
            ['delta' => 86400, 'shiftmode' => 'calendar', 'timezone' => 'Asia/Tokyo', 'calendardays' => 1],
            $plan->pin_payload(['delta' => '86400'])
        );

        foreach (
            [
            [['delta' => DAYSECS, 'shiftmode' => 'weeks'], 'invalid_shiftmode'],
            [['delta' => DAYSECS, 'shiftmode' => ['calendar']], 'invalid_shiftmode'],
            [['delta' => DAYSECS, 'timezone' => 'Mars/Olympus'], 'invalid_timezone'],
            [['delta' => DAYSECS, 'timezone' => ''], 'invalid_timezone'],
            [['delta' => '1e2'], 'invalid_delta'],
            ] as [$payload, $code]
        ) {
            try {
                shift_plan::for_request($payload);
                $this->fail('Accepted ' . json_encode($payload));
            } catch (\moodle_exception $e) {
                $this->assertSame($code, $e->errorcode);
            }
        }
    }

    /**
     * Preview and execution use the same mode and zone; the stored epoch equals the previewed one,
     * the batch records both, and the calendar event follows the module date (#44 B1.2, B1.4).
     */
    public function test_preview_and_execution_share_mode_zone_and_epoch(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $USER->timezone = 'Europe/Berlin';
        $due = self::ts('2026-03-28 09:00', 'Europe/Berlin');
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'allowsubmissionsfromdate' => 0, 'duedate' => $due, 'cutoffdate' => 0, 'gradingduedate' => 0]);
        $cmid = (int) $assign->cmid;

        $preview = (new preview_manager())->build(
            (int) $course->id,
            'shift_dates',
            ['delta' => DAYSECS, 'shiftmode' => 'calendar'],
            [$cmid]
        );
        $this->assertSame('calendar', $preview['payload']['shiftmode']);
        $this->assertSame('Europe/Berlin', $preview['payload']['timezone']);
        $previewednew = null;
        foreach ($preview['changes'] as $change) {
            $fields = $change->get_fields();
            $previewednew = $fields['duedate']['new'] ?? $previewednew;
        }
        $this->assertSame('2026-03-29 09:00', self::local((int) $previewednew, 'Europe/Berlin'));

        // The user changes the profile zone between preview and execution: the pinned plan wins.
        $USER->timezone = 'America/New_York';
        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            $preview['payload'],
            [$cmid],
            (int) $USER->id
        );

        $stored = (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]);
        $this->assertSame((int) $previewednew, $stored);
        $this->assertSame($due + DAYSECS - HOURSECS, $stored);

        $payload = json_decode($DB->get_field('local_coursectrl_batch', 'payloadjson', ['id' => $batchid]), true);
        $this->assertSame('calendar', $payload['shiftmode']);
        $this->assertSame('Europe/Berlin', $payload['timezone']);

        $event = $DB->get_record('event', ['modulename' => 'assign', 'instance' => $assign->id, 'eventtype' => 'due']);
        $this->assertNotFalse($event);
        $this->assertSame($stored, (int) $event->timestart);
    }

    /**
     * Without a mode the execution keeps elapsed time, stores it and records it in the batch.
     */
    public function test_execution_without_mode_uses_elapsed_time(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $USER->timezone = 'Europe/Berlin';
        $due = self::ts('2026-10-24 09:00', 'Europe/Berlin');
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'allowsubmissionsfromdate' => 0, 'duedate' => $due, 'cutoffdate' => 0, 'gradingduedate' => 0]);

        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => DAYSECS],
            [(int) $assign->cmid],
            (int) $USER->id
        );

        $stored = (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]);
        $this->assertSame($due + DAYSECS, $stored);
        $this->assertSame('2026-10-25 08:00', self::local($stored, 'Europe/Berlin'));
        $payload = json_decode($DB->get_field('local_coursectrl_batch', 'payloadjson', ['id' => $batchid]), true);
        $this->assertSame('seconds', $payload['shiftmode']);
    }

    /**
     * The preview web service returns the pinned payload and formats dates in the plan's zone,
     * with the clock-change note on a non-existent wall-clock time.
     */
    public function test_preview_service_returns_pinned_plan_and_formatted_dates(): void {
        global $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $USER->timezone = 'Europe/Berlin';
        $due = self::ts('2026-03-28 02:30', 'Europe/Berlin');
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'allowsubmissionsfromdate' => 0, 'duedate' => $due, 'cutoffdate' => 0, 'gradingduedate' => 0]);

        $result = \local_coursectrl\external\preview_bulk_action::execute(
            (int) $course->id,
            'shift_dates',
            json_encode(['delta' => DAYSECS, 'shiftmode' => 'calendar']),
            [(int) $assign->cmid]
        );
        $result = \core_external\external_api::clean_returnvalue(
            \local_coursectrl\external\preview_bulk_action::execute_returns(),
            $result
        );
        $pinned = json_decode($result['payloadjson'], true);
        $this->assertSame(
            ['calendar', 'Europe/Berlin', DAYSECS],
            [$pinned['shiftmode'], $pinned['timezone'], $pinned['delta']]
        );
        $fields = json_decode($result['changes'][0]['fieldsjson'], true);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $this->assertSame(
            userdate(self::ts('2026-03-29 03:30', 'Europe/Berlin'), $format, 'Europe/Berlin'),
            $fields['duedate']['newformatted']
        );
        $this->assertTrue($fields['duedate']['dstgap']);
    }

    /**
     * Texts are shifted as written wall-clock values, independent of the mode and of daylight saving.
     */
    public function test_text_dates_shift_as_wall_clock(): void {
        $parser = new text_datetime_parser();
        $this->assertSame('2026-03-29T09:00', $parser->shift_iso('2026-03-28T09:00', DAYSECS));
        $this->assertSame('2026-10-25T09:00', $parser->shift_iso('2026-10-24T09:00', DAYSECS));
        $this->assertSame('2026-04-04', $parser->shift_iso('2026-03-28', 7 * DAYSECS));
        $this->assertSame('2026-03-28T09:00', $parser->shift_iso('2026-03-29T09:00', -DAYSECS));
    }
}
