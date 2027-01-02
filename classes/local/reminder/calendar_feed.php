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
 * Calendar feeds of a learner's deadlines (issue #60).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\reminder;

/**
 * Subscriptions and the .ics file.
 *
 * A feed address is a secret: 48 random characters, stored only as a hash, shown once, limited to
 * one learner, a scope (one course or all, all deadlines or only those with a reminder) and a time
 * (180 days), and revocable. Calendar programs send it with every request, so it can appear in the log
 * of this web server; it is never part of a page after creation, a referrer or a Moodle log.
 */
class calendar_feed {
    /** @var string Table of the subscriptions. */
    public const TABLE = 'local_coursectrl_feed';

    /** @var string Table of the published entries (sequence and cancellation). */
    public const ITEMS = 'local_coursectrl_feeditem';

    /** @var int Life of a subscription. */
    public const LIFETIME = 180 * DAYSECS;

    /** @var int Most subscriptions of one learner. */
    public const MAX_FEEDS = 5;

    /** @var string Lock type: one new subscription of a learner at a time. */
    public const LOCK = 'local_coursectrl_feed';

    /** @var int Seconds to wait for it. */
    private const LOCK_WAIT = 5;

    /** @var string All deadlines of the scope. */
    public const SELECT_ALL = 'all';

    /** @var string Only deadlines the learner set a reminder for (default). */
    public const SELECT_REMINDERS = 'reminders';

    /** @var int Cancelled and past entries stay in the feed for this long. */
    private const KEEP = 30 * DAYSECS;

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
     * Create a subscription.
     *
     * @param int $userid Learner.
     * @param int $courseid Course, 0 for all courses.
     * @param string $selection SELECT_*.
     * @param int $now Time base.
     * @return string|null The secret, to be shown once; null when not permitted or too many exist.
     */
    public function create(int $userid, int $courseid, string $selection, int $now): ?string {
        global $DB;
        if ($courseid > 0 && !$this->deadlines->has_access($courseid, $userid)) {
            return null;
        }
        // Requests from two devices at once must not count the same number and both add one.
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK)->get_lock('user_' . $userid, self::LOCK_WAIT);
        if (!$lock) {
            return null;
        }
        try {
            if ($DB->count_records_select(self::TABLE, 'userid = ? AND timeexpires > ?', [$userid, $now]) >= self::MAX_FEEDS) {
                return null;
            }
            $token = random_string(48);
            $DB->insert_record(self::TABLE, (object) [
                'userid' => $userid,
                'courseid' => $courseid,
                'selection' => $selection === self::SELECT_ALL ? self::SELECT_ALL : self::SELECT_REMINDERS,
                'tokenhash' => self::hash($token),
                'timecreated' => $now,
                'timeexpires' => $now + self::LIFETIME,
                'timeused' => 0,
            ]);
        } finally {
            $lock->release();
        }
        return $token;
    }

    /**
     * Valid subscriptions of a learner, without any secret.
     *
     * @param int $userid Learner.
     * @param int $now Time base.
     * @return \stdClass[]
     */
    public static function get_for_user(int $userid, int $now): array {
        global $DB;
        return array_values($DB->get_records_select(
            self::TABLE,
            'userid = ? AND timeexpires > ?',
            [$userid, $now],
            'timecreated, id',
            'id, courseid, selection, timecreated, timeexpires, timeused'
        ));
    }

    /**
     * Revoke a subscription of the learner; its address stops working at once.
     *
     * @param int $id Subscription.
     * @param int $userid Learner.
     */
    public static function revoke(int $id, int $userid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['id' => $id, 'userid' => $userid]);
    }

    /**
     * Answer a request of a calendar program.
     *
     * @param string $token Secret from the address.
     * @param int $now Time base.
     * @return string|null Calendar file; null for every kind of invalid address, without a difference.
     */
    public function serve(string $token, int $now): ?string {
        global $DB;
        if (!preg_match('/^[A-Za-z0-9]{48}\z/', $token)) {
            return null;
        }
        $feed = $DB->get_record(self::TABLE, ['tokenhash' => self::hash($token)]);
        if (!$feed || (int) $feed->timeexpires <= $now) {
            return null;
        }
        $user = \core_user::get_user((int) $feed->userid);
        if (!$user || $user->deleted || $user->suspended || !$user->confirmed) {
            return null;
        }
        if ((int) $feed->courseid > 0 && !$this->deadlines->has_access((int) $feed->courseid, (int) $feed->userid)) {
            return null;
        }
        // Day of the last use only, so that the learner can recognise a feed nobody uses.
        $today = usergetmidnight($now, $user->timezone);
        if ((int) $feed->timeused !== $today) {
            $DB->set_field(self::TABLE, 'timeused', $today, ['id' => $feed->id]);
        }
        $language = force_current_language($user->lang);
        try {
            return $this->build((int) $feed->userid, (int) $feed->courseid, $feed->selection, $now);
        } finally {
            force_current_language($language);
        }
    }

    /**
     * Build the calendar file.
     *
     * @param int $userid Learner.
     * @param int $courseid Course, 0 for all.
     * @param string $selection SELECT_*.
     * @param int $now Time base.
     * @return string
     */
    public function build(int $userid, int $courseid, string $selection, int $now): string {
        global $CFG, $DB;
        require_once($CFG->libdir . '/bennu/bennu.inc.php');
        $courseids = $courseid > 0 ? [$courseid] : $this->deadlines->get_courseids($userid);
        $leads = $DB->get_records_menu(reminders::TABLE, ['userid' => $userid], '', 'cmid, leadtime');
        $items = $this->sync($userid, $courseids, $now);

        $calendar = new \iCalendar();
        self::set($calendar, 'method', 'PUBLISH');
        self::set($calendar, 'prodid', '-//local_coursectrl//CourseCtrl//EN');
        self::set($calendar, 'x-wr-calname', get_string('feed_name', 'local_coursectrl'));
        $host = parse_url($CFG->wwwroot, PHP_URL_HOST) ?: 'localhost';
        foreach ($items as $item) {
            if ($selection !== self::SELECT_ALL && !isset($leads[$item->cmid]) && !$item->cancelled) {
                continue;
            }
            $deadline = $this->deadlines->get((int) $item->courseid, $userid, $now)[(int) $item->cmid] ?? null;
            $event = new \iCalendar_event();
            // The same entry in every feed and file of the learner, so that programs recognise it.
            self::set($event, 'uid', 'coursectrl-' . $userid . '-' . $item->cmid . '@' . $host);
            self::set($event, 'sequence', (int) $item->sequence);
            self::set($event, 'dtstamp', \Bennu::timestamp_to_datetime($now));
            self::set($event, 'last-modified', \Bennu::timestamp_to_datetime((int) $item->timemodified));
            // Coordinated universal time: the instant is the same in every time zone and season. The entry
            // ends with the deadline.
            self::set($event, 'dtstart', \Bennu::timestamp_to_datetime((int) $item->deadline - 15 * MINSECS));
            self::set($event, 'dtend', \Bennu::timestamp_to_datetime((int) $item->deadline));
            self::set($event, 'class', 'PRIVATE');
            self::set($event, 'transp', 'TRANSPARENT');
            if ($item->cancelled || $deadline === null) {
                self::set($event, 'status', 'CANCELLED');
                self::set($event, 'summary', get_string('feed_cancelled', 'local_coursectrl'));
            } else {
                self::set($event, 'status', 'CONFIRMED');
                self::set($event, 'summary', get_string('feed_summary', 'local_coursectrl', (object) $deadline));
                // The link is part of the text: Moodle's calendar library refuses https in the URL property.
                self::set($event, 'description', get_string('feed_description', 'local_coursectrl') . "\n" . $deadline['url']);
                if (isset($leads[$item->cmid]) && (int) $item->deadline > $now) {
                    $alarm = new \iCalendar_alarm();
                    self::set($alarm, 'description', get_string('feed_summary', 'local_coursectrl', (object) $deadline));
                    self::set($alarm, 'action', 'DISPLAY');
                    self::set($alarm, 'trigger', '-PT' . intdiv((int) $leads[$item->cmid], MINSECS) . 'M');
                    $event->add_component($alarm);
                }
            }
            $calendar->add_component($event);
        }
        return (string) $calendar->serialize();
    }

    /**
     * Set a property. The library refuses invalid values silently; an entry must never lose a part.
     *
     * @param \iCalendar_component $component Component.
     * @param string $name Property.
     * @param string|int $value Value.
     */
    private static function set(\iCalendar_component $component, string $name, $value): void {
        if (!$component->add_property($name, $value)) {
            throw new \coding_exception('Calendar property refused: ' . $name);
        }
    }

    /**
     * Compare the published entries with the current deadlines.
     *
     * A changed date raises the sequence number, an activity that is finished, hidden, deleted or
     * without a deadline is cancelled; both reach the calendar with the next update.
     *
     * @param int $userid Learner.
     * @param int[] $courseids Courses of the feed.
     * @param int $now Time base.
     * @return \stdClass[] Entries by deadline.
     */
    private function sync(int $userid, array $courseids, int $now): array {
        global $DB;
        if (!$courseids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED);
        $stored = [];
        $params['userid'] = $userid;
        foreach ($DB->get_records_select(self::ITEMS, "userid = :userid AND courseid $insql", $params) as $row) {
            $stored[(int) $row->cmid] = $row;
        }
        foreach ($courseids as $courseid) {
            foreach ($this->deadlines->get($courseid, $userid, $now) as $cmid => $current) {
                $wanted = $current['deadline'] !== null && !$current['done'];
                $item = $stored[$cmid] ?? null;
                if ($item === null) {
                    if ($wanted) {
                        $item = (object) ['userid' => $userid, 'courseid' => $courseid, 'cmid' => $cmid,
                            'deadline' => $current['deadline'], 'sequence' => 0, 'cancelled' => 0, 'timemodified' => $now];
                        $item->id = $DB->insert_record(self::ITEMS, $item);
                        $stored[$cmid] = $item;
                    }
                } else if ($wanted && ((int) $item->deadline !== $current['deadline'] || $item->cancelled)) {
                    $item->deadline = $current['deadline'];
                    $this->touch($item, false, $now);
                } else if (!$wanted && !$item->cancelled && (int) $item->deadline > $now) {
                    $this->touch($item, true, $now);
                }
            }
        }
        foreach ($stored as $cmid => $item) {
            $known = $this->deadlines->get((int) $item->courseid, $userid, $now);
            if (!isset($known[$cmid]) && !$item->cancelled) {
                $this->touch($item, true, $now);
            }
            if (max((int) $item->deadline, (int) $item->cancelled * (int) $item->timemodified) < $now - self::KEEP) {
                unset($stored[$cmid]);
            }
        }
        uasort($stored, fn ($a, $b) => $a->deadline <=> $b->deadline ?: $a->cmid <=> $b->cmid);
        return $stored;
    }

    /**
     * Store a changed entry.
     *
     * @param \stdClass $item Entry.
     * @param bool $cancelled Whether it is cancelled.
     * @param int $now Time base.
     */
    private function touch(\stdClass $item, bool $cancelled, int $now): void {
        global $DB;
        $item->cancelled = (int) $cancelled;
        $item->sequence = (int) $item->sequence + 1;
        $item->timemodified = $now;
        $DB->update_record(self::ITEMS, $item);
    }

    /**
     * Delete expired subscriptions and entries that are no longer published.
     *
     * @param int $now Time base.
     */
    public static function purge(int $now): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'timeexpires <= ?', [$now]);
        $DB->delete_records_select(
            self::ITEMS,
            'deadline < :past AND timemodified < :old',
            ['past' => $now - self::KEEP, 'old' => $now - self::KEEP]
        );
    }

    /**
     * Hash of a secret. It has enough random characters, so no salt or slow hash is needed.
     *
     * @param string $token Secret.
     * @return string
     */
    private static function hash(string $token): string {
        return hash('sha256', $token);
    }
}
