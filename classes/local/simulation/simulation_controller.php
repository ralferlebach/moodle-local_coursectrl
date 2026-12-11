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
 * Request handling of the simulation tab (issues #67, #69).
 *
 * Every way into a simulation ends in the same place: a validated simulation_scenario in
 * the session store, addressed by a token in the URL (post/redirect/get). checks.php only
 * reads the request and redirects; this class holds the logic so it can be tested.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class simulation_controller {
    /** @var course_meta Course metadata. */
    private course_meta $meta;

    /**
     * Constructor.
     *
     * @param course_meta $meta Course metadata.
     */
    public function __construct(course_meta $meta) {
        $this->meta = $meta;
    }

    /**
     * Create a scenario from submitted fields and store it.
     *
     * @param array $fields Request fields (see scenario_request_parser).
     * @param string $raw Raw urlencoded body or query string for the duplicate check.
     * @param string $origin form or legacy_link.
     * @return array{token: ?string, errors: string[], messages: array[]}
     */
    public function create(array $fields, string $raw, string $origin = 'form'): array {
        $duplicates = scenario_request_parser::find_duplicates($raw);
        if (!empty($duplicates)) {
            return ['token' => null, 'errors' => ['scenario_duplicate_field'],
                'messages' => [['kind' => 'error', 'code' => 'scenario_duplicate_field',
                    'fields' => implode(', ', $duplicates)]]];
        }
        $timestamp = scenario_request_parser::timestamp_from_fields(
            (string) ($fields['simdate'] ?? ''),
            (string) ($fields['simtime'] ?? '')
        );
        if ($timestamp === null) {
            if ($origin === 'legacy_link' && ($fields['simdate'] ?? '') === '') {
                $timestamp = time();
            } else {
                return ['token' => null, 'errors' => ['scenario_timestamp'], 'messages' => []];
            }
        }
        $json = (string) ($fields['scenario'] ?? '');
        if ($json !== '') {
            $parsed = scenario_request_parser::payload_from_json($json, $timestamp, $fields);
            if ($parsed['error'] !== null) {
                return ['token' => null, 'errors' => [$parsed['error']], 'messages' => []];
            }
            $payload = $parsed['payload'];
        } else {
            $payload = scenario_request_parser::payload_from_fields($fields, $timestamp);
        }
        return $this->store($payload, $origin);
    }

    /**
     * Validate an untrusted payload and store the scenario.
     *
     * @param array $payload Payload.
     * @param string $origin Origin label.
     * @return array{token: ?string, errors: string[], messages: array[]}
     */
    public function store(array $payload, string $origin): array {
        $result = simulation_scenario::from_payload(
            $payload,
            $this->meta->courseid,
            $this->meta->cmmeta,
            $this->meta->groupids,
            $this->meta->groupingids,
            $this->meta->revision,
            $this->meta->groupinggroups
        );
        $messages = simulation_request::messages_from($result);
        if ($result['scenario'] === null) {
            return ['token' => null, 'errors' => $result['errors'], 'messages' => $messages];
        }
        $token = scenario_store::put($result['scenario'], $messages, $origin);
        return ['token' => $token, 'errors' => [], 'messages' => $messages];
    }

    /**
     * Create the witness scenario of a persisted deep-analysis finding.
     *
     * @param int $riskid Id in local_coursectrl_risk; must belong to the course.
     * @return array{token: ?string, errors: string[], messages: array[]}
     */
    public function from_finding(int $riskid): array {
        global $DB;
        $row = $DB->get_record('local_coursectrl_risk', ['id' => $riskid, 'courseid' => $this->meta->courseid]);
        $detail = $row ? json_decode($row->detailsjson, true) : null;
        if (!is_array($detail)) {
            return ['token' => null, 'errors' => ['scenario_finding_missing'], 'messages' => []];
        }
        if (!empty($detail['witness_scenario']) && is_array($detail['witness_scenario'])) {
            return $this->store($detail['witness_scenario'], 'finding');
        }
        // Findings without a witness journey (e.g. date conflicts) open the relevant point in time.
        $timestamp = (int) ($detail['ts_field'] ?? $detail['ts_early'] ?? 0);
        if ($timestamp <= 0) {
            return ['token' => null, 'errors' => ['scenario_finding_missing'], 'messages' => []];
        }
        return $this->store(['version' => simulation_scenario::VERSION, 'timestamp' => $timestamp, 'cms' => []], 'finding');
    }

    /**
     * Load the scenario addressed by a token.
     *
     * @param string $token Token from the URL ('' for none).
     * @return simulation_request
     */
    public function load(string $token): simulation_request {
        if ($token === '') {
            return new simulation_request(null);
        }
        $entry = scenario_store::get($this->meta->courseid, $token);
        if ($entry === null) {
            return new simulation_request(null, '', [['kind' => 'notice', 'code' => 'scenario_expired']], [], 'none');
        }
        $data = $entry['scenario'];
        $scenario = new simulation_scenario(
            $this->meta->courseid,
            (int) $data['timestamp'],
            (array) $data['groupids'],
            (array) $data['groupingids'],
            (array) $data['cms'],
            (string) $data['revision']
        );
        $messages = $entry['messages'];
        if ($scenario->revision !== $this->meta->revision) {
            // The course changed since the run: re-validate against the current structure.
            $result = simulation_scenario::from_payload(
                json_decode($scenario->to_json(), true),
                $this->meta->courseid,
                $this->meta->cmmeta,
                $this->meta->groupids,
                $this->meta->groupingids,
                $this->meta->revision,
                $this->meta->groupinggroups
            );
            if ($result['scenario'] === null) {
                return new simulation_request(null, '', simulation_request::messages_from($result), $result['errors']);
            }
            $scenario = $result['scenario'];
            $messages = array_merge($messages, simulation_request::messages_from($result));
        }
        return new simulation_request($scenario, $token, $messages, [], (string) $entry['origin']);
    }

    /**
     * Whether a GET request carries an old-style scenario in its query string.
     *
     * @param array $query Query parameters ($_GET).
     * @return bool
     */
    public static function is_legacy_query(array $query): bool {
        return !empty($query['run']);
    }
}
