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
 * When a learner likes to study (Learn Tip #9).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

/**
 * Personal, voluntary and soft: they influence the order and the suggested day of a tip, never a
 * deadline, an availability date or what the institution calls a free day.
 *
 * Scope: the learner, for all courses. Stored as one Moodle user preference that only the learner
 * can read and change; there is no function that returns the preferences of another user.
 */
final class time_preferences {
    /** @var string User preference. */
    public const PREFERENCE = 'local_coursectrl_timeprefs';

    /** @var string Days of this kind are liked for studying. */
    public const PREFER = 'prefer';

    /** @var string No statement (default everywhere). */
    public const FLEXIBLE = 'flexible';

    /** @var string Days of this kind are kept free. */
    public const AVOID = 'avoid';

    /** @var int Most personal day exceptions that are kept. */
    public const MAX_EXCEPTIONS = 30;

    /**
     * Constructor.
     *
     * @param string $weekend Weekends: PREFER, FLEXIBLE or AVOID.
     * @param string $freedays Days the institution is free: PREFER, FLEXIBLE or AVOID.
     * @param int|null $from Start of the preferred time of day in minutes, null = none.
     * @param int|null $to End of the preferred time of day in minutes, null = none.
     * @param int|null $quietfrom Start of the quiet hours in minutes, null = none.
     * @param int|null $quietto End of the quiet hours in minutes, null = none.
     * @param string[] $exceptions Date (Y-m-d) => PREFER or AVOID.
     */
    private function __construct(
        /** @var string Weekends. */
        public readonly string $weekend = self::FLEXIBLE,
        /** @var string Free days of the institution. */
        public readonly string $freedays = self::FLEXIBLE,
        /** @var int|null Preferred time of day, start. */
        public readonly ?int $from = null,
        /** @var int|null Preferred time of day, end. */
        public readonly ?int $to = null,
        /** @var int|null Quiet hours, start. */
        public readonly ?int $quietfrom = null,
        /** @var int|null Quiet hours, end. */
        public readonly ?int $quietto = null,
        /** @var string[] Exceptions by date. */
        public readonly array $exceptions = []
    ) {
    }

    /**
     * Preferences from untrusted values; whatever is not valid becomes "no statement".
     *
     * @param array $data Values with the names of the properties.
     * @return self
     */
    public static function from_array(array $data): self {
        $choice = fn ($value) => in_array($value, [self::PREFER, self::AVOID], true) ? $value : self::FLEXIBLE;
        $minutes = fn ($value) => is_numeric($value) && $value >= 0 && $value < 1440 ? (int) $value : null;
        $from = $minutes($data['from'] ?? null);
        $to = $minutes($data['to'] ?? null);
        $quietfrom = $minutes($data['quietfrom'] ?? null);
        $quietto = $minutes($data['quietto'] ?? null);
        $exceptions = [];
        foreach ((array) ($data['exceptions'] ?? []) as $date => $kind) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $date);
            if ($day !== false && $day->format('Y-m-d') === (string) $date && $choice($kind) !== self::FLEXIBLE) {
                $exceptions[(string) $date] = $kind;
            }
        }
        ksort($exceptions);
        return new self(
            $choice($data['weekend'] ?? null),
            $choice($data['freedays'] ?? null),
            // A time span needs both ends; the preferred one does not cross midnight.
            $from !== null && $to !== null && $from < $to ? $from : null,
            $from !== null && $to !== null && $from < $to ? $to : null,
            $quietfrom !== null && $quietto !== null && $quietfrom !== $quietto ? $quietfrom : null,
            $quietfrom !== null && $quietto !== null && $quietfrom !== $quietto ? $quietto : null,
            array_slice($exceptions, -self::MAX_EXCEPTIONS, null, true)
        );
    }

    /**
     * Preferences of the learner, "no statement" when nothing is stored.
     *
     * @param int $userid Learner.
     * @return self
     */
    public static function load(int $userid): self {
        $data = json_decode((string) get_user_preferences(self::PREFERENCE, '', $userid), true);
        return self::from_array(is_array($data) ? $data : []);
    }

    /**
     * Store the preferences; a learner without any statement has no stored data.
     *
     * @param int $userid Learner.
     * @param string|null $today Exceptions before this date are dropped.
     */
    public function save(int $userid, ?string $today = null): void {
        $data = $this->to_array();
        if ($today !== null) {
            $data['exceptions'] = array_filter($data['exceptions'], fn ($date) => $date >= $today, ARRAY_FILTER_USE_KEY);
        }
        $data = array_filter($data, fn ($value) => $value !== null && $value !== [] && $value !== self::FLEXIBLE);
        if ($data) {
            set_user_preference(self::PREFERENCE, json_encode($data), $userid);
        } else {
            unset_user_preference(self::PREFERENCE, $userid);
        }
    }

    /**
     * Copy with one exception set or removed.
     *
     * @param string $date Date (Y-m-d).
     * @param string $kind PREFER, AVOID, or FLEXIBLE to remove.
     * @return self
     */
    public function with_exception(string $date, string $kind): self {
        $data = $this->to_array();
        unset($data['exceptions'][$date]);
        if ($kind !== self::FLEXIBLE) {
            $data['exceptions'][$date] = $kind;
        }
        return self::from_array($data);
    }

    /**
     * Whether a time of day is within the quiet hours (which may cross midnight).
     *
     * @param int $minutes Minutes since midnight.
     * @return bool
     */
    public function is_quiet(int $minutes): bool {
        if ($this->quietfrom === null) {
            return false;
        }
        return $this->quietfrom < $this->quietto
            ? $minutes >= $this->quietfrom && $minutes < $this->quietto
            : $minutes >= $this->quietfrom || $minutes < $this->quietto;
    }

    /**
     * Plain values.
     *
     * @return array
     */
    public function to_array(): array {
        return get_object_vars($this);
    }
}
