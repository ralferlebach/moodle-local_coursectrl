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
 * Tests for entity_state (Local #41).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

use local_coursectrl\manager\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\shift\entity_state::class)]
/**
 * Reading and comparing the state a batch left behind.
 *
 * @covers \local_coursectrl\local\shift\entity_state
 */
final class entity_state_test extends \advanced_testcase {
    /**
     * Course-module and adapter state are read with the fields a snapshot covers.
     */
    public function test_read(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $due = mktime(12, 0, 0, 6, 1, 2026);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => $due,
            'completion' => COMPLETION_TRACKING_MANUAL, 'completionexpected' => $due + DAYSECS]);
        $registry = new registry();

        $core = entity_state::read(entity_state::CORE_COURSEMODULE, (int) $assign->cmid, $registry);
        $this->assertSame($due + DAYSECS, $core['completionexpected']);
        $this->assertIsString($core['availability']);

        $dates = entity_state::read('mod_assign', (int) $assign->cmid, $registry);
        $this->assertSame($due, $dates['duedate']);

        $this->assertNull(entity_state::read(entity_state::CORE_COURSEMODULE, 999999, $registry));
        $this->assertNull(entity_state::read('mod_doesnotexist', (int) $assign->cmid, $registry));
    }

    /**
     * Provide recorded and current states with the expected changed fields.
     *
     * @return array
     */
    public static function changed_provider(): array {
        return [
            'unchanged' => [['duedate' => 5, 'availability' => ''], ['duedate' => 5, 'availability' => ''], []],
            'extra current field ignored' => [['duedate' => 5], ['duedate' => 5, 'cutoffdate' => 9], []],
            'integer changed' => [['duedate' => 5, 'cutoffdate' => 7], ['duedate' => 6, 'cutoffdate' => 7], ['duedate']],
            'integer as string' => [['duedate' => 5], ['duedate' => '5'], []],
            'string changed' => [['availability' => '{"c":[]}'], ['availability' => ''], ['availability']],
            'field disappeared' => [['duedate' => 5, 'cutoffdate' => 7], ['duedate' => 5], ['cutoffdate']],
        ];
    }

    /**
     * Changed fields are reported, unchanged and extra fields are not.
     *
     * @dataProvider changed_provider
     * @param array $after Recorded post-batch state.
     * @param array $current Current state.
     * @param array $expected Expected changed fields.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('changed_provider')]
    public function test_changed_fields(array $after, array $current, array $expected): void {
        $this->assertSame($expected, entity_state::changed_fields($after, $current));
    }
}
