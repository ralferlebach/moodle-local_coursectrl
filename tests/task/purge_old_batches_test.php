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
 * Tests for the batch history purge task.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\task;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\task\purge_old_batches::class)]
/**
 * The count limit keeps the newest batches per course, in both code paths.
 *
 * @covers \local_coursectrl\task\purge_old_batches
 */
final class purge_old_batches_test extends \advanced_testcase {
    /**
     * Insert three batches for one course with increasing creation times.
     *
     * @return int[] Batch ids, oldest first.
     */
    private function create_batches(): array {
        global $DB;
        $course = $this->getDataGenerator()->create_course();
        $ids = [];
        foreach ([1000, 2000, 3000] as $time) {
            $ids[] = (int) $DB->insert_record('local_coursectrl_batch', (object) [
                'courseid' => $course->id,
                'userid' => 2,
                'action' => 'shift_dates',
                'payloadjson' => '{}',
                'status' => 'executed',
                'timecreated' => $time,
                'timemodified' => $time,
            ]);
        }
        return $ids;
    }

    /**
     * Data provider: purge method name.
     *
     * @return array
     */
    public static function method_provider(): array {
        return ['window function path' => ['purge_by_count'], 'per-course fallback path' => ['purge_by_count_legacy']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('method_provider')]
    /**
     * With a limit of one, only the newest batch of the course survives.
     *
     * @dataProvider method_provider
     * @param string $method Purge implementation under test.
     */
    public function test_count_limit_keeps_newest(string $method): void {
        global $DB;
        $this->resetAfterTest();
        [$oldest, $middle, $newest] = $this->create_batches();
        $task = new purge_old_batches();
        $call = new \ReflectionMethod($task, $method);
        $deleted = $call->invoke($task, $DB, 1);
        $this->assertSame(2, $deleted);
        $this->assertTrue($DB->record_exists('local_coursectrl_batch', ['id' => $newest]));
        $this->assertFalse($DB->record_exists('local_coursectrl_batch', ['id' => $oldest]));
        $this->assertFalse($DB->record_exists('local_coursectrl_batch', ['id' => $middle]));
    }
}
