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
 * Tests for calendar_manager.
 *
 * Uses stub providers injected via reflection so no live API calls are made.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\local\contract\calendar_provider;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\calendar_manager::class)]
/**
 * Tests for calendar_manager.
 *
 * @covers \local_coursectrl\manager\calendar_manager
 */
final class calendar_manager_test extends \advanced_testcase {
    /**
     * Build a stub calendar_provider that returns pre-defined day info.
     *
     * @param array $dayinfo Map of Y-m-d → event arrays to return.
     * @return calendar_provider
     */
    private function stub_provider(array $dayinfo): calendar_provider {
        $stub = $this->createMock(calendar_provider::class);
        $stub->method('is_enabled')->willReturn(true);
        $stub->method('is_available')->willReturn(true);
        $stub->method('get_supported_categories')->willReturn(['public_holiday']);
        $stub->method('get_day_info')->willReturnCallback(
            function (int $year, int $month) use ($dayinfo) {
                $result = [];
                foreach ($dayinfo as $datekey => $events) {
                    $m = (int) date('n', strtotime($datekey));
                    $y = (int) date('Y', strtotime($datekey));
                    if ($y === $year && $m === $month) {
                        $result[$datekey] = $events;
                    }
                }
                return $result;
            }
        );
        return $stub;
    }

    /**
     * Inject stub providers into a calendar_manager via reflection.
     *
     * @param calendar_manager $manager   Manager instance.
     * @param calendar_provider[] $providers Stub providers to inject.
     */
    private function inject_providers(calendar_manager $manager, array $providers): void {
        $ref = new \ReflectionClass($manager);
        $provprop = $ref->getProperty('providers');
        $provprop->setAccessible(true);
        $provprop->setValue($manager, $providers);
        $discprop = $ref->getProperty('discovered');
        $discprop->setAccessible(true);
        $discprop->setValue($manager, true);
    }

    /**
     * get_holidays_for_range returns empty array when no providers are registered.
     */
    public function test_no_providers_returns_empty(): void {
        $this->resetAfterTest();
        $manager = new calendar_manager();
        $this->inject_providers($manager, []);
        $result = $manager->get_holidays_for_range(
            strtotime('2026-06-01'),
            strtotime('2026-06-30')
        );
        $this->assertEmpty($result);
    }

    /**
     * is_holiday returns true when the date is in the provider data.
     */
    public function test_is_holiday_returns_true_for_known_date(): void {
        $this->resetAfterTest();
        $provider = $this->stub_provider([
            '2026-06-15' => [['name' => 'Test Holiday', 'category' => 'public_holiday', 'source' => 'test']],
        ]);
        $manager = new calendar_manager();
        $this->inject_providers($manager, [$provider]);
        $this->assertTrue($manager->is_holiday(strtotime('2026-06-15')));
        $this->assertFalse($manager->is_holiday(strtotime('2026-06-16')));
    }

    /**
     * get_events_for_day returns the correct event list.
     */
    public function test_get_events_for_day_returns_events(): void {
        $this->resetAfterTest();
        $events = [['name' => 'Feiertag', 'category' => 'public_holiday', 'source' => 'test']];
        $provider = $this->stub_provider(['2026-10-03' => $events]);
        $manager = new calendar_manager();
        $this->inject_providers($manager, [$provider]);
        $result = $manager->get_events_for_day(strtotime('2026-10-03'));
        $this->assertCount(1, $result);
        $this->assertSame('Feiertag', $result[0]['name']);
    }

    /**
     * Results from multiple providers are merged for the same day.
     */
    public function test_multiple_providers_merged(): void {
        $this->resetAfterTest();
        $event1 = [['name' => 'National Day', 'category' => 'public_holiday', 'source' => 'p1']];
        $event2 = [['name' => 'School Break', 'category' => 'school_holiday', 'source' => 'p2']];
        $manager = new calendar_manager();
        $this->inject_providers($manager, [
            $this->stub_provider(['2026-07-01' => $event1]),
            $this->stub_provider(['2026-07-01' => $event2]),
        ]);
        $events = $manager->get_events_for_day(strtotime('2026-07-01'));
        $this->assertCount(2, $events);
    }

    /**
     * get_holidays_for_range correctly spans multiple months.
     */
    public function test_range_spans_months(): void {
        $this->resetAfterTest();
        $data = [
            '2026-06-24' => [['name' => 'June Event', 'category' => 'custom', 'source' => 'test']],
            '2026-07-04' => [['name' => 'July Event', 'category' => 'custom', 'source' => 'test']],
        ];
        $provider = $this->stub_provider($data);
        $manager = new calendar_manager();
        $this->inject_providers($manager, [$provider]);
        $result = $manager->get_holidays_for_range(
            strtotime('2026-06-01'),
            strtotime('2026-07-31')
        );
        $this->assertArrayHasKey('2026-06-24', $result);
        $this->assertArrayHasKey('2026-07-04', $result);
    }

    /**
     * A failing provider is reported, the others still deliver (Local #76).
     */
    public function test_failing_provider_is_reported(): void {
        $this->resetAfterTest();
        $manager = new calendar_manager();
        $broken = $this->createMock(calendar_provider::class);
        $broken->method('get_day_info')->willThrowException(
            new \coding_exception('provider down https://api.example.com/x?apikey=secret-key')
        );
        $good = $this->stub_provider(['2026-05-01' => [['name' => 'Labour Day', 'category' => 'public_holiday',
            'source' => 'stub']]]);
        $this->inject_providers($manager, [$broken, $good]);

        $result = $manager->get_holidays_for_range(strtotime('2026-05-01'), strtotime('2026-06-30'));

        $this->assertArrayHasKey('2026-05-01', $result);
        $this->assertDebuggingCalled();
        $failures = $manager->get_failures();
        $this->assertCount(1, $failures);
        $this->assertStringContainsString('coding_exception (codingerror)', reset($failures));
        $this->assertStringNotContainsString('secret-key', reset($failures));
    }

    /**
     * Ranges longer than MAX_RANGE_MONTHS are cut instead of walking every month (Local #75).
     */
    public function test_range_is_bounded(): void {
        $this->resetAfterTest();
        $manager = new calendar_manager();
        $calls = 0;
        $counting = $this->createMock(calendar_provider::class);
        $counting->method('get_day_info')->willReturnCallback(function () use (&$calls) {
            $calls++;
            return [];
        });
        $this->inject_providers($manager, [$counting]);

        $manager->get_holidays_for_range(strtotime('2026-01-01'), strtotime('2999-01-01'));

        $this->assertDebuggingCalled();
        $this->assertSame(calendar_manager::MAX_RANGE_MONTHS, $calls);
    }

    /**
     * Provider diagnostics name component, error class and month, never the message (#76, AK1).
     */
    public function test_provider_diagnosis_is_sanitised(): void {
        $this->resetAfterTest();
        $manager = new calendar_manager();
        $broken = $this->createMock(calendar_provider::class);
        $broken->method('get_day_info')->willThrowException(
            new \moodle_exception('cannotdownloadcomponents', 'error', '', null, 'GET https://x.test/?token=secret-key /var/www')
        );
        $this->inject_providers($manager, [$broken]);

        $manager->get_holidays_for_range(strtotime('2026-05-01'), strtotime('2026-05-31'));

        $messages = $this->getDebuggingMessages();
        $this->resetDebugging();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('2026-05', $messages[0]->message);
        $this->assertStringContainsString('moodle_exception (cannotdownloadcomponents)', $messages[0]->message);
        $this->assertStringContainsString('calendar provider ', $messages[0]->message);
        $this->assertStringNotContainsString('secret-key', $messages[0]->message);
        $this->assertStringNotContainsString('/var/www', $messages[0]->message);
    }

    /**
     * Permission errors from a provider are not hidden as a calendar gap (#76, AK5).
     */
    public function test_critical_provider_error_propagates(): void {
        $this->resetAfterTest();
        $manager = new calendar_manager();
        $broken = $this->createMock(calendar_provider::class);
        $broken->method('get_day_info')->willThrowException(
            new \required_capability_exception(\context_system::instance(), 'moodle/site:config', 'nopermissions', '')
        );
        $this->inject_providers($manager, [$broken]);

        $this->expectException(\required_capability_exception::class);
        $manager->get_holidays_for_range(strtotime('2026-05-01'), strtotime('2026-05-31'));
    }

    /**
     * Remaining mocked HTTP responses (each consumed one is one network attempt).
     *
     * @return int
     */
    private function remaining_mock_responses(): int {
        $property = new \ReflectionProperty(\curl::class, 'mockresponses');
        return count($property->getValue());
    }

    /**
     * Reset the mocked HTTP responses.
     */
    private function clear_mock_responses(): void {
        $property = new \ReflectionProperty(\curl::class, 'mockresponses');
        $property->setValue(null, []);
    }

    /**
     * A disabled provider makes no network attempt and queues no warmer; an enabled one does
     * (#76, AK3/DoD2: "Off = 0 Netzversuche").
     */
    public function test_disabled_provider_makes_no_network_attempt(): void {
        global $DB, $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $this->resetAfterTest();
        set_config('calnager_countrycode', 'DE', 'local_coursectrl');
        set_config('calopenholidays_enabled', 0, 'local_coursectrl');
        set_config('calnager_enabled', 0, 'local_coursectrl');
        $this->clear_mock_responses();
        for ($i = 0; $i < 5; $i++) {
            \curl::mock_response('[{"date":"2026-12-25","localName":"Weihnachten","name":"Christmas Day"}]');
        }
        $DB->delete_records('task_adhoc', ['classname' => '\\local_coursectrl\\task\\warm_calendar_cache_adhoc']);

        // Off: page request and warmer make no network attempt and queue nothing.
        $manager = new calendar_manager();
        $this->assertSame([], $manager->get_holidays_for_range(strtotime('2026-12-01'), strtotime('2026-12-31')));
        \local_coursectrl\task\warm_calendar_cache::do_warm();
        $this->assertSame(5, $this->remaining_mock_responses());
        $this->assertSame(0, $DB->count_records(
            'task_adhoc',
            ['classname' => '\\local_coursectrl\\task\\warm_calendar_cache_adhoc']
        ));

        // On: the warmer fetches.
        set_config('calnager_enabled', 1, 'local_coursectrl');
        \cache::make('local_coursectrl', 'caldata')->purge();
        \local_coursectrl\task\warm_calendar_cache::do_warm();
        $this->assertLessThan(5, $this->remaining_mock_responses());
        $this->clear_mock_responses();
    }

    /**
     * An invalid JSON answer of a real provider gives no data and no exception (#76, AK2).
     */
    public function test_provider_invalid_json_falls_back(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $this->resetAfterTest();
        set_config('calnager_countrycode', 'DE', 'local_coursectrl');
        set_config('calnager_enabled', 1, 'local_coursectrl');
        $this->clear_mock_responses();
        \curl::mock_response('<html>Bad Gateway</html>');
        \local_coursectrl\local\contract\abstract_calendar_provider::set_allow_http(true);
        try {
            $provider = new \coursectrlcal_nager\provider();
            $result = $provider->get_day_info(2031, 12);
        } finally {
            \local_coursectrl\local\contract\abstract_calendar_provider::set_allow_http(false);
            $this->clear_mock_responses();
        }
        $this->assertSame([], $result);
        $failure = $provider->take_failure();
        $this->assertInstanceOf(\local_coursectrl\local\contract\provider_response_exception::class, $failure);
        $this->assertNull($provider->take_failure(), 'A failure is reported once');
    }

    /**
     * An unusable HTTP answer that the provider does not throw is still diagnosed by the manager
     * with provider component, error class and period - without URL or query (Local #76, AK1).
     */
    public function test_unthrown_http_failure_is_diagnosed(): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        $this->resetAfterTest();
        set_config('calnager_countrycode', 'DE', 'local_coursectrl');
        set_config('calnager_enabled', 1, 'local_coursectrl');
        $this->clear_mock_responses();
        \curl::mock_response('<html>429 Too Many Requests apikey=secret-key</html>');
        $manager = new calendar_manager();
        $this->inject_providers($manager, [new \coursectrlcal_nager\provider()]);
        \local_coursectrl\local\contract\abstract_calendar_provider::set_allow_http(true);
        try {
            $manager->get_holidays_for_range(strtotime('2031-12-01'), strtotime('2031-12-31'));
        } finally {
            \local_coursectrl\local\contract\abstract_calendar_provider::set_allow_http(false);
            $this->clear_mock_responses();
        }
        $messages = $this->getDebuggingMessages();
        $this->resetDebugging();
        $this->assertCount(1, $messages);
        $message = $messages[0]->message;
        $this->assertStringContainsString('coursectrlcal_nager', $message);
        $this->assertStringContainsString('provider_response_exception (calendarprovider_', $message);
        $this->assertStringContainsString('2031-12', $message);
        $this->assertStringNotContainsString('secret-key', $message);
        $this->assertStringNotContainsString('date.nager.at', $message);
        $failures = $manager->get_failures();
        $this->assertArrayHasKey(\coursectrlcal_nager\provider::class, $failures);
        $this->assertStringContainsString('calendarprovider_', $failures[\coursectrlcal_nager\provider::class]);
    }
}
