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
 * Provider HTTP failures: 500, timeout, invalid JSON (Local #73, AK4/AK6).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\contract\abstract_calendar_provider::class)]
/**
 * abstract_calendar_provider::evaluate_response() and the request gate.
 *
 * @covers \local_coursectrl\local\contract\abstract_calendar_provider
 */
final class calendar_provider_response_test extends \advanced_testcase {
    /**
     * Failed answers.
     *
     * @return array
     */
    public static function failure_provider(): array {
        return [
            'HTTP 500' => ['{"error":"x"}', 0, 500, 'HTTP 500'],
            'timeout' => [false, 28, 0, 'cURL error 28'],
            'invalid JSON' => ['<html>oops</html>', 0, 200, 'invalid JSON'],
            'JSON scalar' => ['"text"', 0, 200, 'invalid JSON'],
        ];
    }

    /**
     * Failures give null and a debugging line without the query string.
     *
     * @dataProvider failure_provider
     * @param mixed $response Response body.
     * @param int $errno cURL error.
     * @param int $code HTTP code.
     * @param string $expected Expected part of the debugging message.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failure_provider')]
    public function test_failures_give_null($response, int $errno, int $code, string $expected): void {
        $url = 'https://openholidaysapi.org/PublicHolidays?countryIsoCode=DE&apikey=secret-key';

        $this->assertNull(abstract_calendar_provider::evaluate_response($response, $errno, $code, $url));

        $messages = $this->getDebuggingMessages();
        $this->resetDebugging();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString($expected, $messages[0]->message);
        $this->assertStringContainsString('https://openholidaysapi.org/PublicHolidays', $messages[0]->message);
        $this->assertStringNotContainsString('secret-key', $messages[0]->message);
    }

    /**
     * A valid answer is decoded.
     */
    public function test_valid_answer(): void {
        $this->assertSame(
            [['date' => '2026-12-25']],
            abstract_calendar_provider::evaluate_response('[{"date":"2026-12-25"}]', 0, 200, 'https://x.test/a')
        );
    }

    /**
     * Page requests make no outbound HTTP call at all (AK6): the gate is closed by default.
     */
    public function test_no_http_in_page_requests(): void {
        $this->assertFalse(abstract_calendar_provider::is_http_allowed());
        $provider = new \coursectrlcal_nager\provider();
        set_config('calnager_countrycode', 'DE', 'local_coursectrl');
        $method = new \ReflectionMethod($provider, 'http_get');
        $this->resetAfterTest();
        $this->assertNull($method->invoke($provider, 'https://date.nager.at/api/v3/PublicHolidays/2026/DE'));
    }
}
