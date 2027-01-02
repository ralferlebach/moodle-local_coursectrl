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

namespace local_coursectrl\local\simulation;

use local_coursectrl\local\strict_json;

/**
 * Turns a simulation request into an untrusted scenario payload (issues #67, #69).
 *
 * Three request shapes are understood:
 *  - the JavaScript form: a "scenario" JSON field built from the client store,
 *  - the plain HTML form (no JavaScript): one canonical input per activity plus
 *    "sim_present[cmid]", so a missing checkbox is an explicit false,
 *  - legacy GET links (sim_complete/sim_passed/sim_grade/completions in the query).
 *
 * PHP keeps only the last value of a repeated key. A repeated per-activity key means two
 * inputs claim to be the source of the same value, so such a request is rejected instead of
 * guessing which copy is current (fail closed).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scenario_request_parser {
    /** @var string[] Scalar or per-activity fields that must appear at most once. */
    private const UNIQUE_FIELDS = ['scenario', 'simdate', 'simtime', 'sim_present', 'sim_complete',
        'sim_passed', 'sim_grade', 'completions'];

    /**
     * Find repeated simulation keys in a raw urlencoded body or query string.
     *
     * "groupids[]" style list keys may repeat; "sim_grade[14]" or "simdate" may not.
     *
     * @param string $raw Raw query string or application/x-www-form-urlencoded body.
     * @return string[] Repeated keys (decoded), empty when the request is unambiguous.
     */
    public static function find_duplicates(string $raw): array {
        $seen = [];
        $duplicates = [];
        if ($raw === '') {
            return [];
        }
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }
            $key = urldecode(explode('=', $pair, 2)[0]);
            $base = strstr($key, '[', true);
            $base = $base === false ? $key : $base;
            if (!in_array($base, self::UNIQUE_FIELDS, true)) {
                continue;
            }
            if (substr($key, -2) === '[]') {
                // An unindexed list entry for a per-activity field cannot be attributed.
                $duplicates[$key] = true;
                continue;
            }
            if (isset($seen[$key])) {
                $duplicates[$key] = true;
            }
            $seen[$key] = true;
        }
        return array_keys($duplicates);
    }

    /**
     * Build a payload from the plain form or a legacy link.
     *
     * @param array $fields Request fields: sim_present, sim_complete, sim_passed, sim_grade,
     *                      completions (legacy), groupids, groupingids.
     * @param int $timestamp Simulated timestamp, already converted in the user's timezone.
     * @return array Untrusted payload for simulation_scenario::from_payload().
     */
    public static function payload_from_fields(array $fields, int $timestamp): array {
        $present = self::int_keys($fields['sim_present'] ?? []);
        $complete = self::int_keys($fields['sim_complete'] ?? []);
        $passed = self::int_keys($fields['sim_passed'] ?? []);
        $grades = [];
        foreach ((array) ($fields['sim_grade'] ?? []) as $cmid => $raw) {
            if ((int) $cmid > 0 && is_scalar($raw)) {
                $grades[(int) $cmid] = (string) $raw;
            }
        }
        $legacy = [];
        foreach ((array) ($fields['completions'] ?? []) as $cmid => $state) {
            if ((int) $cmid > 0 && is_scalar($state)) {
                $legacy[(int) $cmid] = (int) $state;
            }
        }

        $cmids = array_unique(array_merge(
            array_keys($present),
            array_keys($complete),
            array_keys($passed),
            array_keys($grades),
            array_keys($legacy)
        ));
        sort($cmids);
        $cms = [];
        foreach ($cmids as $cmid) {
            $state = [
                'completed' => isset($complete[$cmid]),
                'passed' => isset($passed[$cmid]),
                'grade' => $grades[$cmid] ?? null,
            ];
            if (isset($legacy[$cmid]) && !isset($present[$cmid])) {
                // Old completion state integers: 1 complete, 2 complete and passed, 3 complete and failed.
                $state['completed'] = $state['completed'] || $legacy[$cmid] >= 1;
                $state['passed'] = $state['passed'] || $legacy[$cmid] === 2;
            }
            if ($state['grade'] !== null && trim($state['grade']) === '') {
                $state['grade'] = null;
            }
            $cms[(string) $cmid] = $state;
        }
        return [
            'version' => simulation_scenario::VERSION,
            'timestamp' => $timestamp,
            'groupids' => array_values(array_map('intval', (array) ($fields['groupids'] ?? []))),
            'groupingids' => array_values(array_map('intval', (array) ($fields['groupingids'] ?? []))),
            'cms' => $cms,
        ];
    }

    /**
     * Build a payload from the JSON field of the JavaScript form.
     *
     * Time and groups always come from the visible form fields; the JSON carries the
     * activity states of the client store.
     *
     * @param string $json JSON text.
     * @param int $timestamp Simulated timestamp.
     * @param array $fields Request fields with groupids and groupingids.
     * @return array{payload: ?array, error: ?string}
     */
    public static function payload_from_json(string $json, int $timestamp, array $fields): array {
        if (strlen($json) > simulation_scenario::MAX_PAYLOAD_BYTES) {
            return ['payload' => null, 'error' => 'scenario_too_large'];
        }
        // Repeated keys would let the last one win silently (#67).
        $data = strict_json::decode_array($json);
        if ($data === null || !isset($data['cms']) || !is_array($data['cms'])) {
            return ['payload' => null, 'error' => 'scenario_json'];
        }
        $cms = [];
        foreach ($data['cms'] as $cmid => $state) {
            if (!is_array($state)) {
                return ['payload' => null, 'error' => 'scenario_json'];
            }
            $cms[(string) (int) $cmid] = [
                'completed' => !empty($state['completed']),
                'passed' => !empty($state['passed']),
                'grade' => array_key_exists('grade', $state) && $state['grade'] !== null && $state['grade'] !== ''
                    ? $state['grade'] : null,
            ];
        }
        return [
            'payload' => [
                'version' => (int) ($data['version'] ?? simulation_scenario::VERSION),
                'timestamp' => $timestamp,
                'groupids' => array_values(array_map('intval', (array) ($fields['groupids'] ?? []))),
                'groupingids' => array_values(array_map('intval', (array) ($fields['groupingids'] ?? []))),
                'cms' => $cms,
            ],
            'error' => null,
        ];
    }

    /**
     * Convert a date and a time field in the user's timezone into a timestamp.
     *
     * @param string $date Date as YYYY-MM-DD.
     * @param string $time Time as HH:MM.
     * @return int|null Timestamp or null when the input is not a valid date/time.
     */
    public static function timestamp_from_fields(string $date, string $time): ?int {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($date), $d)) {
            return null;
        }
        $time = trim($time) === '' ? '00:00' : trim($time);
        if (!preg_match('/^(\d{2}):(\d{2})$/', $time, $t)) {
            return null;
        }
        [$year, $month, $day, $hour, $minute] = [(int) $d[1], (int) $d[2], (int) $d[3], (int) $t[1], (int) $t[2]];
        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $year < 1971 || $year > 2099) {
            return null;
        }
        return make_timestamp($year, $month, $day, $hour, $minute);
    }

    /**
     * Keys of a checkbox array whose value is set, as positive ints.
     *
     * @param mixed $raw Raw array.
     * @return array<int, true>
     */
    private static function int_keys($raw): array {
        $out = [];
        foreach ((array) $raw as $cmid => $value) {
            if ((int) $cmid > 0 && is_scalar($value) && (string) $value !== '' && (string) $value !== '0') {
                $out[(int) $cmid] = true;
            }
        }
        return $out;
    }
}
