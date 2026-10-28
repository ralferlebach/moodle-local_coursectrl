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

    /** @var int Delta in seconds. */
    private int $delta;

    /** @var string Shift mode. */
    private string $mode;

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
     */
    private function __construct(int $delta, string $mode, \DateTimeZone $timezone, ?array $fields, array $expected) {
        $this->delta = $delta;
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
        } else if (is_string($raw) && preg_match('/^[+-]?\d{1,12}$/', trim($raw))) {
            $value = (int) trim($raw);
        } else {
            return null;
        }
        if ($value > self::MAX_DELTA || $value < -self::MAX_DELTA) {
            return null;
        }
        return $value;
    }

    /**
     * Build a plan from a validated delta (manager-level code paths).
     *
     * @param int         $delta    Delta in seconds; must come from parse_delta().
     * @param string      $mode     Shift mode.
     * @param string|null $timezone Time zone name; null = current user's time zone.
     * @return self
     */
    public static function from_delta(int $delta, string $mode = self::MODE_CALENDAR, ?string $timezone = null): self {
        if (self::parse_delta($delta) === null) {
            throw new \coding_exception('Unvalidated shift delta');
        }
        return new self($delta, self::normalise_mode($mode), self::timezone($timezone), null, []);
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
        if ($delta === null) {
            return ['valid' => false, 'errors' => [['code' => 'invalid_delta']], 'plan' => null];
        }
        $mode = (string) ($payload['shiftmode'] ?? self::MODE_CALENDAR);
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
        return ['valid' => true, 'errors' => [], 'plan' => new self($delta, $mode, $tz, $fields, $expected)];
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
        if ($old === 0 || $this->delta === 0) {
            return $old;
        }
        if ($this->mode === self::MODE_SECONDS) {
            return $old + $this->delta;
        }
        $days = intdiv($this->delta, 86400);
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
     * Normalise a mode name.
     *
     * @param string $mode Mode.
     * @return string
     */
    private static function normalise_mode(string $mode): string {
        return $mode === self::MODE_SECONDS ? self::MODE_SECONDS : self::MODE_CALENDAR;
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
