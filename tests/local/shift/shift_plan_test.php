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
 * Tests for the shift plan: strict delta, calendar days, range and order.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\shift\shift_plan::class)]
/**
 * Unit tests for shift_plan.
 *
 * @covers \local_coursectrl\local\shift\shift_plan
 */
final class shift_plan_test extends \advanced_testcase {
    /**
     * Only integer seconds within ten years are accepted.
     *
     * @dataProvider delta_provider
     * @param mixed    $raw      Raw delta.
     * @param int|null $expected Parsed delta or null.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('delta_provider')]
    public function test_parse_delta($raw, ?int $expected): void {
        $this->assertSame($expected, shift_plan::parse_delta($raw));
    }

    /**
     * Raw deltas and their parsed values.
     *
     * @return array
     */
    public static function delta_provider(): array {
        return [
            'zero' => [0, 0],
            'one day' => [86400, 86400],
            'negative' => [-604800, -604800],
            'numeric string' => ['86400', 86400],
            'signed string' => ['-3600', -3600],
            'max' => [shift_plan::MAX_DELTA, shift_plan::MAX_DELTA],
            'min' => [-shift_plan::MAX_DELTA, -shift_plan::MAX_DELTA],
            'above max' => [shift_plan::MAX_DELTA + 1, null],
            'below min' => [-shift_plan::MAX_DELTA - 1, null],
            'exponent string' => ['1e200', null],
            'exponent small' => ['1e3', null],
            'float' => [0.5, null],
            'float string' => ['0.5', null],
            'whole float' => [86400.0, null],
            'bool' => [true, null],
            'null' => [null, null],
            'empty string' => ['', null],
            'text' => ['abc', null],
            'hex' => ['0x10', null],
            'array' => [[1], null],
            'int overflow string' => ['99999999999999999999', null],
            'plus sign' => ['+3600', null],
            'leading space' => [' 3600', null],
            'trailing space' => ['3600 ', null],
            'trailing newline' => ["3600\n", null],
            'leading zero' => ['03600', null],
            'minus zero' => ['-0', 0],
            'lone minus' => ['-', null],
            'unicode digit' => ['３６００', null],
        ];
    }

    /**
     * Payload validation: missing delta, empty or unknown fields, malformed expected values.
     */
    public function test_from_payload_rejects_invalid_payloads(): void {
        $shiftable = ['duedate', 'cutoffdate'];
        $this->assertSame('invalid_delta', shift_plan::from_payload([], $shiftable)['errors'][0]['code']);
        $this->assertSame('invalid_delta', shift_plan::from_payload(['delta' => '1e200'], $shiftable)['errors'][0]['code']);
        $this->assertSame(
            'invalid_fields',
            shift_plan::from_payload(['delta' => 1, 'fields' => []], $shiftable)['errors'][0]['code']
        );
        $this->assertSame(
            'unknown_field',
            shift_plan::from_payload(['delta' => 1, 'fields' => ['timeopen']], $shiftable)['errors'][0]['code']
        );
        $this->assertSame(
            'invalid_expected',
            shift_plan::from_payload(['delta' => 1, 'expected' => [5 => ['duedate' => 'soon']]], $shiftable)['errors'][0]['code']
        );
        $this->assertSame(
            'invalid_shiftmode',
            shift_plan::from_payload(['delta' => 1, 'shiftmode' => 'lunar'], $shiftable)['errors'][0]['code']
        );
        $this->assertSame(
            'invalid_timezone',
            shift_plan::from_payload(['delta' => 1, 'timezone' => 'Mars/Olympus'], $shiftable)['errors'][0]['code']
        );

        $ok = shift_plan::from_payload(['delta' => '86400', 'fields' => ['duedate', 'duedate'],
            'expected' => ['7' => ['duedate' => '100']]], $shiftable);
        $this->assertTrue($ok['valid']);
        $this->assertSame(['duedate'], $ok['plan']->get_fields());
        $this->assertTrue($ok['plan']->includes_field('duedate'));
        $this->assertFalse($ok['plan']->includes_field('cutoffdate'));
        $this->assertSame(['duedate' => 100], $ok['plan']->get_expected(7));
    }

    /**
     * Whole days keep the local wall-clock time across a daylight saving change (#44).
     */
    public function test_calendar_days_keep_local_time_across_dst(): void {
        $tz = new \DateTimeZone('Europe/Berlin');
        $before = (new \DateTimeImmutable('2026-03-27 09:00', $tz))->getTimestamp();
        $calendar = ['shiftmode' => 'calendar', 'timezone' => 'Europe/Berlin'];
        $plan = shift_plan::from_payload(['delta' => 7 * DAYSECS] + $calendar, ['x'])['plan'];
        $after = (new \DateTimeImmutable('@' . $plan->shift($before)))->setTimezone($tz);
        $this->assertSame('2026-04-03 09:00', $after->format('Y-m-d H:i'));
        $this->assertSame(7 * DAYSECS - HOURSECS, $plan->shift($before) - $before);

        // Backwards over the autumn change.
        $oct = (new \DateTimeImmutable('2026-10-30 23:30', $tz))->getTimestamp();
        $back = shift_plan::from_payload(['delta' => -7 * DAYSECS] + $calendar, ['x'])['plan'];
        $this->assertSame(
            '2026-10-23 23:30',
            (new \DateTimeImmutable('@' . $back->shift($oct)))->setTimezone($tz)->format('Y-m-d H:i')
        );

        // Days plus a remainder: days in the calendar, the remainder in seconds.
        $mixed = shift_plan::from_payload(['delta' => DAYSECS + 2 * HOURSECS, 'shiftmode' => 'calendar',
            'timezone' => 'Europe/Berlin'], ['x'])['plan'];
        $this->assertSame(
            '2026-03-29 11:00',
            (new \DateTimeImmutable('@' . $mixed->shift(
                (new \DateTimeImmutable('2026-03-28 09:00', $tz))->getTimestamp()
            )))->setTimezone($tz)->format('Y-m-d H:i')
        );
    }

    /**
     * Seconds mode, zero delta and unset dates.
     */
    public function test_seconds_mode_and_unset_dates(): void {
        $tz = new \DateTimeZone('Europe/Berlin');
        $before = (new \DateTimeImmutable('2026-03-27 09:00', $tz))->getTimestamp();
        $plan = shift_plan::from_payload(['delta' => 7 * DAYSECS, 'shiftmode' => 'seconds',
            'timezone' => 'Europe/Berlin'], ['x'])['plan'];
        $this->assertSame($before + 7 * DAYSECS, $plan->shift($before));
        $this->assertSame(0, $plan->shift(0));
        $zero = shift_plan::from_payload(['delta' => 0], ['x'])['plan'];
        $this->assertSame($before, $zero->shift($before));
    }

    /**
     * Range and order checks.
     */
    public function test_check_values(): void {
        $order = [['timeopen', 'timeclose']];
        $this->assertNull(shift_plan::check_values(
            ['timeopen' => 100000, 'timeclose' => 200000],
            ['timeopen' => 150000, 'timeclose' => 200000],
            $order
        ));
        $this->assertSame('date_order_violation', shift_plan::check_values(
            ['timeopen' => 100000, 'timeclose' => 200000],
            ['timeopen' => 300000, 'timeclose' => 200000],
            $order
        )['code']);
        // A pre-existing inversion is not blocked here.
        $this->assertNull(shift_plan::check_values(
            ['timeopen' => 300000, 'timeclose' => 200000],
            ['timeopen' => 400000, 'timeclose' => 200000],
            $order
        ));
        // Unset partner date: no order constraint.
        $this->assertNull(shift_plan::check_values(
            ['timeopen' => 100000, 'timeclose' => 0],
            ['timeopen' => 900000, 'timeclose' => 0],
            $order
        ));
        $this->assertSame('date_out_of_range', shift_plan::check_values(
            ['timeopen' => 100000],
            ['timeopen' => -5],
            []
        )['code']);
        $this->assertSame('date_out_of_range', shift_plan::check_values(
            ['timeopen' => 100000],
            ['timeopen' => shift_plan::MAX_TIMESTAMP + 1],
            []
        )['code']);
    }

    /**
     * from_delta refuses unvalidated deltas.
     */
    public function test_from_delta_requires_valid_delta(): void {
        $this->expectException(\coding_exception::class);
        shift_plan::from_delta(shift_plan::MAX_DELTA + 1);
    }

    /**
     * Raw day/hour/minute form fields are validated before conversion (#43).
     *
     * @dataProvider parts_provider
     * @param string $days Raw days.
     * @param string $hours Raw hours.
     * @param string $minutes Raw minutes.
     * @param int|null $expected Seconds or null.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parts_provider')]
    public function test_parse_delta_parts(string $days, string $hours, string $minutes, ?int $expected): void {
        $this->assertSame($expected, shift_plan::parse_delta_parts($days, $hours, $minutes));
    }

    /**
     * Raw form parts and their expected delta, shared with tests/js/delta_input.test.js.
     *
     * @return array
     */
    public static function parts_provider(): array {
        $file = __DIR__ . '/../../fixtures/delta_input_vectors.json';
        $vectors = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($vectors['cases'] as $index => $case) {
            $cases['vector ' . $index] = [$case['days'], $case['hours'], $case['minutes'], $case['seconds']];
        }
        $cases['beyond max'] = ['3651', '', '', null];
        return $cases;
    }
}
