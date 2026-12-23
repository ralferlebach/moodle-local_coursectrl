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
 * Tests of the institutional calendar (issue #59).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\calendar;

use local_coursectrl\manager\calendar_manager;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\calendar\institutional_calendar::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\calendar\day_context::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\calendar_manager::class)]
/**
 * Day types, the question "are we free?" and what happens without an answer.
 *
 * @covers \local_coursectrl\local\calendar\institutional_calendar
 * @covers \local_coursectrl\local\calendar\day_context
 * @covers \local_coursectrl\manager\calendar_manager
 */
final class institutional_calendar_test extends \advanced_testcase {
    /**
     * Site with all calendars off, then the given settings.
     *
     * @param array $config Settings of local_coursectrl.
     */
    private function configure(array $config): void {
        $this->resetAfterTest();
        foreach (['calnager_enabled', 'calopenholidays_enabled', 'calmanual_enabled', 'calmoodlecal_enabled'] as $name) {
            set_config($name, 0, 'local_coursectrl');
        }
        unset_config('institution_freetypes', 'local_coursectrl');
        foreach (
            $config + ['calopenholidays_countryisocode' => 'DE', 'calopenholidays_regioncode' => 'NRW',
            'calnager_countrycode' => 'DE', 'institution_timezone' => 'Europe/Berlin'] as $name => $value
        ) {
            set_config($name, $value, 'local_coursectrl');
        }
        \cache::make('local_coursectrl', 'caldata')->purge();
    }

    /**
     * Put holidays into the provider cache, as the cache warmer does after an answer.
     *
     * @param array $days Date => [name, counties].
     */
    private function nager(array $days): void {
        $map = [];
        foreach ($days as $date => [$name, $regions]) {
            $map[$date][] = ['name' => $name, 'category' => 'public_holiday', 'source' => 'coursectrlcal_nager']
                + ($regions ? ['regions' => $regions] : []);
        }
        \cache::make('local_coursectrl', 'caldata')->set('nager_DE_2026', $map);
    }

    /**
     * Public holiday of the state, holiday of another state, school holidays, closing day, exception.
     */
    public function test_nrw_year(): void {
        $this->configure(['calnager_enabled' => 1, 'calmanual_enabled' => 1, 'calmanual_entries' => implode("\n", [
            '2026-07-20/2026-09-01,Sommerferien NRW,school_holiday',
            '2026-07-18/2026-10-11,Vorlesungsfreie Zeit,lecture_free',
            '2026-07-20/2026-08-07,Klausurphase,exam_period',
            '2026-06-05,Brückentag,institution_closed',
            '2026-11-01,Tag der offenen Tür,teaching_day',
            '2026-05-13,Dies academicus,custom',
        ])]);
        $this->nager([
            '2026-06-04' => ['Fronleichnam', ['DE-BW', 'DE-NW']],
            '2026-08-15' => ['Mariä Himmelfahrt', ['DE-SL']],
            '2026-11-01' => ['Allerheiligen', ['DE-NW']],
            '2026-10-03' => ['Tag der Deutschen Einheit', []],
        ]);
        $calendar = new institutional_calendar();
        $expected = [
            '2026-06-04' => ['yes', 'rule_public_holiday', false],
            '2026-06-05' => ['yes', 'rule_institution_closed', false],
            // Saturday and nationwide holiday: free because of the holiday, not because of the weekend.
            '2026-10-03' => ['yes', 'rule_public_holiday', true],
            // The holiday of another state is a normal Saturday in the lecture-free period.
            '2026-08-15' => ['no', 'rule_school_holiday_not_free', true],
            // School holidays and exams while the university works.
            '2026-07-21' => ['no', 'rule_school_holiday_not_free', false],
            '2026-09-15' => ['no', 'rule_lecture_free_not_free', false],
            // The explicit exception wins over the holiday.
            '2026-11-01' => ['no', 'exception_teaching_day', true],
            // An own entry without a type does not decide the question.
            '2026-05-13' => ['unknown', 'type_unknown', false],
            // A plain weekend and a plain working day.
            '2026-03-07' => ['no', 'no_entry', true],
            '2026-03-09' => ['no', 'no_entry', false],
        ];
        foreach ($expected as $date => $values) {
            $day = $calendar->get_day($date);
            $this->assertSame($values, [$day->free, $day->reason, $day->weekend], $date);
        }
        $day = $calendar->get_day('2026-06-04')->to_array();
        $this->assertSame(['regional', 'coursectrlcal_nager', 'high'], [$day['entries'][0]['scope'],
            $day['entries'][0]['source'], $day['entries'][0]['confidence']]);
        $this->assertSame(['DE', 'DE-NW', 'Europe/Berlin'], [$day['country'], $day['region'], $day['timezone']]);
        $this->assertTrue($calendar->get_day('2026-07-21')->has('exam_period'));
        $this->assertContains('Klausurphase', $calendar->get_day('2026-07-21')->names());

        // The institution decides which types free it.
        $lecturefree = new institutional_calendar(null, ['freetypes' => ['lecture_free']]);
        $this->assertSame('yes', $lecturefree->get_day('2026-09-15')->free);
        $this->assertSame('no', $lecturefree->get_day('2026-06-04')->free);
    }

    /**
     * No answer, no region and no source are unknown, never "free" and never "not free".
     */
    public function test_unknown_is_not_an_answer(): void {
        $this->configure(['calnager_enabled' => 1]);
        // Nothing cached and no request allowed while a page is built: the source did not answer.
        $day = (new institutional_calendar())->get_day('2026-06-04');
        $this->assertSame(
            [day_context::FREE_UNKNOWN, 'source_unanswered', ['coursectrlcal_nager']],
            [$day->free, $day->reason, $day->unanswered]
        );
        $this->assertSame([], $day->entries);

        // An own closing day is certain even while another source is silent.
        set_config('calmanual_enabled', 1, 'local_coursectrl');
        set_config('calmanual_entries', '2026-06-05,Brückentag,institution_closed', 'local_coursectrl');
        $this->assertSame(day_context::FREE_YES, (new institutional_calendar())->get_day('2026-06-05')->free);

        // A regional holiday without a configured region cannot be assigned.
        $this->nager(['2026-06-04' => ['Fronleichnam', ['DE-NW']]]);
        $noregion = new institutional_calendar(null, ['region' => '']);
        $this->assertSame(
            [day_context::FREE_UNKNOWN, 'region_unknown'],
            [$noregion->get_day('2026-06-04')->free, $noregion->get_day('2026-06-04')->reason]
        );
        $this->assertSame('low', $noregion->get_day('2026-06-04')->entries[0]['confidence']);

        // An answer without holidays is an answer.
        $this->assertSame(
            [day_context::FREE_NO, 'no_entry'],
            [$noregion->get_day('2026-03-09')->free, $noregion->get_day('2026-03-09')->reason]
        );

        $this->configure([]);
        $this->assertSame('no_source', (new institutional_calendar())->get_day('2026-06-04')->reason);
        $this->assertSame(day_context::FREE_UNKNOWN, (new institutional_calendar())->get_day('2026-06-04')->free);
    }

    /**
     * The day is the day at the institution, also around clock changes and for a server elsewhere.
     */
    public function test_time_zone_and_clock_change(): void {
        $this->configure(['calmanual_enabled' => 1, 'calmanual_entries' => '2026-03-29,Umstellung,institution_closed']);
        $berlin = new \DateTimeZone('Europe/Berlin');
        $calendar = new institutional_calendar();
        $cases = ['2026-03-28 23:59:59' => 'no', '2026-03-29 00:00:00' => 'yes', '2026-03-29 03:30:00' => 'yes',
            '2026-03-29 23:59:59' => 'yes', '2026-03-30 00:00:00' => 'no'];
        foreach ($cases as $local => $free) {
            $day = $calendar->for_timestamp((new \DateTimeImmutable($local, $berlin))->getTimestamp());
            $this->assertSame([substr($local, 0, 10), $free], [$day->date, $day->free], $local);
        }
        $tokyo = new institutional_calendar(null, ['timezone' => 'Asia/Tokyo']);
        $instant = (new \DateTimeImmutable('2026-03-28 18:00:00', new \DateTimeZone('UTC')))->getTimestamp();
        $this->assertSame('2026-03-29', $tokyo->for_timestamp($instant)->date);
        $this->assertSame('2026-03-28', $calendar->for_timestamp($instant)->date);
    }

    /**
     * Only calendar dates are accepted.
     */
    public function test_invalid_date(): void {
        $this->configure([]);
        $this->expectException(\invalid_parameter_exception::class);
        (new institutional_calendar())->get_day('2026-02-30');
    }

    /**
     * Personal calendar events are never read into the shared calendar, also with an old setting.
     */
    public function test_personal_events_stay_private(): void {
        global $CFG;
        $this->configure(['calmoodlecal_enabled' => 1, 'calmoodlecal_eventtype' => 'site,user',
            'calmoodlecal_category' => 'institution_closed']);
        require_once($CFG->dirroot . '/calendar/lib.php');
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $noon = mktime(12, 0, 0, 5, 20, 2026);
        foreach ([['site', 0, SITEID, 'Closed'], ['user', $user->id, 0, 'Dentist']] as [$type, $userid, $courseid, $name]) {
            \calendar_event::create((object) ['eventtype' => $type, 'userid' => $userid, 'courseid' => $courseid,
                'name' => $name, 'timestart' => $noon, 'timeduration' => 0, 'type' => CALENDAR_EVENT_TYPE_STANDARD], false);
        }
        $day = (new institutional_calendar(new calendar_manager()))->get_day('2026-05-20');
        $this->assertSame(['Closed'], $day->names());
        // An event found by a rule is a hint of the institution's own calendar.
        $this->assertSame('low', $day->entries[0]['confidence']);
    }
}
