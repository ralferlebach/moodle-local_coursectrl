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
 * Everything a learner can change about own tips and reminders (Learn Tip #3, #9, #10).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use local_coursectrl\local\reminder\calendar_feed;
use local_coursectrl\local\reminder\learner_deadlines;
use local_coursectrl\local\reminder\reminders;

/**
 * One entry point for the forms of the learner page and of Learn Tip. It only ever changes
 * data of the acting learner; the caller checks login, session key and capability.
 */
final class learner_actions {
    /** @var string[] Actions. */
    public const ACTIONS = ['aside', 'clearaside', 'short', 'goal', 'remind', 'unremind', 'feedcreate', 'feedrevoke',
        'exception', 'notoday'];

    /** @var int Course. */
    private int $courseid;

    /** @var int Learner. */
    private int $userid;

    /** @var int Time base. */
    private int $now;

    /** @var learner_deadlines Deadlines. */
    private learner_deadlines $deadlines;

    /** @var string|null Secret of a feed created by the last action. */
    private ?string $token = null;

    /**
     * Constructor.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int|null $now Time base.
     */
    public function __construct(int $courseid, int $userid, ?int $now = null) {
        $this->courseid = $courseid;
        $this->userid = $userid;
        $this->now = $now ?? time();
        $this->deadlines = new learner_deadlines();
    }

    /**
     * Today at the learner's place.
     *
     * @return string Date (Y-m-d).
     */
    public function today(): string {
        $user = \core_user::get_user($this->userid, '*', MUST_EXIST);
        return (new \DateTimeImmutable('@' . $this->now))
            ->setTimezone(\core_date::get_user_timezone_object($user))->format('Y-m-d');
    }

    /**
     * Secret of the feed the last action created; it is not stored anywhere.
     *
     * @return string|null
     */
    public function get_token(): ?string {
        return $this->token;
    }

    /**
     * Do one action.
     *
     * @param string $action Action, see ACTIONS.
     * @param array $data cmid, value (int), hours (int), date (string), kind (string), selection (string), scope (string).
     * @return array ok (bool) and message (string key of local_coursectrl).
     */
    public function execute(string $action, array $data): array {
        $cmid = (int) ($data['cmid'] ?? 0);
        $value = (int) ($data['value'] ?? 0);
        $done = fn (bool $ok, string $message) => ['ok' => $ok, 'message' => 'learner_done_' . $message];
        $choices = new course_choices($this->courseid, $this->userid);
        switch ($action) {
            case 'aside':
                if (!isset($this->deadlines->get($this->courseid, $this->userid, $this->now)[$cmid])) {
                    return $done(false, 'invalid');
                }
                $choices->change($this->today(), ['aside' => $cmid]);
                return $done(true, 'aside');
            case 'clearaside':
                $choices->change($this->today(), ['clear' => true]);
                return $done(true, 'clearaside');
            case 'short':
                $choices->change($this->today(), ['short' => $value > 0]);
                return $done(true, $value > 0 ? 'short' : 'notshort');
            case 'goal':
                $choices->change($this->today(), ['goal' => max(0, $value)]);
                return $done(true, 'goal');
            case 'remind':
                $ok = (new reminders($this->deadlines))
                    ->set($this->courseid, $cmid, $this->userid, (int) ($data['hours'] ?? 0) * HOURSECS, $this->now);
                return $done($ok, $ok ? 'remind' : 'noremind');
            case 'unremind':
                (new reminders($this->deadlines))->remove($cmid, $this->userid);
                return $done(true, 'unremind');
            case 'feedcreate':
                $this->token = (new calendar_feed($this->deadlines))->create(
                    $this->userid,
                    ($data['scope'] ?? '') === 'all' ? 0 : $this->courseid,
                    (string) ($data['selection'] ?? ''),
                    $this->now
                );
                return $done($this->token !== null, $this->token !== null ? 'feedcreate' : 'nofeed');
            case 'feedrevoke':
                calendar_feed::revoke($value, $this->userid);
                return $done(true, 'feedrevoke');
            case 'notoday':
                $data = ['date' => $this->today(), 'kind' => time_preferences::AVOID];
                // No break: today is a day exception like any other.
            case 'exception':
                $date = (string) ($data['date'] ?? '');
                $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if ($day === false || $day->format('Y-m-d') !== $date || $date < $this->today()) {
                    return $done(false, 'invalid');
                }
                time_preferences::load($this->userid)
                    ->with_exception($date, (string) ($data['kind'] ?? ''))
                    ->save($this->userid, $this->today());
                return $done(true, $action);
            default:
                return $done(false, 'invalid');
        }
    }
}
