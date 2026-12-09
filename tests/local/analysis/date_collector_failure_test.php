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
 * Tests for the failure reporting of date_collector (Local #76).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

use local_coursectrl\manager\registry;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\date_collector::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\contract\abstract_activity_adapter::class)]
/**
 * A failing adapter must not silently drop dates.
 *
 * @covers \local_coursectrl\local\analysis\date_collector
 * @covers \local_coursectrl\local\contract\abstract_activity_adapter
 */
final class date_collector_failure_test extends \advanced_testcase {
    /**
     * Registry whose mod_assign adapter fails, all others real.
     *
     * @return registry
     */
    private function registry_with_failing_assign(): registry {
        $broken = new class extends \coursectrlmod_assign\adapter {
            /**
             * Fail the bulk read.
             *
             * @param int[] $cmids Course module ids.
             * @return array Never returns.
             */
            public function describe_instances(array $cmids): array {
                throw new \coding_exception('assign read failed');
            }
        };
        return new class ($broken) extends registry {
            /** @var \local_coursectrl\local\contract\activity_adapter Broken adapter. */
            private $broken;

            /**
             * Constructor.
             *
             * @param \local_coursectrl\local\contract\activity_adapter $broken Broken adapter.
             */
            public function __construct($broken) {
                parent::__construct();
                $this->broken = $broken;
            }

            /**
             * Return the broken adapter for mod_assign.
             *
             * @param string $component Component.
             * @return \local_coursectrl\local\contract\activity_adapter|null
             */
            public function get_for_component(string $component): ?\local_coursectrl\local\contract\activity_adapter {
                return $component === 'mod_assign' ? $this->broken : parent::get_for_component($component);
            }
        };
    }

    /**
     * The failing component is reported; other components still deliver their dates.
     */
    public function test_failing_adapter_is_reported(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => time() + DAYSECS]);
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'timeclose' => time() + DAYSECS]);
        $snapshot = (new \local_coursectrl\local\inventory\inventory_service())->build_for_course((int) $course->id);

        $collector = new date_collector($this->registry_with_failing_assign());
        $entries = $collector->collect($snapshot->cms);

        $this->assertDebuggingCalled();
        $this->assertSame(['mod_assign'], array_keys($collector->get_failures()));
        // Class and code only: the message never reaches the diagnosis (Local #76, AK1).
        $this->assertStringContainsString('coding_exception (codingerror)', $collector->get_failures()['mod_assign']);
        $this->assertStringNotContainsString('assign read failed', $collector->get_failures()['mod_assign']);
        $this->assertContains((int) $quiz->cmid, array_map('intval', array_column($entries, 'cmid')));

        // The next run starts clean.
        $collector->collect([]);
        $this->assertSame([], $collector->get_failures());
    }

    /**
     * The default per-instance read reports a failing instance instead of hiding it.
     */
    public function test_failing_describe_instance_is_reported(): void {
        $this->resetAfterTest();
        $adapter = new class extends \coursectrlmod_page\adapter {
            /**
             * Fail for every instance.
             *
             * @param int $cmid Course module id.
             * @return array Never returns.
             */
            public function describe_instance(int $cmid): array {
                throw new \coding_exception('instance broken');
            }
        };
        $result = $adapter->describe_instances([5]);

        $this->assertSame([], $result);
        $this->assertDebuggingCalled();
    }
}
