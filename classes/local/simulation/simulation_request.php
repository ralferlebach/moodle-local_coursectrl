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
 * What the simulation page shows: the active scenario and the messages of its creation.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class simulation_request {
    /** @var simulation_scenario|null Active scenario, null for an empty form. */
    public readonly ?simulation_scenario $scenario;

    /** @var string Store token of the scenario ('' when not stored). */
    public readonly string $token;

    /** @var array[] Notices and conflicts: ['code' => string, ...]. */
    public readonly array $messages;

    /** @var string[] Error codes that prevented a run. */
    public readonly array $errors;

    /** @var string Origin: form, legacy_link, finding, none. */
    public readonly string $origin;

    /**
     * Constructor.
     *
     * @param simulation_scenario|null $scenario Scenario.
     * @param string $token Store token.
     * @param array $messages Notices and conflicts.
     * @param string[] $errors Error codes.
     * @param string $origin Origin.
     */
    public function __construct(
        ?simulation_scenario $scenario,
        string $token = '',
        array $messages = [],
        array $errors = [],
        string $origin = 'none'
    ) {
        $this->scenario = $scenario;
        $this->token = $token;
        $this->messages = $messages;
        $this->errors = $errors;
        $this->origin = $origin;
    }

    /**
     * Combine notices and conflicts of simulation_scenario::from_payload() into one list.
     *
     * @param array $result Result of from_payload().
     * @return array[]
     */
    public static function messages_from(array $result): array {
        $messages = [];
        foreach ($result['notices'] as $notice) {
            $messages[] = ['kind' => 'notice'] + $notice;
        }
        foreach ($result['conflicts'] as $conflict) {
            $messages[] = ['kind' => 'conflict', 'code' => 'conflict_' . $conflict['rule']] + $conflict;
        }
        return $messages;
    }
}
