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
 * What the calendars say about one day at the institution (issue #59).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\calendar;

/**
 * Facts about a day. Personal plans of a learner are not part of it and never change it.
 */
final class day_context {
    /** @var int Version of the contract. */
    public const VERSION = 1;

    /** @var string The institution is free of its regular work on this day. */
    public const FREE_YES = 'yes';

    /** @var string It is a regular day, or a day type that does not free the institution. */
    public const FREE_NO = 'no';

    /** @var string The sources do not allow a statement. */
    public const FREE_UNKNOWN = 'unknown';

    /** @var string[] Day types an entry can have. */
    public const TYPES = ['public_holiday', 'school_holiday', 'lecture_free', 'exam_period', 'institution_closed',
        'teaching_day', 'unknown'];

    /**
     * Constructor.
     *
     * @param string $date Date (Y-m-d) in the time zone of the institution.
     * @param string $timezone Time zone of the institution.
     * @param string|null $country ISO 3166-1 code, null when not configured.
     * @param string|null $region ISO 3166-2 code, null when not configured.
     * @param bool $weekend Saturday or Sunday: neither a holiday nor free of lectures by itself.
     * @param array[] $entries Entries: type, name, scope (national, regional, institution), source, confidence (high, low).
     * @param string $free Answer to "is the institution free on this day?" (FREE_*).
     * @param string $reason Why: rule_<type>, exception_teaching_day, no_entry, type_unknown,
     *                       source_unanswered, region_unknown, no_source, or rule_<type>_not_free.
     * @param string[] $unanswered Sources that could not answer.
     */
    public function __construct(
        /** @var string Date (Y-m-d). */
        public readonly string $date,
        /** @var string Time zone. */
        public readonly string $timezone,
        /** @var string|null Country. */
        public readonly ?string $country,
        /** @var string|null Region. */
        public readonly ?string $region,
        /** @var bool Weekend. */
        public readonly bool $weekend,
        /** @var array[] Entries. */
        public readonly array $entries,
        /** @var string FREE_*. */
        public readonly string $free,
        /** @var string Reason code. */
        public readonly string $reason,
        /** @var string[] Sources without an answer. */
        public readonly array $unanswered
    ) {
    }

    /**
     * Whether an entry of a type exists.
     *
     * @param string $type Type.
     * @return bool
     */
    public function has(string $type): bool {
        return in_array($type, array_column($this->entries, 'type'), true);
    }

    /**
     * Names of the entries, for display.
     *
     * @return string[]
     */
    public function names(): array {
        return array_values(array_unique(array_column($this->entries, 'name')));
    }

    /**
     * Export with the field names of the contract.
     *
     * @return array
     */
    public function to_array(): array {
        return [
            'version' => self::VERSION,
            'date' => $this->date,
            'timezone' => $this->timezone,
            'country' => $this->country,
            'region' => $this->region,
            'weekend' => $this->weekend,
            'entries' => $this->entries,
            'is_institutionally_free' => $this->free,
            'reason' => $this->reason,
            'unanswered' => $this->unanswered,
        ];
    }
}
