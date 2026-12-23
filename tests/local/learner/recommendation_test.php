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
 * Tests of the ranking, the time preferences and the signal providers.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use local_coursectrl\local\calendar\institutional_calendar;
use local_coursectrl\local\contract\learner_signal_provider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/local/coursectrl/tests/fixtures/learner_signal_fixtures.php');
require_once($CFG->dirroot . '/competency/tests/generator/lib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\ranker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\study_days::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\time_preferences::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\course_choices::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signal_collector::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signals\competency_signals::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signals\badge_signals::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\learner_service::class)]
/**
 * Soft signals change the order and the suggested day, never the facts.
 *
 * @covers \local_coursectrl\local\learner\ranker
 * @covers \local_coursectrl\local\learner\study_days
 * @covers \local_coursectrl\local\learner\time_preferences
 * @covers \local_coursectrl\local\learner\course_choices
 * @covers \local_coursectrl\local\learner\signal_collector
 * @covers \local_coursectrl\local\learner\signals\competency_signals
 * @covers \local_coursectrl\local\learner\signals\badge_signals
 * @covers \local_coursectrl\local\learner\learner_service
 */
final class recommendation_test extends \advanced_testcase {
    /**
     * Timestamp of a local time in Berlin.
     *
     * @param string $local Local time.
     * @return int
     */
    private static function berlin(string $local): int {
        return (new \DateTimeImmutable($local, new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    }

    /**
     * Calendar with closing days only.
     *
     * @param string $entries Manual entries.
     * @return institutional_calendar
     */
    private function calendar(string $entries = ''): institutional_calendar {
        foreach (['calnager_enabled', 'calopenholidays_enabled', 'calmoodlecal_enabled'] as $name) {
            set_config($name, 0, 'local_coursectrl');
        }
        set_config('calmanual_enabled', 1, 'local_coursectrl');
        set_config('calmanual_entries', $entries, 'local_coursectrl');
        return new institutional_calendar(null, ['timezone' => 'Europe/Berlin']);
    }

    /**
     * Study days for preferences.
     *
     * @param array $preferences Preferences.
     * @param string $entries Manual calendar entries.
     * @return study_days
     */
    private function study(array $preferences, string $entries = ''): study_days {
        return new study_days(
            time_preferences::from_array($preferences),
            $this->calendar($entries),
            new \DateTimeZone('Europe/Berlin')
        );
    }

    /**
     * The documented order of the signals, one step at a time.
     */
    public function test_order_of_signals(): void {
        $base = ['known' => true, 'aside' => false, 'order' => 0, 'deadline' => null, 'days' => null];
        $ordered = [
            1 => ['days' => 1, 'deadline' => 10],
            2 => ['recovery_possible' => true],
            3 => ['completion_required' => true],
            4 => ['days' => 3, 'deadline' => 30],
            5 => ['days' => 7, 'deadline' => 70],
            6 => ['goal_relevance' => true],
            7 => ['unlock_impact' => 5],
            8 => ['unlock_impact' => 1],
            9 => ['learning_need' => 0.65],
            10 => ['short_step' => true],
            11 => ['milestone' => true],
            12 => ['deadline' => 900, 'days' => 30],
            13 => [],
            14 => ['known' => false, 'days' => 1, 'deadline' => 10, 'completion_required' => true],
            15 => ['aside' => true, 'days' => 1, 'deadline' => 10],
        ];
        $candidates = [];
        foreach ($ordered as $cmid => $facts) {
            $candidates[$cmid] = $facts + ['order' => 100 - $cmid] + $base;
        }
        mt_srand(58);
        for ($i = 0; $i < 25; $i++) {
            $keys = array_keys($candidates);
            shuffle($keys);
            $shuffled = [];
            foreach ($keys as $key) {
                $shuffled[$key] = $candidates[$key];
            }
            $this->assertSame(array_keys($ordered), array_keys(ranker::rank($shuffled)), 'The order of the input does not matter');
        }
        // Equal in everything: course order decides.
        $this->assertSame([8, 7], array_keys(ranker::rank([7 => ['order' => 2] + $base, 8 => ['order' => 1] + $base])));
        // The strongest signal is the first reason.
        $rank = ranker::rank([1 => ['completion_required' => true, 'days' => 5, 'deadline' => 9, 'unlock_impact' => 2] + $base]);
        $this->assertSame(['completion_required' => 1000, 'urgency' => 400, 'unlock_impact' => 102], $rank[1]['signals']);
    }

    /**
     * Weekends: no statement by default; free or liked weekends change the days that count.
     */
    public function test_weekend_preferences(): void {
        $this->resetAfterTest();
        // Friday 11 December 2026, 10:00; due Monday 08:00.
        $now = self::berlin('2026-12-11 10:00');
        $due = self::berlin('2026-12-14 08:00');
        $this->assertSame(['days' => 4, 'date' => '2026-12-11', 'conflict' => null], $this->study([])->plan($now, $due));
        $this->assertSame(
            ['days' => 2, 'date' => '2026-12-11', 'conflict' => null],
            $this->study(['weekend' => 'avoid'])->plan($now, $due)
        );
        $this->assertSame(
            ['days' => 4, 'date' => '2026-12-12', 'conflict' => null],
            $this->study(['weekend' => 'prefer'])->plan($now, $due)
        );
        // Due on Sunday, weekend kept free: warn and suggest Friday. The deadline stays the deadline.
        $this->assertSame(
            ['days' => 1, 'date' => '2026-12-11', 'conflict' => 'deadline_on_free_day'],
            $this->study(['weekend' => 'avoid'])->plan($now, self::berlin('2026-12-13 23:59'))
        );
        // On Saturday nothing suitable is left.
        $this->assertSame(
            ['days' => 0, 'date' => null, 'conflict' => 'free_days'],
            $this->study(['weekend' => 'avoid'])->plan(self::berlin('2026-12-12 09:00'), self::berlin('2026-12-13 23:59'))
        );
    }

    /**
     * Free days of the institution are a separate question; unknown days are neutral.
     */
    public function test_free_days_and_exceptions(): void {
        $this->resetAfterTest();
        $entries = "2026-12-24/2026-12-26,Weihnachten,institution_closed\n2026-12-21/2027-01-06,Ferien,school_holiday\n"
            . '2026-12-29,Sondertag,custom';
        $now = self::berlin('2026-12-23 12:00');
        $due = self::berlin('2026-12-30 12:00');
        $this->assertSame(8, $this->study([], $entries)->plan($now, $due)['days']);
        $this->assertSame(
            5,
            $this->study(['freedays' => 'avoid'], $entries)->plan($now, $due)['days'],
            'Closing days only: neither the school holidays nor the unclear day are free'
        );
        $this->assertSame('2026-12-24', $this->study(['freedays' => 'prefer'], $entries)->plan($now, $due)['date']);
        // Saturday 26 December: liked as a weekend, kept free as a closing day: it stays free.
        $study = $this->study(['weekend' => 'prefer', 'freedays' => 'avoid'], $entries);
        $this->assertSame(['avoid', 'prefer'], [$study->suitability('2026-12-26'), $study->suitability('2026-12-27')]);
        // A personal exception decides alone, and never changes what the institution says.
        $exceptions = ['2026-12-24' => 'prefer', '2026-12-23' => 'avoid'];
        $study = $this->study(['freedays' => 'avoid', 'exceptions' => $exceptions], $entries);
        $this->assertSame(['prefer', 'avoid'], [$study->suitability('2026-12-24'), $study->suitability('2026-12-23')]);
        $this->assertSame('yes', $this->calendar($entries)->get_day('2026-12-24')->free);
    }

    /**
     * The preferred time of day counts for today and for the day of the deadline; clock changes do not add days.
     */
    public function test_time_of_day_and_clock_change(): void {
        $this->resetAfterTest();
        $evening = ['from' => 18 * 60, 'to' => 21 * 60];
        $late = self::berlin('2026-12-01 22:00');
        $this->assertSame(1, $this->study($evening)->plan($late, self::berlin('2026-12-02 20:00'))['days']);
        $this->assertSame('free_days', $this->study($evening)
            ->plan(self::berlin('2026-12-01 22:00'), self::berlin('2026-12-02 17:00'))['conflict']);
        foreach (['2026-03-28', '2026-10-24'] as $day) {
            $now = self::berlin($day . ' 23:30');
            $due = (new \DateTimeImmutable($day . ' 23:30', new \DateTimeZone('Europe/Berlin')))->modify('+2 days');
            $this->assertSame(3, $this->study([])->plan($now, $due->getTimestamp())['days'], $day);
        }
    }

    /**
     * Preferences: invalid values are no statement, only statements are stored, quiet hours may cross midnight.
     */
    public function test_time_preferences(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $preferences = time_preferences::from_array(['weekend' => 'always', 'freedays' => 'avoid', 'from' => 900, 'to' => 600,
            'quietfrom' => 1320, 'quietto' => 420, 'exceptions' => ['2026-02-30' => 'avoid', '2026-01-01' => 'avoid',
            '2027-01-01' => 'prefer', 'x' => 'avoid', '2027-01-02' => 'flexible']]);
        $this->assertSame(['flexible', 'avoid', null, null], [$preferences->weekend, $preferences->freedays,
            $preferences->from, $preferences->to]);
        $this->assertSame([true, true, false], array_map([$preferences, 'is_quiet'], [1380, 0, 420]));
        $this->assertFalse(time_preferences::from_array([])->is_quiet(0));
        $preferences->save((int) $user->id, '2026-12-23');
        $loaded = time_preferences::load((int) $user->id);
        $this->assertSame(['2027-01-01' => 'prefer'], $loaded->exceptions);
        $this->assertSame(1320, $loaded->quietfrom);
        $loaded = $loaded->with_exception('2027-01-01', 'flexible')->with_exception('2027-01-05', 'avoid');
        $this->assertSame(['2027-01-05' => 'avoid'], $loaded->exceptions);
        time_preferences::from_array([])->save((int) $user->id);
        $this->assertNull(get_user_preferences(time_preferences::PREFERENCE, null, (int) $user->id));
    }

    /**
     * Course with a short quiz, a long quiz and a page.
     *
     * @return array
     */
    private function course(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $student = $gen->create_and_enrol($course, 'student', ['timezone' => 'Europe/Berlin']);
        $cmids = [];
        foreach (['long' => 5400, 'short' => 600, 'page' => 0] as $name => $limit) {
            $cmids[$name] = (int) $gen->create_module($limit ? 'quiz' : 'page', ['course' => $course->id, 'name' => $name,
                'completion' => COMPLETION_TRACKING_MANUAL] + ($limit ? ['timelimit' => $limit] : []))->cmid;
        }
        return [$course, $student, $cmids];
    }

    /**
     * Choices for today: short steps and putting something aside; both end with the day.
     */
    public function test_choices_for_today(): void {
        $this->resetAfterTest();
        [$course, $student, $cmids] = $this->course();
        $service = new learner_service(new signal_collector([]), $this->calendar());
        $now = self::berlin('2026-12-23 09:00');
        $tip = function (int $now) use ($service, $course, $student): array {
            $overview = $service->get_overview((int) $course->id, (int) $student->id, $now);
            return [$overview['tip']['name'], $overview['tip']['reasons'][0]['code'], $overview['tip']['aside']];
        };
        $this->assertSame(['long', 'next_in_course', false], $tip($now));
        (new course_choices((int) $course->id, (int) $student->id))->change('2026-12-23', ['short' => true]);
        $this->assertSame(['short', 'short_step', false], $tip($now));
        (new course_choices((int) $course->id, (int) $student->id))->change('2026-12-23', ['aside' => $cmids['short']]);
        $this->assertSame(['long', 'next_in_course', false], $tip($now));
        foreach (['long', 'page'] as $name) {
            (new course_choices((int) $course->id, (int) $student->id))->change('2026-12-23', ['aside' => $cmids[$name]]);
        }
        // Everything put aside: still an honest answer, nothing disappears.
        $this->assertTrue($tip($now)[2]);
        $overview = $service->get_overview((int) $course->id, (int) $student->id, $now);
        $this->assertSame([true, 3], [$overview['choices']['short'], $overview['choices']['aside']]);
        $this->assertSame(3, $overview['counts']['open']);
        // The next day starts without yesterday's choices, and they leave no trace.
        $this->assertSame(['long', 'next_in_course', false], $tip($now + DAYSECS));
        (new course_choices((int) $course->id, (int) $student->id))->change('2026-12-24', ['clear' => true, 'short' => false]);
        $this->assertNull(get_user_preferences(course_choices::PREFIX . $course->id, null, (int) $student->id));
    }

    /**
     * Own deadlines with overrides, the plan and the reasons; the learner's deadline is never moved.
     */
    public function test_deadline_and_plan(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $student, $cmids] = $this->course();
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student', ['timezone' => 'Europe/Berlin']);
        $quizid = (int) get_coursemodule_from_id('quiz', $cmids['short'])->instance;
        $due = self::berlin('2026-12-13 20:00');
        $extended = self::berlin('2027-01-20 20:00');
        $DB->set_field('quiz', 'timeclose', $due, ['id' => $quizid]);
        $DB->insert_record('quiz_overrides', (object) ['quiz' => $quizid, 'userid' => $other->id, 'timeclose' => $extended]);
        time_preferences::from_array(['weekend' => 'avoid'])->save((int) $student->id);
        $service = new learner_service(new signal_collector([]), $this->calendar());
        $now = self::berlin('2026-12-11 10:00');
        $overview = $service->get_overview((int) $course->id, (int) $student->id, $now);
        $this->assertSame('short', $overview['tip']['name']);
        $this->assertSame([['code' => 'due_soon', 'value' => $due, 'label' => '']], $overview['tip']['reasons']);
        $this->assertSame($due, $overview['tip']['deadline']);
        $this->assertSame(['days' => 1, 'date' => '2026-12-11', 'conflict' => 'deadline_on_free_day'], $overview['tip']['plan']);
        $this->assertSame([['signal' => 'urgency', 'points' => 4000]], $overview['tip']['ranking']);
        $this->assertSame(10, $overview['tip']['minutes']);
        // The other learner has an own date and no preference.
        $dates = array_column($service->get_overview((int) $course->id, (int) $other->id, $now)['activities'], 'deadline', 'cmid');
        $this->assertSame($extended, $dates[$cmids['short']]);
    }

    /**
     * Competencies: goals of the course that activities are linked to; a chosen goal is a reason, a reached one is not.
     */
    public function test_competency_goals(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'core_competency');
        [$course, $student, $cmids] = $this->course();
        $generator = new \core_competency_generator($this->getDataGenerator());
        $framework = $generator->create_framework();
        $ids = [];
        foreach (['Modelling', 'Proof', 'Unused'] as $name) {
            $competency = $generator->create_competency(['competencyframeworkid' => $framework->get('id'), 'shortname' => $name]);
            $ids[$name] = (int) $competency->get('id');
            $generator->create_course_competency(['courseid' => $course->id, 'competencyid' => $ids[$name]]);
        }
        $generator->create_course_module_competency(['cmid' => $cmids['page'], 'competencyid' => $ids['Modelling']]);
        $generator->create_course_module_competency(['cmid' => $cmids['short'], 'competencyid' => $ids['Proof']]);
        $service = new learner_service(null, $this->calendar());
        $overview = $service->get_overview((int) $course->id, (int) $student->id);
        $this->assertSame(['Modelling', 'Proof'], array_column($overview['goals'], 'name'), 'Only goals with activities');
        $this->assertSame('long', $overview['tip']['name'], 'Without a choice goals do not change the order');

        (new course_choices((int) $course->id, (int) $student->id))->change('2026-12-23', ['goal' => $ids['Modelling']]);
        $overview = $service->get_overview((int) $course->id, (int) $student->id);
        $this->assertSame(['page', 'goal', 'Modelling'], [$overview['tip']['name'], $overview['tip']['reasons'][0]['code'],
            $overview['tip']['reasons'][0]['label']]);

        $generator->create_user_competency_course(['userid' => $student->id, 'courseid' => $course->id,
            'competencyid' => $ids['Modelling'], 'proficiency' => 1, 'grade' => 1]);
        $overview = $service->get_overview((int) $course->id, (int) $student->id);
        $this->assertSame(['Proof'], array_column($overview['goals'], 'name'));
        $this->assertSame('long', $overview['tip']['name']);

        set_config('enabled', 0, 'core_competency');
        $this->assertSame([], $service->get_overview((int) $course->id, (int) $student->id)['goals']);
    }

    /**
     * Badges: a milestone only while the badge can still be reached and is not issued.
     */
    public function test_badge_milestones(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/badgeslib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        [$course, $student, $cmids] = $this->course();
        $badgeid = $DB->insert_record('badge', (object) ['name' => 'Explorer', 'description' => '', 'timecreated' => time(),
            'timemodified' => time(), 'usercreated' => 2, 'usermodified' => 2, 'issuername' => 'BUW', 'issuerurl' => '',
            'issuercontact' => '', 'type' => BADGE_TYPE_COURSE, 'courseid' => $course->id, 'message' => '',
            'messagesubject' => '', 'attachment' => 1, 'notification' => 0, 'status' => BADGE_STATUS_ACTIVE]);
        $critid = $DB->insert_record('badge_criteria', (object) ['badgeid' => $badgeid,
            'criteriatype' => BADGE_CRITERIA_TYPE_ACTIVITY, 'method' => BADGE_CRITERIA_AGGREGATION_ALL, 'description' => '',
            'descriptionformat' => FORMAT_HTML]);
        foreach (['page', 'short'] as $name) {
            $DB->insert_record('badge_criteria_param', (object) ['critid' => $critid, 'name' => 'module_' . $cmids[$name],
                'value' => $cmids[$name]]);
        }
        $service = new learner_service(null, $this->calendar());
        $codes = function () use ($service, $course, $student): array {
            $overview = $service->get_overview((int) $course->id, (int) $student->id);
            return [$overview['tip']['name'], $overview['tip']['reasons'][0]['code'], $overview['tip']['reasons'][0]['label']];
        };
        $this->assertSame(['short', 'milestone', 'Explorer'], $codes());
        // The other required activity can never be opened: the badge is no longer held out.
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'date', 'd' => '<', 't' => 1000]]]), ['id' => $cmids['page']]);
        rebuild_course_cache((int) $course->id, true);
        $this->assertSame('next_in_course', $codes()[1]);
        $DB->set_field('course_modules', 'availability', null, ['id' => $cmids['page']]);
        rebuild_course_cache((int) $course->id, true);
        $this->assertSame('milestone', $codes()[1]);
        $DB->insert_record('badge_issued', (object) ['badgeid' => $badgeid, 'userid' => $student->id, 'uniquehash' => 'x',
            'dateissued' => time()]);
        $this->assertSame('next_in_course', $codes()[1]);
    }

    /**
     * Contract of a provider: checked signals, no foreign activities, a fault costs only its own signals.
     */
    public function test_provider_contract(): void {
        $this->resetAfterTest();
        [$course, $student, $cmids] = $this->course();
        learner_need_signals::$cmid = $cmids['page'];
        $classes = [learner_faulty_signals::class, \stdClass::class, 'no\such\plugin_class', learner_absent_signals::class,
            learner_need_signals::class];
        $signals = (new signal_collector($classes))->collect((int) $course->id, (int) $student->id, array_values($cmids), time());
        $this->assertDebuggingCalledCount(3);
        $this->assertSame([$cmids['page']], array_keys($signals), 'Signals for other activities are dropped');
        $this->assertCount(1, $signals[$cmids['page']], 'Malformed signals are dropped');
        $this->assertSame(1.0, $signals[$cmids['page']][0]['value'], 'Values are limited to 0..1');
        $this->assertSame('CAT level', $signals[$cmids['page']][0]['label'], 'Labels are plain text');

        $service = new learner_service(
            new signal_collector([learner_faulty_signals::class, learner_need_signals::class]),
            $this->calendar()
        );
        $overview = $service->get_overview((int) $course->id, (int) $student->id);
        $this->assertDebuggingCalled();
        $this->assertSame(['page', 'learning_need'], [$overview['tip']['name'], $overview['tip']['reasons'][0]['code']]);
        // The provider was not certain: half the weight.
        $this->assertSame([['signal' => 'learning_need', 'points' => 75]], $overview['tip']['ranking']);

        // Switched off by the site: the order without signals.
        set_config('learnersignals', '', 'local_coursectrl');
        $this->assertSame([], (new signal_collector())->collect((int) $course->id, (int) $student->id, $cmids, time()));
    }

    /**
     * Something just finished is mentioned once, for a short time, and only when it is really reached.
     */
    public function test_recent_completion_and_progress(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $student, $cmids] = $this->course();
        foreach (['page', 'short'] as $name) {
            $DB->insert_record('course_completion_criteria', (object) ['course' => $course->id, 'criteriatype' => 4,
                'module' => $name === 'page' ? 'page' : 'quiz', 'moduleinstance' => $cmids[$name]]);
        }
        $service = new learner_service(new signal_collector([]), $this->calendar());
        $overview = $service->get_overview((int) $course->id, (int) $student->id);
        $this->assertNull($overview['recent']);
        $this->assertSame(['total' => 2, 'done' => 0, 'unknown' => 0], $overview['progress']);
        (new \completion_info($course))->update_state(
            get_fast_modinfo($course)->get_cm($cmids['page']),
            COMPLETION_COMPLETE,
            (int) $student->id
        );
        $overview = $service->get_overview((int) $course->id, (int) $student->id);
        $this->assertSame('page', $overview['recent']['name']);
        $this->assertSame(['total' => 2, 'done' => 1, 'unknown' => 0], $overview['progress']);
        $this->assertNull($service->get_overview((int) $course->id, (int) $student->id, time() + HOURSECS)['recent']);
    }
}
