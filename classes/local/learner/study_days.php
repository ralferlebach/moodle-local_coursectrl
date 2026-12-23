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
 * Which days until a deadline suit a learner (Learn Tip #9, Local #59).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use local_coursectrl\local\calendar\day_context;
use local_coursectrl\local\calendar\institutional_calendar;

/**
 * Combines three separate things without mixing them: the personal preferences, the fact whether the
 * institution is free, and the unchanged deadline. An unknown fact is neutral.
 */
final class study_days {
    /** @var int Days looked ahead at most. */
    public const HORIZON = 60;

    /** @var time_preferences Preferences. */
    private time_preferences $preferences;

    /** @var institutional_calendar Calendar of the institution. */
    private institutional_calendar $calendar;

    /** @var \DateTimeZone Time zone of the learner. */
    private \DateTimeZone $timezone;

    /** @var string[] Suitability by date. */
    private array $suitability = [];

    /**
     * Constructor.
     *
     * @param time_preferences $preferences Preferences.
     * @param institutional_calendar $calendar Calendar of the institution.
     * @param \DateTimeZone $timezone Time zone of the learner.
     */
    public function __construct(
        time_preferences $preferences,
        institutional_calendar $calendar,
        \DateTimeZone $timezone
    ) {
        $this->preferences = $preferences;
        $this->calendar = $calendar;
        $this->timezone = $timezone;
    }

    /**
     * Suitability of a day.
     *
     * A personal exception decides alone. Otherwise a day somebody keeps free stays free, even if
     * another preference likes it.
     *
     * @param string $date Date (Y-m-d) of the learner.
     * @return string prefer | flexible | avoid
     */
    public function suitability(string $date): string {
        if (isset($this->suitability[$date])) {
            return $this->suitability[$date];
        }
        if (isset($this->preferences->exceptions[$date])) {
            return $this->suitability[$date] = $this->preferences->exceptions[$date];
        }
        $statements = [];
        if ((int) (new \DateTimeImmutable($date, $this->timezone))->format('N') >= 6) {
            $statements[] = $this->preferences->weekend;
        }
        if (
            $this->preferences->freedays !== time_preferences::FLEXIBLE
                && $this->calendar->get_day($date)->free === day_context::FREE_YES
        ) {
            $statements[] = $this->preferences->freedays;
        }
        foreach ([time_preferences::AVOID, time_preferences::PREFER] as $kind) {
            if (in_array($kind, $statements, true)) {
                return $this->suitability[$date] = $kind;
            }
        }
        return $this->suitability[$date] = time_preferences::FLEXIBLE;
    }

    /**
     * Plan the days until a deadline.
     *
     * @param int $now Time base.
     * @param int $deadline Deadline; it is never changed.
     * @return array days (int: suitable days left, today included), date (Y-m-d|null: suggested day),
     *               conflict (null | free_days: only days the learner keeps free are left |
     *               deadline_on_free_day: the deadline falls on such a day, the suggested day is earlier)
     */
    public function plan(int $now, int $deadline): array {
        $day = (new \DateTimeImmutable('@' . $now))->setTimezone($this->timezone);
        $end = (new \DateTimeImmutable('@' . $deadline))->setTimezone($this->timezone);
        $last = $end->format('Y-m-d');
        $suitable = [];
        $preferred = null;
        for ($i = 0; $i < self::HORIZON && $day->format('Y-m-d') <= $last; $i++) {
            $date = $day->format('Y-m-d');
            if ($this->suitability($date) !== time_preferences::AVOID && !$this->too_short($date, $day, $end, $i === 0)) {
                $suitable[] = $date;
                if ($preferred === null && $this->suitability($date) === time_preferences::PREFER) {
                    $preferred = $date;
                }
            }
            $day = $day->modify('+1 day');
        }
        if (!$suitable) {
            return ['days' => 0, 'date' => null, 'conflict' => 'free_days'];
        }
        // A preferred day is suggested only while it is near; waiting for it must not eat up the time.
        $near = $preferred !== null && array_search($preferred, $suitable, true) <= intdiv(count($suitable), 2);
        return [
            'days' => count($suitable),
            'date' => $near ? $preferred : $suitable[0],
            'conflict' => $this->suitability($last) === time_preferences::AVOID ? 'deadline_on_free_day' : null,
        ];
    }

    /**
     * Whether the preferred time of day of a date lies outside the available time.
     *
     * @param string $date Date.
     * @param \DateTimeImmutable $now Time base (used for the first day).
     * @param \DateTimeImmutable $end Deadline.
     * @param bool $first Whether the date is today.
     * @return bool
     */
    private function too_short(string $date, \DateTimeImmutable $now, \DateTimeImmutable $end, bool $first): bool {
        if ($this->preferences->from === null) {
            return false;
        }
        $minutes = fn (\DateTimeImmutable $time) => 60 * (int) $time->format('G') + (int) $time->format('i');
        return ($first && $minutes($now) >= $this->preferences->to)
            || ($date === $end->format('Y-m-d') && $minutes($end) <= $this->preferences->from);
    }
}
