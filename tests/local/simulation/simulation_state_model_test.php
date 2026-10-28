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

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\simulation_state_model::class)]
/**
 * Contract test: simulation_state_model against the shared golden vectors (issue #68).
 *
 * The AMD module local_coursectrl/simulation_state runs the same vectors in
 * tests/js/simulation_state.test.js, so PHP and JavaScript cannot drift apart.
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\simulation\simulation_state_model
 */
final class simulation_state_model_test extends \basic_testcase {
    /**
     * Load the golden vectors.
     *
     * @return array
     */
    private function vectors(): array {
        $json = file_get_contents(__DIR__ . '/../../fixtures/simulation_state_vectors.json');
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Normalise JSON numbers so 50 and 50.0 compare equal.
     *
     * @param mixed $value Value from JSON or from the model.
     * @return mixed
     */
    private function canon($value) {
        if (is_array($value)) {
            return array_map(fn($v) => $this->canon($v), $value);
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        return $value;
    }

    /**
     * The contract version matches the fixture.
     */
    public function test_version(): void {
        $this->assertSame($this->vectors()['version'], simulation_state_model::VERSION);
    }

    /**
     * Every action sequence produces the expected states and visible follow-up changes.
     */
    public function test_action_sequences(): void {
        $vectors = $this->vectors();
        foreach ($vectors['sequences'] as $seq) {
            $meta = $vectors['meta'][$seq['meta']];
            $state = $seq['initial'] ?? simulation_state_model::empty_state();
            foreach ($seq['steps'] as $i => $step) {
                $label = $seq['name'] . ', step ' . ($i + 1);
                $result = simulation_state_model::apply_action($state, $step['field'], $step['value'], $meta);
                $this->assertSame($this->canon($step['state']), $this->canon($result['state']), $label);
                $this->assertSame($this->canon($step['changes']), $this->canon($result['changes']), $label);
                $this->assertSame([], simulation_state_model::normalise($result['state'], $meta)['conflicts'], $label);
                $state = $result['state'];
            }
        }
    }

    /**
     * Final states are normalised by a fixed priority, conflicts are reported, and the result is idempotent.
     */
    public function test_normalise(): void {
        $vectors = $this->vectors();
        foreach ($vectors['normalise'] as $vec) {
            $meta = $vectors['meta'][$vec['meta']];
            $result = simulation_state_model::normalise($vec['input'], $meta);
            $this->assertSame($this->canon($vec['state']), $this->canon($result['state']), $vec['name']);
            $this->assertSame($this->canon($vec['conflicts']), $this->canon($result['conflicts']), $vec['name']);
            $again = simulation_state_model::normalise($result['state'], $meta);
            $this->assertSame([], $again['conflicts'], $vec['name']);
            $this->assertSame($this->canon($result['state']), $this->canon($again['state']), $vec['name']);
        }
    }

    /**
     * Completion states for the rule engine.
     */
    public function test_completion_state(): void {
        $vectors = $this->vectors();
        foreach ($vectors['completion_state'] as $vec) {
            $this->assertSame(
                $vec['expected'],
                simulation_state_model::completion_state($vec['state'], $vectors['meta'][$vec['meta']]),
                json_encode($vec)
            );
        }
    }

    /**
     * Grade parsing keeps empty and zero apart and rejects non-numbers.
     */
    public function test_parse_grade(): void {
        foreach ($this->vectors()['parse_grade'] as $vec) {
            $this->assertSame(
                $this->canon(['valid' => $vec['valid'], 'value' => $vec['value'], 'clamped' => $vec['clamped']]),
                $this->canon(simulation_state_model::parse_grade($vec['raw'])),
                json_encode($vec['raw'])
            );
        }
    }

    /**
     * Property check: random action sequences always end in a normalised state.
     */
    public function test_random_sequences_stay_consistent(): void {
        $vectors = $this->vectors();
        mt_srand(4711);
        $fields = ['completed', 'passed', 'grade'];
        foreach ($vectors['meta'] as $metaname => $meta) {
            $state = simulation_state_model::empty_state();
            for ($i = 0; $i < 500; $i++) {
                $field = $fields[mt_rand(0, 2)];
                if ($field === 'grade') {
                    $value = mt_rand(0, 4) === 0 ? null : mt_rand(0, 1000) / 10;
                } else {
                    $value = (bool) mt_rand(0, 1);
                }
                $state = simulation_state_model::apply_action($state, $field, $value, $meta)['state'];
                $this->assertSame([], simulation_state_model::normalise($state, $meta)['conflicts'], $metaname . ' #' . $i);
            }
        }
    }
}
