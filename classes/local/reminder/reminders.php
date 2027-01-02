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
 * Reminders a learner set for own deadlines (issue #60, Learn Tip #10).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\reminder;

use local_coursectrl\local\error_policy;
use local_coursectrl\local\learner\time_preferences;

/**
 * One reminder per learner and activity, only when the learner asks for it.
 *
 * States: active (planned), sent, failed (Moodle did not take the message, e.g. because it is switched off),
 * done (activity finished, no message), gone (activity or access lost, or no deadline any more). A deadline
 * that moves later makes a sent or failed reminder active again; one that moves earlier changes the planned
 * time. The message is sent at most once per deadline.
 */
class reminders {
    /** @var string Table. */
    public const TABLE = 'local_coursectrl_reminder';

    /** @var string Planned. */
    public const ACTIVE = 'active';

    /** @var string Sent for the current deadline. */
    public const SENT = 'sent';

    /** @var string Moodle did not take the message, also not when it was tried again. */
    public const FAILED = 'failed';

    /** @var string The activity is finished. */
    public const DONE = 'done';

    /** @var string There is nothing to remind of any more. */
    public const GONE = 'gone';

    /** @var int Longest lead time (two weeks). */
    public const MAX_LEAD = 14 * DAYSECS;

    /** @var int[] Lead times offered unless configured otherwise. */
    public const DEFAULT_LEADS = [DAYSECS, 3 * HOURSECS];

    /** @var int Failed deliveries before a reminder is given up. */
    private const MAX_ATTEMPTS = 3;

    /** @var learner_deadlines Deadlines. */
    private learner_deadlines $deadlines;

    /**
     * Constructor.
     *
     * @param learner_deadlines|null $deadlines Deadlines (tests).
     */
    public function __construct(?learner_deadlines $deadlines = null) {
        $this->deadlines = $deadlines ?? new learner_deadlines();
    }

    /**
     * Lead times offered to learners.
     *
     * @return int[] Seconds, longest first.
     */
    public static function get_leads(): array {
        $setting = get_config('local_coursectrl', 'reminderleads');
        $leads = [];
        foreach (explode(',', (string) $setting) as $hours) {
            $seconds = (int) trim($hours) * HOURSECS;
            if ($seconds > 0 && $seconds <= self::MAX_LEAD) {
                $leads[] = $seconds;
            }
        }
        $leads = array_values(array_unique($leads)) ?: self::DEFAULT_LEADS;
        rsort($leads);
        return $leads;
    }

    /**
     * Set or change the reminder of an activity.
     *
     * @param int $courseid Course.
     * @param int $cmid Activity.
     * @param int $userid Learner.
     * @param int $lead Seconds before the deadline.
     * @param int $now Time base.
     * @return bool False when the activity has no future deadline for the learner or the lead time is invalid.
     */
    public function set(int $courseid, int $cmid, int $userid, int $lead, int $now): bool {
        global $DB;
        $deadline = $this->deadlines->get($courseid, $userid, $now)[$cmid] ?? null;
        if ($lead <= 0 || $lead > self::MAX_LEAD || $deadline === null || $deadline['deadline'] === null || $deadline['done']) {
            return false;
        }
        $record = $DB->get_record(self::TABLE, ['userid' => $userid, 'cmid' => $cmid]);
        $data = ['userid' => $userid, 'courseid' => $courseid, 'cmid' => $cmid, 'leadtime' => $lead,
            'deadline' => $deadline['deadline'], 'timeplanned' => $this->plan($userid, $deadline['deadline'], $lead, $now),
            'status' => self::ACTIVE, 'attempts' => 0, 'timesent' => 0, 'timechecked' => $now, 'timemodified' => $now];
        if ($record) {
            if ($record->status === self::SENT && (int) $record->deadline === $deadline['deadline']) {
                // Asking again after the message was sent plans a new one only if there is still time for it.
                $data['timesent'] = (int) $record->timesent;
                if ($deadline['deadline'] - $lead <= $now) {
                    return false;
                }
            }
            $DB->update_record(self::TABLE, (object) ($data + ['id' => $record->id]));
        } else {
            $DB->insert_record(self::TABLE, (object) ($data + ['timecreated' => $now]));
        }
        return true;
    }

    /**
     * Remove a reminder of the learner.
     *
     * @param int $cmid Activity.
     * @param int $userid Learner.
     */
    public function remove(int $cmid, int $userid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['userid' => $userid, 'cmid' => $cmid]);
    }

    /**
     * Reminders of the learner, checked against the current deadlines.
     *
     * @param int $userid Learner.
     * @param int $now Time base.
     * @param int $courseid Only this course, 0 for all.
     * @return \stdClass[] Records with name and course, by planned time.
     */
    public function get_for_user(int $userid, int $now, int $courseid = 0): array {
        global $DB;
        $result = [];
        $conditions = ['userid' => $userid] + ($courseid > 0 ? ['courseid' => $courseid] : []);
        foreach ($DB->get_records(self::TABLE, $conditions, 'timeplanned, id') as $record) {
            $record = $this->refresh($record, $now);
            $deadline = $this->deadlines->get((int) $record->courseid, $userid, $now)[(int) $record->cmid] ?? null;
            // An activity that disappeared is not named any more.
            $record->name = $deadline['name'] ?? '';
            $record->course = $deadline['course'] ?? '';
            $record->url = $deadline['url'] ?? '';
            $result[] = $record;
        }
        return $result;
    }

    /**
     * Mark the reminders of a course for a new check, after its dates may have changed.
     *
     * @param int $courseid Course.
     */
    public static function recheck_course(int $courseid): void {
        global $DB;
        $DB->set_field(self::TABLE, 'timechecked', 0, ['courseid' => $courseid]);
    }

    /**
     * Send what is due and check what may have changed.
     *
     * @param int $now Time base.
     * @param int $limit Most reminders handled in one run.
     * @return int[] Numbers: checked, sent, failed.
     */
    public function process(int $now, int $limit = 500): array {
        global $DB;
        $numbers = ['checked' => 0, 'sent' => 0, 'failed' => 0];
        $records = $DB->get_records_select(
            self::TABLE,
            '(status = :active AND (timeplanned <= :now OR timechecked < :stale))
                OR (status IN (:sent, :failed) AND timechecked = 0)',
            ['active' => self::ACTIVE, 'sent' => self::SENT, 'failed' => self::FAILED, 'now' => $now,
                'stale' => $now - DAYSECS],
            'timeplanned, id',
            '*',
            0,
            $limit
        );
        foreach ($records as $record) {
            try {
                $record = $this->refresh($record, $now);
                $numbers['checked']++;
                if ($record->status === self::ACTIVE && (int) $record->timeplanned <= $now) {
                    $numbers[$this->send($record, $now) ? 'sent' : 'failed']++;
                }
            } catch (\Throwable $e) {
                // One broken course must not stop the reminders of all others.
                $numbers['failed']++;
                $DB->set_field(self::TABLE, 'timechecked', $now, ['id' => $record->id]);
                debugging('local_coursectrl reminder ' . $record->id . ' failed: ' . error_policy::describe($e), DEBUG_DEVELOPER);
            }
        }
        return $numbers;
    }

    /**
     * Compare a reminder with the current deadline and store what changed.
     *
     * @param \stdClass $record Reminder.
     * @param int $now Time base.
     * @return \stdClass
     */
    private function refresh(\stdClass $record, int $now): \stdClass {
        global $DB;
        $current = $this->deadlines->get((int) $record->courseid, (int) $record->userid, $now)[(int) $record->cmid] ?? null;
        $before = clone $record;
        if ($current === null || ($current['deadline'] === null && (int) $record->deadline > $now)) {
            $record->status = self::GONE;
        } else if ($current['done']) {
            $record->status = self::DONE;
        } else if ($current['deadline'] !== null && $current['deadline'] !== (int) $record->deadline) {
            // The deadline moved: plan again, also when the message for the old one was already sent.
            $record->deadline = $current['deadline'];
            $record->status = self::ACTIVE;
            $record->attempts = 0;
        } else if ($record->status === self::ACTIVE && (int) $record->deadline <= $now) {
            $record->status = self::GONE;
        } else if (in_array($record->status, [self::DONE, self::GONE], true) && (int) $record->deadline > $now) {
            $record->status = self::ACTIVE;
        }
        if ($record->status === self::ACTIVE) {
            $record->timeplanned = $this->plan((int) $record->userid, (int) $record->deadline, (int) $record->leadtime, $now);
        }
        if ($before != $record || (int) $record->timechecked !== $now) {
            $record->timechecked = $now;
            $DB->update_record(self::TABLE, $record);
        }
        return $record;
    }

    /**
     * When to send: the lead time before the deadline, moved out of the quiet hours.
     *
     * A time within the quiet hours moves forward to their beginning, so the message is never late.
     * If that has passed already, it waits for their end, unless the deadline would come first.
     *
     * @param int $userid Learner.
     * @param int $deadline Deadline.
     * @param int $lead Seconds before it.
     * @param int $now Time base.
     * @return int
     */
    private function plan(int $userid, int $deadline, int $lead, int $now): int {
        $time = max($now, $deadline - $lead);
        $preferences = time_preferences::load($userid);
        if ($preferences->quietfrom === null) {
            return $time;
        }
        $timezone = \core_date::get_user_timezone_object(\core_user::get_user($userid, '*', MUST_EXIST));
        $local = (new \DateTimeImmutable('@' . $time))->setTimezone($timezone);
        if (!$preferences->is_quiet(60 * (int) $local->format('G') + (int) $local->format('i'))) {
            return $time;
        }
        $start = $local->setTime(intdiv($preferences->quietfrom, 60), $preferences->quietfrom % 60);
        $start = $start > $local ? $start->modify('-1 day') : $start;
        if ($start->getTimestamp() > $now) {
            // The last minute before the quiet hours.
            return $start->getTimestamp() - MINSECS;
        }
        $end = $local->setTime(intdiv($preferences->quietto, 60), $preferences->quietto % 60);
        $end = $end <= $local ? $end->modify('+1 day') : $end;
        return $end->getTimestamp() < $deadline ? $end->getTimestamp() : $time;
    }

    /**
     * Send the message of one reminder through Moodle's notifications.
     *
     * The state changes before the message leaves: after a crash it is lost rather than sent twice.
     *
     * @param \stdClass $record Reminder.
     * @param int $now Time base.
     * @return bool
     */
    private function send(\stdClass $record, int $now): bool {
        global $DB;
        $record->status = self::SENT;
        $record->timesent = $now;
        $record->attempts = (int) $record->attempts + 1;
        $DB->update_record(self::TABLE, $record);
        $user = \core_user::get_user((int) $record->userid, '*', MUST_EXIST);
        $deadline = $this->deadlines->get((int) $record->courseid, (int) $record->userid, $now)[(int) $record->cmid];

        $language = force_current_language($user->lang);
        try {
            $a = (object) ['name' => $deadline['name'], 'course' => $deadline['course'], 'date' => userdate(
                (int) $record->deadline,
                get_string('strftimedaydatetime', 'core_langconfig'),
                \core_date::get_user_timezone($user)
            )];
            $text = get_string('reminder_message', 'local_coursectrl', $a);
            $subject = get_string('reminder_subject', 'local_coursectrl', $a);
            $message = new \core\message\message();
            $fields = [
                'component' => 'local_coursectrl',
                'name' => 'deadline_reminder',
                'userfrom' => \core_user::get_noreply_user(),
                'userto' => $user,
                'notification' => 1,
                'courseid' => (int) $record->courseid,
                'subject' => $subject,
                'fullmessage' => $text,
                'fullmessageformat' => FORMAT_PLAIN,
                'fullmessagehtml' => \html_writer::tag('p', s($text)),
                'smallmessage' => $subject,
                'contexturl' => $deadline['url'],
                'contexturlname' => $deadline['name'],
            ];
            foreach ($fields as $field => $value) {
                // The class keeps its fields private and takes them through this method.
                $message->__set($field, $value);
            }
            $sent = (bool) message_send($message);
        } finally {
            force_current_language($language);
        }
        if (!$sent) {
            // Never called "sent": the learner should know that this channel did not work.
            $status = $record->attempts < self::MAX_ATTEMPTS ? self::ACTIVE : self::FAILED;
            $DB->update_record(self::TABLE, (object) ['id' => $record->id, 'status' => $status, 'timesent' => 0]);
        }
        return $sent;
    }

    /**
     * Delete reminders whose deadline is long over.
     *
     * @param int $before Time.
     */
    public static function purge(int $before): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'deadline < ?', [$before]);
    }
}
