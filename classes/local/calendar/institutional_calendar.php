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
 * The calendar of the institution: day types and the question "are we free?" (issue #59).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\calendar;

use local_coursectrl\manager\calendar_manager;

/**
 * Turns the entries of the calendar providers into day contexts.
 *
 * Which day types free the institution is a decision of the institution (setting
 * institution_freetypes), not a property of the word "holiday". Order of the rules:
 *
 *  1. an explicit exception (teaching_day) wins over everything: not free;
 *  2. an entry of a type the institution declared free: free;
 *  3. an own entry without a type, a regional entry without a configured region, or a source
 *     without an answer: unknown;
 *  4. no source is set up at all: unknown;
 *  5. otherwise not free, also on weekends, in school holidays and in lecture-free periods.
 *
 * Deadlines and availability dates are never read or changed here.
 */
final class institutional_calendar {
    /** @var string[] Types that free the institution unless configured otherwise. */
    public const DEFAULT_FREETYPES = ['public_holiday', 'institution_closed'];

    /** @var calendar_manager Provider access. */
    private calendar_manager $manager;

    /** @var string[] Types that free the institution. */
    private array $freetypes;

    /** @var \DateTimeZone Time zone of the institution. */
    private \DateTimeZone $timezone;

    /** @var string|null Country code. */
    private ?string $country;

    /** @var string|null Region code. */
    private ?string $region;

    /** @var day_context[] Days of this request. */
    private array $days = [];

    /**
     * Constructor.
     *
     * @param calendar_manager|null $manager Provider access (tests).
     * @param array $config Overrides of the site configuration: freetypes, timezone, country, region.
     */
    public function __construct(?calendar_manager $manager = null, array $config = []) {
        $this->manager = $manager ?? new calendar_manager();
        $free = $config['freetypes'] ?? get_config('local_coursectrl', 'institution_freetypes');
        $this->freetypes = $free === false ? self::DEFAULT_FREETYPES
            : array_values(array_intersect(is_array($free) ? $free : explode(',', (string) $free), day_context::TYPES));
        $timezone = (string) ($config['timezone'] ?? get_config('local_coursectrl', 'institution_timezone'));
        $this->timezone = new \DateTimeZone($timezone !== '' && $timezone !== '99'
            ? \core_date::normalise_timezone($timezone) : \core_date::get_server_timezone());
        $country = strtoupper(trim((string) ($config['country']
            ?? get_config('local_coursectrl', 'calopenholidays_countryisocode'))));
        $this->country = $country === '' ? null : $country;
        $region = self::normalise_region((string) ($config['region']
            ?? get_config('local_coursectrl', 'calopenholidays_regioncode')), $country);
        $this->region = $region === '' ? null : $region;
    }

    /**
     * Region code in ISO 3166-2 form.
     *
     * @param string $region Setting, e.g. "NW", "NRW" or "DE-NW".
     * @param string $country Country code.
     * @return string Empty when not configured.
     */
    public static function normalise_region(string $region, string $country): string {
        $region = strtoupper(trim($region));
        if ($region === '' || $country === '' || str_contains($region, '-')) {
            return $region;
        }
        // Common German abbreviations that differ from the ISO codes.
        return $country . '-' . (['NRW' => 'NW', 'BAWUE' => 'BW', 'RHEINLANDPFALZ' => 'RP'][$region] ?? $region);
    }

    /**
     * Time zone of the institution.
     *
     * @return \DateTimeZone
     */
    public function get_timezone(): \DateTimeZone {
        return $this->timezone;
    }

    /**
     * The day a point in time belongs to at the institution.
     *
     * @param int $timestamp Time.
     * @return day_context
     */
    public function for_timestamp(int $timestamp): day_context {
        return $this->get_day((new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->timezone)->format('Y-m-d'));
    }

    /**
     * Context of one day.
     *
     * @param string $date Date (Y-m-d).
     * @return day_context
     * @throws \invalid_parameter_exception For anything that is not a calendar date.
     */
    public function get_day(string $date): day_context {
        if (isset($this->days[$date])) {
            return $this->days[$date];
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);
        if ($day === false || $day->format('Y-m-d') !== $date) {
            throw new \invalid_parameter_exception('Not a date: ' . $date);
        }
        $data = $this->manager->get_day($date);
        $entries = [];
        $regionunknown = false;
        foreach ($data['events'] as $event) {
            $regions = (array) ($event['regions'] ?? []);
            if ($regions && $this->region !== null && !in_array($this->region, $regions, true)) {
                // A holiday of another region is a normal day here.
                continue;
            }
            $type = in_array($event['category'] ?? '', day_context::TYPES, true) ? $event['category'] : 'unknown';
            $undecided = $regions && $this->region === null;
            $regionunknown = $regionunknown || ($undecided && in_array($type, $this->freetypes, true));
            $own = in_array($event['source'] ?? '', ['coursectrlcal_manual', 'coursectrlcal_moodlecal'], true);
            $entries[] = [
                'type' => $type,
                'name' => (string) ($event['name'] ?? ''),
                'scope' => $own ? 'institution' : ($regions ? 'regional' : 'national'),
                'source' => (string) ($event['source'] ?? ''),
                // Events found by a name pattern and entries of an unknown region are only hints.
                'confidence' => $undecided || ($event['source'] ?? '') === 'coursectrlcal_moodlecal' ? 'low' : 'high',
            ];
        }
        [$free, $reason] = $this->decide($entries, $regionunknown, $data['unanswered'], $data['sources']);
        return $this->days[$date] = new day_context(
            $date,
            $this->timezone->getName(),
            $this->country,
            $this->region,
            (int) $day->format('N') >= 6,
            $entries,
            $free,
            $reason,
            $data['unanswered']
        );
    }

    /**
     * Apply the rules in their order.
     *
     * @param array[] $entries Entries of the day.
     * @param bool $regionunknown A regional entry of a free type cannot be assigned.
     * @param string[] $unanswered Sources without an answer.
     * @param string[] $sources All enabled sources.
     * @return string[] Answer and reason.
     */
    private function decide(array $entries, bool $regionunknown, array $unanswered, array $sources): array {
        $sure = array_filter($entries, fn ($entry) => $entry['confidence'] === 'high' || $entry['scope'] === 'institution');
        $types = array_column($sure, 'type');
        if (in_array('teaching_day', $types, true)) {
            return [day_context::FREE_NO, 'exception_teaching_day'];
        }
        foreach (['institution_closed', 'public_holiday', 'lecture_free', 'exam_period', 'school_holiday'] as $type) {
            if (in_array($type, $this->freetypes, true) && in_array($type, $types, true)) {
                return [day_context::FREE_YES, 'rule_' . $type];
            }
        }
        foreach ($entries as $entry) {
            if ($entry['type'] === 'unknown' && $entry['source'] === 'coursectrlcal_manual') {
                // Entered as a special day, but without saying which kind.
                return [day_context::FREE_UNKNOWN, 'type_unknown'];
            }
        }
        if ($regionunknown) {
            return [day_context::FREE_UNKNOWN, 'region_unknown'];
        }
        if ($unanswered) {
            return [day_context::FREE_UNKNOWN, 'source_unanswered'];
        }
        if (!$sources) {
            return [day_context::FREE_UNKNOWN, 'no_source'];
        }
        return [day_context::FREE_NO, $entries ? 'rule_' . $entries[0]['type'] . '_not_free' : 'no_entry'];
    }
}
