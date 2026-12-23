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
 * Validated, immutable description of a date shift.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

/**
 * One validated shift: delta, field selection, optional expected values and the date arithmetic.
 *
 * Preview and execution build the same plan from the same payload, so both compute the
 * identical write set (issue #42). The delta is accepted only as an integer number of
 * seconds within ±MAX_DELTA (issue #43): floats, exponents, booleans and overflowing
 * values are rejected instead of being cast.
 *
 * Whole days are shifted as local calendar days (issue #44): 09:00 stays 09:00 across a
 * daylight saving change. The remainder below one day is added in seconds. Mode
 * 'seconds' keeps the pure second arithmetic.
 */
final class shift_plan {
    /** @var int Largest accepted absolute delta: ten years. */
    public const MAX_DELTA = 3650 * 86400;

    /** @var int Smallest accepted resulting timestamp (1970-01-02). */
    public const MIN_TIMESTAMP = 86400;

    /** @var int Largest accepted resulting timestamp (2100-01-01 00:00 UTC). */
    public const MAX_TIMESTAMP = 4102444800;

    /** @var string Whole days as local calendar days, remainder in seconds. */
    public const MODE_CALENDAR = 'calendar';

    /** @var string Pure second arithmetic. */
    public const MODE_SECONDS = 'seconds';

    /**
     * @var string Mode when a request names none: elapsed time, the semantics of every release up to
     * 2026052600 (E9). Calendar days are an explicit choice in the shift dialogs.
     */
    public const DEFAULT_MODE = self::MODE_SECONDS;

    /** @var int Delta in seconds. */
    private int $delta;

    /** @var string Shift mode. */
    private string $mode;

    /** @var int Calendar days contained in the delta (calendar mode only, else 0). */
    private int $calendardays;

    /** @var \DateTimeZone Time zone for calendar-day arithmetic. */
    private \DateTimeZone $timezone;

    /** @var string[]|null Restricted field names, or null for all. */
    private ?array $fields;

    /** @var array<int, array<string, int>> Expected current values by cmid and field. */
    private array $expected;

    /**
     * Constructor; use from_payload() or from_delta().
     *
     * @param int           $delta    Delta in seconds (validated).
     * @param string        $mode     Shift mode.
     * @param \DateTimeZone $timezone Time zone for calendar days.
     * @param string[]|null $fields   Restricted fields or null.
     * @param array         $expected Expected values by cmid and field.
     * @param int|null      $calendardays Calendar days of the request, null = whole days of the delta.
     */
    private function __construct(
        int $delta,
        string $mode,
        \DateTimeZone $timezone,
        ?array $fields,
        array $expected,
        ?int $calendardays = null
    ) {
        $this->delta = $delta;
        $this->calendardays = $mode === self::MODE_CALENDAR ? $calendardays ?? intdiv($delta, 86400) : 0;
        $this->mode = $mode;
        $this->timezone = $timezone;
        $this->fields = $fields;
        $this->expected = $expected;
    }

    /**
     * Parse a raw delta strictly.
     *
     * @param mixed $raw Raw value from a payload.
     * @return int|null Delta in seconds, or null when invalid or out of range.
     */
    public static function parse_delta($raw): ?int {
        if (is_int($raw)) {
            $value = $raw;
        } else if (is_string($raw) && self::is_integer_string($raw)) {
            $value = (int) $raw;
        } else {
            return null;
        }
        if ($value > self::MAX_DELTA || $value < -self::MAX_DELTA) {
            return null;
        }
        return $value;
    }

    /**
     * Strict integer grammar for raw input (#43): the whole string is an optional minus sign
     * followed by 0 or a digit sequence without leading zero (at most 12 digits). No plus
     * sign, no whitespace (also no trailing newline), no exponent, no fraction. The same
     * grammar is used by amd/src/delta_input.js.
     *
     * @param string $raw Raw input.
     * @return bool
     */
    public static function is_integer_string(string $raw): bool {
        return preg_match('/\A-?(?:0|[1-9][0-9]{0,11})\z/', $raw) === 1;
    }

    /**
     * Parse the raw day/hour/minute fields of the shift forms into seconds (#43).
     *
     * Each part must satisfy is_integer_string() before any numeric conversion; an empty
     * part counts as 0.
     *
     * @param string $days Raw days.
     * @param string $hours Raw hours.
     * @param string $minutes Raw minutes.
     * @return int|null Delta in seconds, or null when a part is invalid or the sum is out of range.
     */
    public static function parse_delta_parts(string $days, string $hours, string $minutes): ?int {
        $total = 0;
        foreach ([[$days, 86400], [$hours, 3600], [$minutes, 60]] as [$raw, $unit]) {
            if ($raw === '') {
                continue;
            }
            if (!self::is_integer_string($raw) || strlen(ltrim($raw, '-')) > 7) {
                return null;
            }
            $total += (int) $raw * $unit;
        }
        return self::parse_delta($total);
    }

    /**
     * Validate the calendar days of a payload (#44, E9).
     *
     * In calendar mode the requested days are applied to the date first and hours and minutes
     * afterwards as elapsed time. The total in seconds cannot express that: "+1 day -1 hour" and
     * "+23 hours" have the same total but differ across a clock change. 'calendardays' therefore
     * travels with the delta. Requests and stored batches without it use the whole days contained
     * in the delta, as before.
     *
     * @param array $payload Payload.
     * @return array{valid: bool, days: ?int}
     */
    private static function parse_calendar_days(array $payload): array {
        if (!array_key_exists('calendardays', $payload)) {
            return ['valid' => true, 'days' => null];
        }
        $days = self::parse_delta($payload['calendardays']);
        $valid = $days !== null && abs($days) <= intdiv(self::MAX_DELTA, 86400);
        return ['valid' => $valid, 'days' => $valid ? $days : null];
    }

    /**
     * Build a plan from a validated delta (manager-level code paths).
     *
     * @param int         $delta    Delta in seconds; must come from parse_delta().
     * @param string      $mode     Shift mode.
     * @param string|null $timezone Time zone name; null = current user's time zone.
     * @param int|null    $calendardays Calendar days contained in the delta; null = its whole days.
     * @return self
     */
    public static function from_delta(
        int $delta,
        string $mode = self::DEFAULT_MODE,
        ?string $timezone = null,
        ?int $calendardays = null
    ): self {
        if (self::parse_delta($delta) === null) {
            throw new \coding_exception('Unvalidated shift delta');
        }
        return new self($delta, self::normalise_mode($mode), self::timezone($timezone), null, [], $calendardays);
    }

    /**
     * Validate a shift_dates payload and build the plan.
     *
     * @param array    $payload   Payload with 'delta' and optional 'fields', 'expected', 'shiftmode', 'timezone'.
     * @param string[] $shiftable Field names the adapter may shift.
     * @return array{valid: bool, errors: array, plan: ?self}
     */
    public static function from_payload(array $payload, array $shiftable): array {
        $delta = array_key_exists('delta', $payload) ? self::parse_delta($payload['delta']) : null;
        $calendar = self::parse_calendar_days($payload);
        if ($delta === null || !$calendar['valid']) {
            return ['valid' => false, 'errors' => [['code' => 'invalid_delta']], 'plan' => null];
        }
        $mode = (string) ($payload['shiftmode'] ?? self::DEFAULT_MODE);
        if (!in_array($mode, [self::MODE_CALENDAR, self::MODE_SECONDS], true)) {
            return ['valid' => false, 'errors' => [['code' => 'invalid_shiftmode']], 'plan' => null];
        }
        $fields = null;
        if (array_key_exists('fields', $payload)) {
            if (!is_array($payload['fields']) || empty($payload['fields'])) {
                return ['valid' => false, 'errors' => [['code' => 'invalid_fields']], 'plan' => null];
            }
            $fields = [];
            foreach ($payload['fields'] as $field) {
                if (!is_string($field) || !in_array($field, $shiftable, true)) {
                    return [
                        'valid'  => false,
                        'errors' => [['code' => 'unknown_field', 'field' => is_scalar($field) ? (string) $field : '']],
                        'plan'   => null,
                    ];
                }
                $fields[$field] = $field;
            }
            $fields = array_values($fields);
        }
        $expected = [];
        if (isset($payload['expected'])) {
            if (!is_array($payload['expected'])) {
                return ['valid' => false, 'errors' => [['code' => 'invalid_expected']], 'plan' => null];
            }
            foreach ($payload['expected'] as $cmid => $values) {
                if (!is_array($values) || (int) $cmid <= 0) {
                    return ['valid' => false, 'errors' => [['code' => 'invalid_expected']], 'plan' => null];
                }
                foreach ($values as $field => $value) {
                    $parsed = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
                    if ($parsed === null) {
                        return ['valid' => false, 'errors' => [['code' => 'invalid_expected']], 'plan' => null];
                    }
                    $expected[(int) $cmid][(string) $field] = $parsed;
                }
            }
        }
        $timezone = isset($payload['timezone']) && is_string($payload['timezone']) ? $payload['timezone'] : null;
        try {
            $tz = self::timezone($timezone);
        } catch (\Throwable $e) {
            return ['valid' => false, 'errors' => [['code' => 'invalid_timezone']], 'plan' => null];
        }
        return ['valid' => true, 'errors' => [], 'plan' => new self($delta, $mode, $tz, $fields, $expected, $calendar['days'])];
    }

    /**
     * Delta in seconds.
     *
     * @return int
     */
    public function get_delta(): int {
        return $this->delta;
    }

    /**
     * Shift mode.
     *
     * @return string
     */
    public function get_mode(): string {
        return $this->mode;
    }

    /**
     * Name of the time zone used for calendar days.
     *
     * @return string
     */
    public function get_timezone_name(): string {
        return $this->timezone->getName();
    }

    /**
     * Mode and time zone of this plan as payload keys, so that every later step of the same
     * request (adapters, batch record, execution after a preview) uses exactly these values (#44).
     *
     * @param array $payload Payload to pin.
     * @return array Payload with 'delta', 'shiftmode' and 'timezone' set from this plan.
     */
    public function pin_payload(array $payload): array {
        $payload['delta'] = $this->delta;
        $payload['shiftmode'] = $this->mode;
        $payload['timezone'] = $this->get_timezone_name();
        unset($payload['calendardays']);
        if ($this->mode === self::MODE_CALENDAR) {
            $payload['calendardays'] = $this->calendardays;
        }
        return $payload;
    }

    /**
     * Build the plan of a shift_dates request from its payload: strict delta, known mode, valid
     * time zone (absent = the acting user's time zone).
     *
     * @param array $payload Request payload.
     * @return self
     * @throws \moodle_exception invalid_delta, invalid_shiftmode or invalid_timezone.
     */
    public static function for_request(array $payload): self {
        $delta = self::parse_delta($payload['delta'] ?? null);
        $calendar = self::parse_calendar_days($payload);
        if ($delta === null || !$calendar['valid']) {
            throw new \moodle_exception('invalid_delta', 'local_coursectrl');
        }
        $mode = $payload['shiftmode'] ?? self::DEFAULT_MODE;
        if (!is_string($mode) || !self::is_valid_mode($mode)) {
            throw new \moodle_exception('invalid_shiftmode', 'local_coursectrl');
        }
        $timezone = $payload['timezone'] ?? null;
        if ($timezone !== null && (!is_string($timezone) || !self::is_valid_timezone($timezone))) {
            throw new \moodle_exception('invalid_timezone', 'local_coursectrl');
        }
        return self::from_delta($delta, $mode, $timezone, $calendar['days']);
    }

    /**
     * Mode and zone a stored batch was executed with.
     *
     * Batches stored before the mode was recorded carry no 'shiftmode'. Every release up to
     * 2026052600 shifted by elapsed time, and since 2026102100 the mode is always stored, so a
     * missing mode means elapsed time (upgrade semantics, #44 B1.3).
     *
     * @param array $payload Stored batch payload.
     * @return array{mode: string, timezone: ?string, legacy: bool}
     */
    public static function recorded_mode(array $payload): array {
        $mode = $payload['shiftmode'] ?? null;
        $timezone = is_string($payload['timezone'] ?? null) && $payload['timezone'] !== '' ? $payload['timezone'] : null;
        if (!is_string($mode) || !self::is_valid_mode($mode)) {
            return ['mode' => self::MODE_SECONDS, 'timezone' => $timezone, 'legacy' => true];
        }
        return ['mode' => $mode, 'timezone' => $timezone, 'legacy' => false];
    }

    /**
     * Whether a time zone name is a valid IANA identifier (or UTC).
     *
     * @param string $name Time zone name.
     * @return bool
     */
    public static function is_valid_timezone(string $name): bool {
        return $name !== '' && in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    /**
     * Whether calendar-day arithmetic had to leave the wall-clock time because it does not exist
     * on the target day (daylight saving gap). PHP moves such a time forward by the gap.
     *
     * @param int $old Current timestamp.
     * @return bool
     */
    public function hits_dst_gap(int $old): bool {
        if ($old === 0 || $this->mode !== self::MODE_CALENDAR) {
            return false;
        }
        $days = $this->calendardays;
        if ($days === 0) {
            return false;
        }
        $from = (new \DateTimeImmutable('@' . $old))->setTimezone($this->timezone);
        $to = $from->modify(($days > 0 ? '+' : '') . $days . ' days');
        return $from->format('H:i:s') !== $to->format('H:i:s');
    }

    /**
     * Restricted field names, or null when every shiftable field is included.
     *
     * @return string[]|null
     */
    public function get_fields(): ?array {
        return $this->fields;
    }

    /**
     * Whether a field takes part in this shift.
     *
     * @param string $field Field name.
     * @return bool
     */
    public function includes_field(string $field): bool {
        return $this->fields === null || in_array($field, $this->fields, true);
    }

    /**
     * Expected current values for one course module.
     *
     * @param int $cmid Course module id.
     * @return array<string, int>
     */
    public function get_expected(int $cmid): array {
        return $this->expected[$cmid] ?? [];
    }

    /**
     * Shift one timestamp. Unset dates (0) stay unset.
     *
     * @param int $old Current timestamp.
     * @return int New timestamp.
     */
    public function shift(int $old): int {
        if ($old === 0) {
            return $old;
        }
        if ($this->mode === self::MODE_SECONDS) {
            return $old + $this->delta;
        }
        $days = $this->calendardays;
        $remainder = $this->delta - $days * 86400;
        $new = $old;
        if ($days !== 0) {
            $date = (new \DateTimeImmutable('@' . $old))->setTimezone($this->timezone);
            $date = $date->modify(($days > 0 ? '+' : '') . $days . ' days');
            $new = $date->getTimestamp();
        }
        return $new + $remainder;
    }

    /**
     * Whether a resulting timestamp is within the accepted range.
     *
     * @param int $timestamp Timestamp (0 = unset is always valid).
     * @return bool
     */
    public static function in_range(int $timestamp): bool {
        return $timestamp === 0 || ($timestamp >= self::MIN_TIMESTAMP && $timestamp <= self::MAX_TIMESTAMP);
    }

    /**
     * Check a planned change of one instance: range and order of dependent dates.
     *
     * An order pair [earlier, later] is only enforced when it held before the shift,
     * so pre-existing inconsistencies are reported by the checks, not blocked here.
     *
     * @param int[]  $old   Current values.
     * @param int[]  $new   Values after the shift (all fields).
     * @param array $order Order pairs.
     * @return array|null Error array with 'code' (and 'field'/'fields'), or null when valid.
     */
    public static function check_values(array $old, array $new, array $order): ?array {
        foreach ($new as $field => $value) {
            if (!self::in_range((int) $value)) {
                return ['code' => 'date_out_of_range', 'field' => $field];
            }
        }
        foreach ($order as [$earlier, $later]) {
            $oe = (int) ($old[$earlier] ?? 0);
            $ol = (int) ($old[$later] ?? 0);
            $ne = (int) ($new[$earlier] ?? 0);
            $nl = (int) ($new[$later] ?? 0);
            if ($ne === 0 || $nl === 0) {
                continue;
            }
            $heldbefore = $oe === 0 || $ol === 0 || $oe <= $ol;
            if ($heldbefore && $ne > $nl) {
                return ['code' => 'date_order_violation', 'fields' => [$earlier, $later]];
            }
        }
        return null;
    }

    /**
     * Whether a shift mode is known (an unknown mode is rejected, never mapped to a default).
     *
     * @param string $mode Shift mode.
     * @return bool
     */
    public static function is_valid_mode(string $mode): bool {
        return in_array($mode, [self::MODE_CALENDAR, self::MODE_SECONDS], true);
    }

    /**
     * Map a validated mode to its constant.
     *
     * @param string $mode Shift mode.
     * @return string
     */
    private static function normalise_mode(string $mode): string {
        return $mode === self::MODE_CALENDAR ? self::MODE_CALENDAR : self::MODE_SECONDS;
    }

    /**
     * Resolve the time zone for calendar-day arithmetic.
     *
     * @param string|null $name Time zone name; null = current user's time zone.
     * @return \DateTimeZone
     */
    private static function timezone(?string $name): \DateTimeZone {
        if ($name !== null && $name !== '') {
            return new \DateTimeZone($name);
        }
        return \core_date::get_user_timezone_object();
    }
}
