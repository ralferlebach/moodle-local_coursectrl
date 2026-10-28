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
 * Unit tests for the deprecated simulation_state_normalizer adapter.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\simulation;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\simulation_state_normalizer::class)]
/**
 * The adapter follows simulation_state_model: checkboxes win over a leftover grade (issue #68).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\simulation\simulation_state_normalizer
 */
final class simulation_state_normalizer_test extends \basic_testcase {
    /**
     * Old-style meta: completion requires a pass grade of 50 %.
     *
     * @return array
     */
    private function meta_with_pass(): array {
        return ['completion_requires_pass' => true, 'gradepass_pct' => 50.0, 'completion_enabled' => true,
            'has_pass_grade' => true];
    }

    /**
     * Old-style meta: completion without pass grade.
     *
     * @return array
     */
    private function meta_no_pass(): array {
        return ['completion_requires_pass' => false, 'gradepass_pct' => 0.0, 'completion_enabled' => true,
            'has_pass_grade' => false];
    }

    /**
     * Completion requiring a pass and "passed" checked: completed with pass, grade at the pass grade.
     */
    public function test_completed_and_passed_get_pass_grade(): void {
        $result = simulation_state_normalizer::normalise([5 => 1], [5 => 1], [], [5 => $this->meta_with_pass()], [5]);
        $this->assertSame(2, $result['completions'][5]);
        $this->assertEquals(50.0, $result['grades'][5]);
    }

    /**
     * Completion requiring a pass without "passed" is withdrawn instead of re-checking "passed".
     */
    public function test_completion_without_pass_is_withdrawn(): void {
        $result = simulation_state_normalizer::normalise([5 => 1], [], [], [5 => $this->meta_with_pass()], [5]);
        $this->assertSame(0, $result['completions'][5]);
        $this->assertArrayNotHasKey(5, $result['grades']);
    }

    /**
     * Issue #68: a leftover passing grade does not re-check a cleared "passed" box.
     */
    public function test_leftover_grade_does_not_repass(): void {
        $result = simulation_state_normalizer::normalise([], [], [5 => '80'], [5 => $this->meta_with_pass()], [5]);
        $this->assertSame(0, $result['completions'][5]);
        $this->assertArrayNotHasKey(5, $result['grades']);
    }

    /**
     * A grade below the pass grade with completion and no requirement maps to "complete, failed".
     */
    public function test_completed_below_pass_grade_is_failed(): void {
        $meta = ['completion_requires_pass' => false, 'gradepass_pct' => 60.0, 'completion_enabled' => true,
            'has_pass_grade' => true];
        $result = simulation_state_normalizer::normalise([5 => 1], [], [5 => '30'], [5 => $meta], [5]);
        $this->assertSame(3, $result['completions'][5]);
        $this->assertEquals(30.0, $result['grades'][5]);
    }

    /**
     * Without pass grade the completion state is plain "complete".
     */
    public function test_completion_without_pass_grade(): void {
        $result = simulation_state_normalizer::normalise([5 => 1], [], [], [5 => $this->meta_no_pass()], [5]);
        $this->assertSame(1, $result['completions'][5]);
    }

    /**
     * Unknown cmids are ignored; empty and zero grades stay distinct; invalid grades are ignored.
     */
    public function test_input_validation(): void {
        $metas = [5 => $this->meta_no_pass(), 6 => $this->meta_no_pass(), 7 => $this->meta_no_pass()];
        $result = simulation_state_normalizer::normalise(
            [],
            [],
            [5 => '', 6 => '0', 7 => 'abc', 99 => '10'],
            $metas,
            [5, 6, 7]
        );
        $this->assertArrayNotHasKey(99, $result['completions']);
        $this->assertArrayNotHasKey(5, $result['grades']);
        $this->assertSame(0.0, $result['grades'][6]);
        $this->assertArrayNotHasKey(7, $result['grades']);
    }

    /**
     * Grades are clamped to 0..100 and the new meta format is accepted too.
     */
    public function test_clamp_and_new_meta(): void {
        $meta = simulation_state_model::meta(['completion_enabled' => true, 'grade_enabled' => true]);
        $result = simulation_state_normalizer::normalise([], [], [5 => '150'], [5 => $meta], [5]);
        $this->assertEquals(100.0, $result['grades'][5]);
    }
}
