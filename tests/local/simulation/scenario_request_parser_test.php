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

namespace local_coursectrl\local\simulation;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\scenario_request_parser::class)]
/**
 * Tests for the simulation request parser (issues #67, #69).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\simulation\scenario_request_parser
 */
final class scenario_request_parser_test extends \advanced_testcase {
    /**
     * Repeated per-activity keys are found; list keys and other parameters may repeat.
     */
    public function test_find_duplicates(): void {
        $this->assertSame([], scenario_request_parser::find_duplicates(''));
        $this->assertSame([], scenario_request_parser::find_duplicates(
            'courseid=2&groupids%5B%5D=3&groupids%5B%5D=4&sim_present%5B5%5D=1&sim_grade%5B5%5D=12'
        ));
        $this->assertSame(['sim_grade[5]'], scenario_request_parser::find_duplicates(
            'sim_grade%5B5%5D=80&sim_present%5B5%5D=1&sim_grade%5B5%5D='
        ));
        $this->assertSame(['sim_complete[]'], scenario_request_parser::find_duplicates('sim_complete%5B%5D=1'));
        $this->assertSame(['simdate'], scenario_request_parser::find_duplicates('simdate=2026-01-01&simdate=2026-02-01'));
        $this->assertSame(['scenario'], scenario_request_parser::find_duplicates('scenario=%7B%7D&scenario=%7B%7D'));
    }

    /**
     * The plain form: sim_present marks unchecked boxes as false, empty grade is null, zero stays.
     */
    public function test_payload_from_fields_plain_form(): void {
        $payload = scenario_request_parser::payload_from_fields([
            'sim_present' => [5 => 1, 6 => 1, 7 => 1],
            'sim_complete' => [5 => 1],
            'sim_passed' => [6 => 1],
            'sim_grade' => [5 => '', 6 => '0', 7 => '12,5'],
            'groupids' => [3, '4'],
        ], 1767225600);
        $this->assertSame(1767225600, $payload['timestamp']);
        $this->assertSame([3, 4], $payload['groupids']);
        $this->assertSame(['completed' => true, 'passed' => false, 'grade' => null], $payload['cms']['5']);
        $this->assertSame(['completed' => false, 'passed' => true, 'grade' => '0'], $payload['cms']['6']);
        $this->assertSame(['completed' => false, 'passed' => false, 'grade' => '12,5'], $payload['cms']['7']);
    }

    /**
     * Legacy completion integers are converted.
     */
    public function test_payload_from_fields_legacy_completions(): void {
        $payload = scenario_request_parser::payload_from_fields(['completions' => [5 => 2, 6 => 3, 7 => 1, 8 => 0]], 100);
        $this->assertTrue($payload['cms']['5']['passed']);
        $this->assertTrue($payload['cms']['6']['completed']);
        $this->assertFalse($payload['cms']['6']['passed']);
        $this->assertTrue($payload['cms']['7']['completed']);
        $this->assertFalse($payload['cms']['8']['completed']);
    }

    /**
     * The JavaScript JSON field: states are taken over, malformed data and oversize are rejected.
     */
    public function test_payload_from_json(): void {
        $ok = scenario_request_parser::payload_from_json(
            '{"version":1,"cms":{"5":{"completed":true,"passed":false,"grade":0},'
                . '"6":{"completed":false,"passed":false,"grade":null}}}',
            100,
            ['groupingids' => [9]]
        );
        $this->assertNull($ok['error']);
        $this->assertSame(0, $ok['payload']['cms']['5']['grade']);
        $this->assertNull($ok['payload']['cms']['6']['grade']);
        $this->assertSame([9], $ok['payload']['groupingids']);

        $this->assertSame('scenario_json', scenario_request_parser::payload_from_json('nope', 100, [])['error']);
        $this->assertSame('scenario_json', scenario_request_parser::payload_from_json('{"cms":{"5":3}}', 100, [])['error']);
        // A repeated key inside the JSON is as ambiguous as a repeated form field: refused, not guessed.
        foreach (
            ['{"cms":{"5":{"grade":1,"grade":2}}}', '{"cms":{"5":{"passed":true},"5":{"passed":false}}}',
            '{"cms":{},"cms":{"5":{"passed":true}}}', '{"cms":{"5":{"grade":1,"gr\\u0061de":2}}}'] as $ambiguous
        ) {
            $error = scenario_request_parser::payload_from_json($ambiguous, 100, [])['error'];
            $this->assertSame('scenario_json', $error, $ambiguous);
        }
        $big = str_repeat(' ', simulation_scenario::MAX_PAYLOAD_BYTES + 1);
        $this->assertSame('scenario_too_large', scenario_request_parser::payload_from_json($big, 100, [])['error']);
    }

    /**
     * Date and time are interpreted in the user's timezone, not the server timezone.
     */
    public function test_timestamp_uses_user_timezone(): void {
        $this->resetAfterTest();
        $this->setTimezone('Europe/Berlin', 'UTC');
        $user = $this->getDataGenerator()->create_user(['timezone' => 'America/New_York']);
        $this->setUser($user);
        $ts = scenario_request_parser::timestamp_from_fields('2026-07-01', '09:30');
        $this->assertSame((new \DateTime('2026-07-01 09:30', new \DateTimeZone('America/New_York')))->getTimestamp(), $ts);
        $this->assertSame('09:30', userdate($ts, '%H:%M', 99, false, false));

        $this->assertNull(scenario_request_parser::timestamp_from_fields('2026-02-30', '10:00'));
        $this->assertNull(scenario_request_parser::timestamp_from_fields('01.07.2026', '10:00'));
        $this->assertNull(scenario_request_parser::timestamp_from_fields('2026-07-01', '25:00'));
        $this->assertNotNull(scenario_request_parser::timestamp_from_fields('2026-07-01', ''));
    }
}
