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
 * Tests of reminders, calendar feeds and the learner's actions (issue #60, Learn Tip #10).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\reminder;

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_coursectrl\local\learner\course_choices;
use local_coursectrl\local\learner\learner_actions;
use local_coursectrl\local\learner\time_preferences;
use local_coursectrl\output\learner_page;
use local_coursectrl\privacy\provider;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\reminder\reminders::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\reminder\calendar_feed::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\reminder\learner_deadlines::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\learner_actions::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\output\learner_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\observer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\task\send_reminders::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\privacy\provider::class)]
/**
 * Only what the learner asked for, once, at the right time, and without results.
 *
 * @covers \local_coursectrl\local\reminder\reminders
 * @covers \local_coursectrl\local\reminder\calendar_feed
 * @covers \local_coursectrl\local\reminder\learner_deadlines
 * @covers \local_coursectrl\local\learner\learner_actions
 * @covers \local_coursectrl\output\learner_page
 * @covers \local_coursectrl\observer
 * @covers \local_coursectrl\task\send_reminders
 * @covers \local_coursectrl\privacy\provider
 */
final class reminder_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Learner. */
    private \stdClass $student;

    /** @var int Quiz (course module). */
    private int $quiz;

    /** @var int Page without a deadline. */
    private int $page;

    /**
     * Course with a quiz that closes at a given time.
     *
     * @param string $close Closing time in Berlin.
     */
    private function prepare(string $close = '2027-03-10 20:00'): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['shortname' => 'M1', 'enablecompletion' => 1]);
        $this->student = $gen->create_and_enrol($this->course, 'student', ['timezone' => 'Europe/Berlin']);
        $this->quiz = (int) $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Quiz, one; two',
            'timeclose' => self::berlin($close), 'completion' => COMPLETION_TRACKING_MANUAL, 'grade' => 100])->cmid;
        $this->page = (int) $gen->create_module('page', ['course' => $this->course->id, 'name' => 'Page'])->cmid;
    }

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
     * Do an action as the learner.
     *
     * @param string $action Action.
     * @param array $data Data.
     * @param string $now Time in Berlin.
     * @return array
     */
    private function act(string $action, array $data = [], string $now = '2027-03-01 10:00'): array {
        $actions = new learner_actions((int) $this->course->id, (int) $this->student->id, self::berlin($now));
        return $actions->execute($action, $data) + ['token' => $actions->get_token()];
    }

    /**
     * The learner's reminder of the quiz.
     *
     * @return \stdClass
     */
    private function reminder(): \stdClass {
        global $DB;
        return $DB->get_record(reminders::TABLE, ['userid' => $this->student->id, 'cmid' => $this->quiz], '*', MUST_EXIST);
    }

    /**
     * Run the reminders at a time and return the messages.
     *
     * @param string $now Time in Berlin.
     * @return \stdClass[]
     */
    private function run_at(string $now): array {
        $sink = $this->redirectMessages();
        (new reminders())->process(self::berlin($now));
        $messages = $sink->get_messages();
        $sink->close();
        return $messages;
    }

    /**
     * Move the end of the quiz as a teacher would: the module refreshes its calendar events.
     *
     * @param int $time New time.
     */
    private function move_deadline(int $time): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/mod/quiz/lib.php');
        $quizid = (int) get_coursemodule_from_id('quiz', $this->quiz)->instance;
        $DB->set_field('quiz', 'timeclose', $time, ['id' => $quizid]);
        quiz_update_events($DB->get_record('quiz', ['id' => $quizid]));
    }

    /**
     * Planned, sent once, with the right content and time zone.
     */
    public function test_reminder_is_sent_once(): void {
        $this->prepare();
        $this->assertSame(
            ['ok' => true, 'message' => 'learner_done_remind', 'token' => null],
            $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24])
        );
        $this->assertSame(self::berlin('2027-03-09 20:00'), (int) $this->reminder()->timeplanned);
        $this->assertCount(0, $this->run_at('2027-03-09 19:50'));
        $messages = $this->run_at('2027-03-09 20:00');
        $this->assertCount(1, $messages);
        $message = reset($messages);
        $this->assertSame(
            [$this->student->id, 'local_coursectrl', 'deadline_reminder', 1],
            [$message->useridto, $message->component, $message->eventtype, (int) $message->notification]
        );
        $this->assertStringContainsString('Quiz, one; two', $message->fullmessage);
        $this->assertStringContainsString('8:00 PM', $message->fullmessage, 'Time zone of the learner');
        $this->assertStringContainsString('#module-' . $this->quiz, $message->contexturl);
        // Every further run stays silent, also when the reminder is asked for again.
        $this->assertCount(0, $this->run_at('2027-03-09 20:10'));
        $this->assertSame('learner_done_noremind', $this->act(
            'remind',
            ['cmid' => $this->quiz, 'hours' => 24],
            '2027-03-09 21:00'
        )['message']);
        $this->assertCount(0, $this->run_at('2027-03-09 21:10'));
        // Three hours before is a new wish and still possible.
        $this->assertTrue($this->act('remind', ['cmid' => $this->quiz, 'hours' => 3], '2027-03-09 21:00')['ok']);
        $this->assertCount(1, $this->run_at('2027-03-10 17:00'));
        $this->assertCount(0, $this->run_at('2027-03-11 09:00'));
    }

    /**
     * What cannot be reminded of.
     */
    public function test_invalid_reminders(): void {
        $this->prepare();
        foreach (
            [['cmid' => $this->page, 'hours' => 24], ['cmid' => 999999, 'hours' => 24], ['cmid' => $this->quiz, 'hours' => 0],
            ['cmid' => $this->quiz, 'hours' => -5], ['cmid' => $this->quiz, 'hours' => 337]] as $data
        ) {
            $this->assertFalse($this->act('remind', $data)['ok'], json_encode($data));
        }
        $this->assertFalse($this->act('remind', ['cmid' => $this->quiz, 'hours' => 24], '2027-03-10 20:00')['ok'], 'Too late');
        $this->assertFalse($this->act('unknown')['ok']);
        set_config('reminderleads', '48, 2,abc,9999,2', 'local_coursectrl');
        $this->assertSame([48 * HOURSECS, 2 * HOURSECS], reminders::get_leads());
        set_config('reminderleads', '', 'local_coursectrl');
        $this->assertSame(reminders::DEFAULT_LEADS, reminders::get_leads());
    }

    /**
     * A moved deadline moves the reminder, also after a message was sent; an own override counts.
     */
    public function test_moved_deadline(): void {
        global $DB;
        $this->prepare();
        $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24]);
        $this->run_at('2027-03-01 11:00');
        // Earlier: the change is noticed with the next run, not only on the old date.
        $this->move_deadline(self::berlin('2027-03-04 12:00'));
        $this->assertSame(0, (int) $this->reminder()->timechecked);
        $this->assertCount(0, $this->run_at('2027-03-02 10:00'));
        $this->assertSame(self::berlin('2027-03-03 12:00'), (int) $this->reminder()->timeplanned);
        $this->assertCount(1, $this->run_at('2027-03-03 12:00'));
        // Later: a second message for the new date.
        $this->move_deadline(self::berlin('2027-03-20 12:00'));
        $this->assertCount(0, $this->run_at('2027-03-03 12:10'));
        $this->assertSame(reminders::ACTIVE, $this->reminder()->status);
        $this->assertCount(1, $this->run_at('2027-03-19 12:00'));
        // Extended for this learner only.
        $quizid = (int) get_coursemodule_from_id('quiz', $this->quiz)->instance;
        $DB->insert_record('quiz_overrides', (object) ['quiz' => $quizid, 'userid' => $this->student->id,
            'timeclose' => self::berlin('2027-03-25 12:00')]);
        reminders::recheck_course((int) $this->course->id);
        $this->run_at('2027-03-19 12:10');
        $this->assertSame(self::berlin('2027-03-24 12:00'), (int) $this->reminder()->timeplanned);
    }

    /**
     * Finished, hidden, or no longer enrolled: no message.
     */
    public function test_reminder_ends_with_its_reason(): void {
        global $DB;
        $this->prepare();
        $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24]);
        $completion = new \completion_info($this->course);
        $cm = get_fast_modinfo($this->course)->get_cm($this->quiz);
        $completion->update_state($cm, COMPLETION_COMPLETE, (int) $this->student->id);
        $this->assertCount(0, $this->run_at('2027-03-09 20:00'));
        $this->assertSame(reminders::DONE, $this->reminder()->status);
        // Opened again before the deadline: the reminder lives on.
        $completion->update_state($cm, COMPLETION_INCOMPLETE, (int) $this->student->id);
        $list = (new reminders())->get_for_user((int) $this->student->id, self::berlin('2027-03-09 20:30'));
        $this->assertSame([reminders::ACTIVE, 'Quiz, one; two'], [$list[0]->status, $list[0]->name]);

        set_coursemodule_visible($this->quiz, 0);
        rebuild_course_cache((int) $this->course->id, true);
        $this->assertCount(0, $this->run_at('2027-03-09 21:00'));
        $this->assertSame(reminders::GONE, $this->reminder()->status);
        $list = (new reminders())->get_for_user((int) $this->student->id, self::berlin('2027-03-09 21:30'));
        $this->assertSame('', $list[0]->name, 'A hidden activity is not named');

        $this->act('feedcreate', ['selection' => 'all']);
        enrol_get_plugin('manual')->unenrol_user(
            $DB->get_record('enrol', ['courseid' => $this->course->id, 'enrol' => 'manual'], '*', MUST_EXIST),
            (int) $this->student->id
        );
        $this->assertSame(0, $DB->count_records(reminders::TABLE) + $DB->count_records(calendar_feed::TABLE));
    }

    /**
     * Quiet hours: shortly before them; when they have begun, at their end; never after the deadline.
     */
    public function test_quiet_hours_and_clock_change(): void {
        $this->prepare('2027-03-29 08:00');
        time_preferences::from_array(['quietfrom' => 22 * 60, 'quietto' => 7 * 60])->save((int) $this->student->id);
        $planned = function (int $hours, string $now): string {
            $this->act('unremind', ['cmid' => $this->quiz]);
            $this->act('remind', ['cmid' => $this->quiz, 'hours' => $hours], $now);
            return (new \DateTimeImmutable('@' . $this->reminder()->timeplanned))
                ->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i');
        };
        // Three hours before 08:00 is 05:00: the evening before, in the night after the clock change.
        $this->assertSame('2027-03-28 21:59', $planned(3, '2027-03-20 10:00'));
        // 24 elapsed hours before.
        $this->assertSame('2027-03-28 08:00', $planned(24, '2027-03-20 10:00'));
        // Across the clock change of 28 March: 36 elapsed hours before is 19:00, not 20:00.
        $this->assertSame('2027-03-27 19:00', $planned(36, '2027-03-20 10:00'));
        // Asked for at night: at the end of the quiet hours.
        $this->assertSame('2027-03-29 07:00', $planned(3, '2027-03-28 23:00'));
        // The deadline comes before the quiet hours end: at the wanted time rather than never.
        $this->move_deadline(self::berlin('2027-03-29 06:00'));
        $this->assertSame('2027-03-29 03:00', $planned(3, '2027-03-28 23:00'));
    }

    /**
     * A failed delivery is tried again, but not forever; a broken course does not stop the others.
     */
    public function test_failures(): void {
        global $DB;
        $this->prepare();
        $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24]);
        $broken = new class extends learner_deadlines {
            /**
             * Fails for every course.
             *
             * @param int $courseid Course.
             * @param int $userid Learner.
             * @param int $now Time base.
             * @return array[]
             */
            public function get(int $courseid, int $userid, int $now): array {
                throw new \dml_exception('dmlreadexception');
            }
        };
        $numbers = (new reminders($broken))->process(self::berlin('2027-03-09 20:00'));
        $this->assertDebuggingCalled();
        $this->assertSame(1, $numbers['failed']);
        $this->assertSame(reminders::ACTIVE, $this->reminder()->status);
        $this->assertCount(1, $this->run_at('2027-03-09 20:10'));
        // The task runs and cleans up what is long over.
        $DB->set_field(reminders::TABLE, 'deadline', 1000);
        $this->expectOutputRegex('/reminders: \d+ checked, 0 sent, 0 failed/');
        (new \local_coursectrl\task\send_reminders())->execute();
        $this->assertSame(0, $DB->count_records(reminders::TABLE));
        $this->assertNotEmpty((new \local_coursectrl\task\send_reminders())->get_name());
    }

    /**
     * Notifications switched off by the site: three tries, then an honest state. The calendar does not depend on them,
     * and a new date is a new chance.
     */
    public function test_channel_not_available(): void {
        global $PAGE;
        $this->prepare();
        $now = self::berlin('2027-03-09 20:00');
        $token = $this->act('feedcreate', ['selection' => 'reminders'])['token'];
        $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24]);
        set_config('local_coursectrl_deadline_reminder_disable', 1, 'message');
        foreach ([1, 2, 3] as $try) {
            $this->assertSame(reminders::ACTIVE, $this->reminder()->status, "Before try $try");
            $this->assertSame(['checked' => 1, 'sent' => 0, 'failed' => 1], (new reminders())->process($now + $try * 600));
        }
        $this->assertSame([reminders::FAILED, 0], [$this->reminder()->status, (int) $this->reminder()->timesent]);
        $this->assertSame(['checked' => 0, 'sent' => 0, 'failed' => 0], (new reminders())->process($now + HOURSECS));
        $entry = current(self::parse((new calendar_feed())->serve($token, $now + HOURSECS)));
        $this->assertSame(['CONFIRMED', '-PT1440M'], [$entry['STATUS'], $entry['ALARM-TRIGGER']]);

        $this->setUser($this->student);
        $page = new learner_page((int) $this->course->id, (int) $this->student->id, '', null, $now + HOURSECS);
        $state = $page->export_for_template($PAGE->get_renderer('core'))['reminders'][0]['state'];
        $this->assertStringContainsString('could not be sent', $state);
        $this->setAdminUser();

        // Switched on again; the deadline moves, so the reminder is planned again and arrives.
        unset_config('local_coursectrl_deadline_reminder_disable', 'message');
        $this->move_deadline(self::berlin('2027-03-20 20:00'));
        $this->assertCount(0, $this->run_at('2027-03-10 10:00'));
        $this->assertCount(1, $this->run_at('2027-03-19 20:00'));
        $this->assertSame(reminders::SENT, $this->reminder()->status);
    }

    /**
     * Parse a calendar file into entries: unfolded, unescaped only where needed.
     *
     * @param string $ics File.
     * @return array[] UID => property => value.
     */
    private static function parse(string $ics): array {
        self::assertStringStartsWith("BEGIN:VCALENDAR\r\n", $ics);
        self::assertStringEndsWith("END:VCALENDAR\r\n", $ics);
        foreach (explode("\r\n", $ics) as $line) {
            // The library counts characters, not octets, and not the space of a continued line.
            self::assertLessThanOrEqual(76, \core_text::strlen($line), 'Lines are folded');
        }
        $events = [];
        $current = null;
        $alarm = false;
        foreach (explode("\r\n", preg_replace("/\r\n[ \t]/", '', $ics)) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $name = explode(';', $name)[0];
            if ($line === 'BEGIN:VEVENT') {
                $current = [];
            } else if ($line === 'END:VEVENT') {
                $events[$current['UID']] = $current;
                $current = null;
            } else if ($current !== null) {
                $alarm = $line === 'BEGIN:VALARM' ? true : ($line === 'END:VALARM' ? false : $alarm);
                $current[($alarm ? 'ALARM-' : '') . $name] = $value;
            }
        }
        return $events;
    }

    /**
     * The file: stable identity, times in UTC, alarm of the reminder, no results.
     */
    public function test_calendar_file(): void {
        $this->prepare('2027-07-10 20:00');
        \grade_item::fetch(['itemmodule' => 'quiz', 'courseid' => $this->course->id])
            ->update_final_grade((int) $this->student->id, 37.5);
        $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24]);
        $winter = (int) $this->getDataGenerator()->create_module('assign', ['course' => $this->course->id,
            'name' => str_repeat('Über lange Wörter ', 8), 'duedate' => self::berlin('2027-01-20 20:00')])->cmid;
        $now = self::berlin('2027-01-10 10:00');
        $feed = new calendar_feed();
        $ics = $feed->build((int) $this->student->id, (int) $this->course->id, calendar_feed::SELECT_ALL, $now);
        $events = array_values(self::parse($ics));
        $this->assertCount(2, $events);
        [$first, $second] = $events;
        $this->assertStringContainsString('-' . $winter . '@', $first['UID']);
        // Winter and summer time: 20:00 in Berlin is 19:00 and 18:00 UTC.
        $this->assertSame(['20270120T184500Z', '20270120T190000Z'], [$first['DTSTART'], $first['DTEND']]);
        $this->assertSame(['20270710T174500Z', '20270710T180000Z'], [$second['DTSTART'], $second['DTEND']]);
        $this->assertSame('Deadline: Quiz\, one\; two (M1)', $second['SUMMARY']);
        $this->assertSame(['CONFIRMED', '0', 'PRIVATE', '-PT1440M', 'DISPLAY'], [$second['STATUS'], $second['SEQUENCE'],
            $second['CLASS'], $second['ALARM-TRIGGER'], $second['ALARM-ACTION']]);
        $this->assertStringContainsString('#module-' . $this->quiz, $second['DESCRIPTION']);
        $this->assertArrayNotHasKey('ALARM-TRIGGER', $first);
        $this->assertDoesNotMatchRegularExpression('/37[.,]5/', $ics, 'No grade');

        $ics = $feed->build((int) $this->student->id, (int) $this->course->id, calendar_feed::SELECT_REMINDERS, $now);
        $chosen = self::parse($ics);
        $this->assertSame([$second['UID']], array_keys($chosen));
    }

    /**
     * Changes: a new sequence number for a new date, a cancellation for what is gone, and back again.
     */
    public function test_updates_and_cancellation(): void {
        global $DB;
        $this->prepare();
        $entry = function (string $now): array {
            $ics = (new calendar_feed())->build((int) $this->student->id, 0, calendar_feed::SELECT_ALL, self::berlin($now));
            $events = self::parse($ics);
            $this->assertLessThanOrEqual(1, count($events));
            return reset($events) ?: [];
        };
        $first = $entry('2027-03-01 10:00');
        $again = $entry('2027-03-01 11:00');
        $this->assertSame('0', $again['SEQUENCE']);
        $this->assertSame([$first['UID'], $first['LAST-MODIFIED']], [$again['UID'], $again['LAST-MODIFIED']]);
        $this->move_deadline(self::berlin('2027-03-15 20:00'));
        $moved = $entry('2027-03-02 10:00');
        $this->assertSame([$first['UID'], '1', '20270315T190000Z'], [$moved['UID'], $moved['SEQUENCE'], $moved['DTEND']]);
        $this->assertSame('20270302T090000Z', $moved['LAST-MODIFIED']);
        set_coursemodule_visible($this->quiz, 0);
        rebuild_course_cache((int) $this->course->id, true);
        $gone = $entry('2027-03-03 10:00');
        $this->assertSame(
            [$first['UID'], '2', 'CANCELLED', 'Deadline dropped'],
            [$gone['UID'], $gone['SEQUENCE'], $gone['STATUS'], $gone['SUMMARY']],
            'A hidden activity is not named'
        );
        set_coursemodule_visible($this->quiz, 1);
        rebuild_course_cache((int) $this->course->id, true);
        $this->assertSame(['3', 'CONFIRMED'], array_values(array_intersect_key(
            $entry('2027-03-04 10:00'),
            ['SEQUENCE' => 1, 'STATUS' => 1]
        )));
        // The deadline passes: the entry stays unchanged for a while and disappears later.
        $this->assertSame('3', $entry('2027-03-16 10:00')['SEQUENCE']);
        $this->assertSame([], $entry('2027-05-01 10:00'));
        calendar_feed::purge(self::berlin('2027-05-01 10:00'));
        $this->assertSame(0, $DB->count_records(calendar_feed::ITEMS));
    }

    /**
     * Address of a feed: random, stored as a hash, limited, revocable, and always the same refusal.
     */
    public function test_feed_address(): void {
        global $DB;
        $this->prepare();
        $now = self::berlin('2027-03-01 10:00');
        $token = $this->act('feedcreate', ['selection' => 'all', 'scope' => 'course'])['token'];
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{48}$/', $token);
        $row = $DB->get_record(calendar_feed::TABLE, []);
        $this->assertStringNotContainsString($token, json_encode($row));
        $this->assertStringNotContainsString($token, json_encode(calendar_feed::get_for_user((int) $this->student->id, $now)));
        $feed = new calendar_feed();
        $this->assertCount(1, self::parse($feed->serve($token, $now)));
        $this->assertGreaterThan(0, (int) $DB->get_field(calendar_feed::TABLE, 'timeused', []));
        foreach (['', 'x', $token . "\n", strrev($token), $row->tokenhash, substr($token, 0, 47)] as $wrong) {
            $this->assertNull($feed->serve($wrong, $now));
        }
        $this->assertNull($feed->serve($token, $now + calendar_feed::LIFETIME), 'Expired');

        // Someone else cannot revoke it; the owner can.
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        calendar_feed::revoke((int) $row->id, (int) $other->id);
        $this->assertNotNull((new calendar_feed())->serve($token, $now));
        // A suspended account or lost permission closes the feed.
        $DB->set_field('user', 'suspended', 1, ['id' => $this->student->id]);
        $this->assertNull((new calendar_feed())->serve($token, $now));
        $DB->set_field('user', 'suspended', 0, ['id' => $this->student->id]);
        // So does an account that may no longer sign in.
        $DB->set_field('user', 'auth', 'nologin', ['id' => $this->student->id]);
        $this->assertNull((new calendar_feed())->serve($token, $now));
        $DB->set_field('user', 'auth', 'manual', ['id' => $this->student->id]);
        $this->assertNotNull((new calendar_feed())->serve($token, $now));
        $role = (int) $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability(
            'local/coursectrl:viewownrecommendations',
            CAP_PROHIBIT,
            $role,
            \context_course::instance($this->course->id)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertNull((new calendar_feed())->serve($token, $now));
        unassign_capability('local/coursectrl:viewownrecommendations', $role, \context_course::instance($this->course->id)->id);
        accesslib_clear_all_caches_for_unit_testing();
        $this->act('feedrevoke', ['value' => (int) $row->id]);
        $this->assertNull((new calendar_feed())->serve($token, $now));

        for ($i = 0; $i < calendar_feed::MAX_FEEDS; $i++) {
            $this->assertTrue($this->act('feedcreate')['ok']);
        }
        $this->assertSame('learner_done_nofeed', $this->act('feedcreate')['message']);
    }

    /**
     * While another device creates a subscription none is added: both would count the same number.
     */
    public function test_simultaneous_subscriptions_keep_the_limit(): void {
        global $CFG, $DB;
        $this->prepare();
        // Behaves like a second process that holds the lock; the locks of PostgreSQL are re-entrant.
        $CFG->lock_factory = '\\core\\lock\\db_record_lock_factory';
        $held = \core\lock\lock_config::get_lock_factory(calendar_feed::LOCK)->get_lock('user_' . $this->student->id, 0);
        try {
            $this->assertSame('learner_done_nofeed', $this->act('feedcreate')['message']);
        } finally {
            $held->release();
        }
        $this->assertSame(0, $DB->count_records(calendar_feed::TABLE));
        $this->assertTrue($this->act('feedcreate')['ok']);
    }

    /**
     * A feed holds the deadlines of its owner and its course only.
     */
    public function test_feed_scope(): void {
        global $DB;
        $this->prepare();
        $gen = $this->getDataGenerator();
        $second = $gen->create_course(['shortname' => 'M2']);
        $gen->enrol_user($this->student->id, $second->id, 'student');
        $due = self::berlin('2027-03-05 12:00');
        $gen->create_module('assign', ['course' => $second->id, 'name' => 'Other', 'duedate' => $due]);
        $foreign = $gen->create_course();
        $gen->create_module('assign', ['course' => $foreign->id, 'name' => 'Foreign', 'duedate' => $due]);
        $now = self::berlin('2027-03-01 10:00');
        $one = (new calendar_feed())->serve($this->act('feedcreate', ['selection' => 'all'])['token'], $now);
        $all = (new calendar_feed())->serve($this->act('feedcreate', ['selection' => 'all', 'scope' => 'all'])['token'], $now);
        $this->assertStringNotContainsString('Other', $one);
        $this->assertStringContainsString('Other', $all);
        $this->assertStringNotContainsString('Foreign', $all);
        $this->assertNull((new calendar_feed())->create((int) $this->student->id, (int) $foreign->id, 'all', $now));
        delete_course($second, false);
        $this->assertSame(0, $DB->count_records(calendar_feed::ITEMS, ['courseid' => $second->id]));
    }

    /**
     * Actions for today and single days, only with valid dates.
     */
    public function test_day_actions(): void {
        $this->prepare();
        $userid = (int) $this->student->id;
        $this->assertSame('learner_done_notoday', $this->act('notoday')['message']);
        $this->assertTrue($this->act('exception', ['date' => '2027-03-05', 'kind' => 'prefer'])['ok']);
        foreach (['2027-02-28', '2027-02-30', 'tomorrow', ''] as $date) {
            $this->assertFalse($this->act('exception', ['date' => $date, 'kind' => 'avoid'])['ok'], $date);
        }
        $this->assertSame(['2027-03-01' => 'avoid', '2027-03-05' => 'prefer'], time_preferences::load($userid)->exceptions);
        $this->act('exception', ['date' => '2027-03-05', 'kind' => 'flexible']);
        $this->assertSame(['2027-03-01' => 'avoid'], time_preferences::load($userid)->exceptions);
        // Just before midnight in Berlin it is still the same day there, whatever the server thinks.
        $late = new learner_actions((int) $this->course->id, $userid, self::berlin('2027-03-01 23:59'));
        $this->assertSame('2027-03-01', $late->today());
        $this->assertFalse($this->act('aside', ['cmid' => 999999])['ok']);
        foreach (
            [['aside', ['cmid' => $this->quiz]], ['short', ['value' => 1]], ['goal', ['value' => 7]], ['short', ['value' => 0]],
            ['clearaside', []]] as [$action, $data]
        ) {
            $result = $this->act($action, $data);
            $this->assertTrue($result['ok']);
            $this->assertTrue(get_string_manager()->string_exists($result['message'], 'local_coursectrl'));
        }
        $this->assertSame(7, (new course_choices((int) $this->course->id, $userid))->get_goal());
    }

    /**
     * The page shows the learner's own data; the address of a feed only right after its creation.
     */
    public function test_page(): void {
        global $PAGE;
        $this->prepare();
        $this->act('remind', ['cmid' => $this->quiz, 'hours' => 24]);
        $token = $this->act('feedcreate', ['selection' => 'all'])['token'];
        $this->act('exception', ['date' => '2027-03-05', 'kind' => 'avoid']);
        $this->setUser($this->student);
        $renderer = $PAGE->get_renderer('core');
        $now = self::berlin('2027-03-01 12:00');
        $page = new learner_page((int) $this->course->id, (int) $this->student->id, '<form></form>', $token, $now);
        $html = $renderer->render_from_template('local_coursectrl/learner', $page->export_for_template($renderer));
        $this->assertStringContainsString($token, $html);
        $this->assertStringContainsString('planned for', $html);
        $page = new learner_page((int) $this->course->id, (int) $this->student->id, '', null, $now);
        $context = $page->export_for_template($renderer);
        $this->assertNull($context['newfeed']);
        $this->assertCount(1, $context['feeds']);
        $this->assertFalse($context['haspossible'], 'The only deadline has a reminder already');
        $this->assertSame('Friday, 5 March 2027', $context['exceptions'][0]['label']);
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($other);
        $context = (new learner_page((int) $this->course->id, (int) $other->id, '', null, $now))->export_for_template($renderer);
        $this->assertSame([[], [], []], [$context['reminders'], $context['feeds'], $context['exceptions']]);
        $this->assertTrue($context['haspossible']);
    }

    /**
     * Privacy: everything is exported and deleted, for one learner, a list, and a course.
     */
    public function test_privacy(): void {
        global $DB;
        $this->prepare();
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $now = self::berlin('2027-03-01 10:00');
        $fill = function (int $userid) use ($now): void {
            $actions = new learner_actions((int) $this->course->id, $userid, $now);
            $actions->execute('remind', ['cmid' => $this->quiz, 'hours' => 24]);
            $actions->execute('feedcreate', ['scope' => 'all']);
            $actions->execute('feedcreate', []);
            $actions->execute('goal', ['value' => 7]);
            $actions->execute('notoday', []);
            (new calendar_feed())->build($userid, (int) $this->course->id, 'all', $now);
        };
        $fill((int) $this->student->id);
        $fill((int) $other->id);
        $coursecontext = \context_course::instance($this->course->id);
        $usercontext = \context_user::instance($this->student->id);
        $contexts = provider::get_contexts_for_userid((int) $this->student->id)->get_contextids();
        $this->assertEqualsCanonicalizing([$coursecontext->id, $usercontext->id], $contexts);
        $userlist = new userlist($coursecontext, 'local_coursectrl');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing([$this->student->id, $other->id], $userlist->get_userids());
        $userlist = new userlist($usercontext, 'local_coursectrl');
        provider::get_users_in_context($userlist);
        $this->assertEquals([$this->student->id], $userlist->get_userids());

        $this->export_context_data_for_user((int) $this->student->id, $coursecontext, 'local_coursectrl');
        $writer = $this->test_writer($coursecontext);
        foreach (['reminders', 'feeds', 'feeditems'] as $path) {
            $data = $writer->get_data([get_string('privacy:path:' . $path, 'local_coursectrl')]);
            $this->assertCount(1, $data->entries, $path);
            $this->assertStringNotContainsString('tokenhash', json_encode($data));
        }
        provider::export_user_preferences((int) $this->student->id);
        $preferences = (array) $this->test_writer(\context_system::instance())->get_user_preferences('local_coursectrl');
        $this->assertArrayHasKey(time_preferences::PREFERENCE, $preferences);
        $this->assertArrayHasKey(course_choices::PREFIX . $this->course->id, $preferences);

        $contextlist = new approved_contextlist(\core_user::get_user($this->student->id), 'local_coursectrl', $contexts);
        provider::delete_data_for_user($contextlist);
        $tables = [reminders::TABLE, calendar_feed::TABLE, calendar_feed::ITEMS];
        foreach ($tables as $table) {
            $this->assertFalse($DB->record_exists($table, ['userid' => $this->student->id]), $table);
            $this->assertTrue($DB->record_exists($table, ['userid' => $other->id]), $table);
        }
        $names = array_column($DB->get_records('user_preferences', ['userid' => $this->student->id]), 'name');
        $this->assertSame([], preg_grep('/^local_coursectrl/', $names));
        provider::delete_data_for_users(new approved_userlist($coursecontext, 'local_coursectrl', [$other->id]));
        $this->assertSame(1, $DB->count_records(calendar_feed::TABLE), 'The feed of all courses belongs to the user context');
        provider::delete_data_for_all_users_in_context(\context_user::instance($other->id));
        $this->assertSame(0, $DB->count_records(calendar_feed::TABLE));
        $fill((int) $other->id);
        provider::delete_data_for_all_users_in_context($coursecontext);
        $this->assertSame(0, $DB->count_records(reminders::TABLE));
        $this->assertFalse($DB->record_exists('user_preferences', ['name' => course_choices::PREFIX . $this->course->id]));
    }

    /**
     * The privacy test content writer for a context.
     *
     * @param \context $context Context.
     * @return \core_privacy\tests\request\content_writer
     */
    private function test_writer(\context $context): \core_privacy\tests\request\content_writer {
        $writer = writer::with_context($context);
        if (!$writer instanceof \core_privacy\tests\request\content_writer) {
            throw new \coding_exception('privacy tests require the test content writer');
        }
        return $writer;
    }
}
