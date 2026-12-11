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

/**
 * Session-bound store for simulation scenarios (issue #69).
 *
 * Persistence strategy: explicitly transient. Scenarios live in the Moodle session of the
 * teacher who created them, keyed by course and a random token. Nothing is written to the
 * database, so there is no personal data to export or delete, and a scenario ends with the
 * session. The token in the URL only addresses a scenario inside the owner's session; it is
 * useless in another session, which makes shared or leaked URLs harmless.
 *
 * Back/forward navigation re-opens the scenario of the URL. A newer run creates a new token
 * instead of overwriting an older one, so history entries never change their meaning.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class scenario_store {
    /** @var int Scenarios kept per course; the oldest is evicted first. */
    public const MAX_PER_COURSE = 20;

    /** @var int Lifetime of a stored scenario in seconds. */
    public const LIFETIME = 28800;

    /** @var string Session key. */
    private const KEY = 'local_coursectrl_simscenarios';

    /**
     * Store a scenario together with the messages of its creation.
     *
     * @param simulation_scenario $scenario Scenario.
     * @param array $messages Notices and conflicts to show with it.
     * @param string $origin How it was created: form, legacy_link, finding.
     * @return string Token.
     */
    public static function put(simulation_scenario $scenario, array $messages = [], string $origin = 'form'): string {
        global $SESSION;
        $all = self::all();
        $course = $all[$scenario->courseid] ?? [];
        $token = random_string(20);
        $course[$token] = [
            'json' => $scenario->to_json(),
            'messages' => $messages,
            'origin' => $origin,
            'created' => time(),
        ];
        uasort($course, fn($a, $b) => $a['created'] <=> $b['created']);
        while (count($course) > self::MAX_PER_COURSE) {
            array_shift($course);
        }
        $all[$scenario->courseid] = $course;
        $SESSION->{self::KEY} = $all;
        return $token;
    }

    /**
     * Load a stored scenario.
     *
     * @param int $courseid Course id; a token of another course is not found.
     * @param string $token Token.
     * @return array|null ['scenario' => array, 'messages' => array, 'origin' => string, 'created' => int]
     */
    public static function get(int $courseid, string $token): ?array {
        if (!preg_match('/^[A-Za-z0-9]{20}$/', $token)) {
            return null;
        }
        $entry = self::all()[$courseid][$token] ?? null;
        if ($entry === null || $entry['created'] < time() - self::LIFETIME) {
            return null;
        }
        $data = json_decode($entry['json'], true);
        if (!is_array($data) || (int) ($data['courseid'] ?? 0) !== $courseid) {
            return null;
        }
        return ['scenario' => $data] + $entry;
    }

    /**
     * Remove all scenarios of a course (explicit reset).
     *
     * @param int $courseid Course id.
     */
    public static function clear(int $courseid): void {
        global $SESSION;
        $all = self::all();
        unset($all[$courseid]);
        $SESSION->{self::KEY} = $all;
    }

    /**
     * All stored scenarios, without expired entries.
     *
     * @return array
     */
    private static function all(): array {
        global $SESSION;
        $all = isset($SESSION->{self::KEY}) && is_array($SESSION->{self::KEY}) ? $SESSION->{self::KEY} : [];
        $limit = time() - self::LIFETIME;
        foreach ($all as $courseid => $entries) {
            $all[$courseid] = array_filter($entries, fn($e) => ($e['created'] ?? 0) >= $limit);
            if (empty($all[$courseid])) {
                unset($all[$courseid]);
            }
        }
        return $all;
    }
}
