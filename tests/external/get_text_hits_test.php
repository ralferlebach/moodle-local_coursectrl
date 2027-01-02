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
 * PHPUnit tests for the get_text_hits external function.
 *
 * Covers the two rescan modes (rescan=true / rescan=false),
 * the response structure, and the capability gate.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\external;

use core_external\external_api;
use local_coursectrl\local\persistent\text_hit;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\external\get_text_hits::class)]
/**
 * Integration tests for get_text_hits.
 *
 * @runTestsInSeparateProcesses
 * @covers \local_coursectrl\external\get_text_hits
 */
final class get_text_hits_test extends \advanced_testcase {
    // Helpers.

    /**
     * Insert a single text_hit row and return its id.
     *
     * @param int    $courseid
     * @param int    $entityid
     * @param string $confidence
     * @return int
     */
    private function insert_hit(
        int $courseid,
        int $entityid,
        string $confidence = text_hit::CONFIDENCE_SAFE
    ): int {
        $hit = new text_hit(0, (object) [
            'courseid'        => $courseid,
            'entitytype'      => 'course',
            'entityid'        => $entityid,
            'fieldname'       => 'summary',
            'matchedtext'     => '01.06.2026',
            'normalizedvalue' => '2026-06-01',
            'confidence'      => $confidence,
            'contextjson'     => json_encode(['offset' => 3, 'pattern' => 'de_numeric']),
        ]);
        $hit->create();
        return (int) $hit->get('id');
    }

    // A3.1  rescan = false.

    /**
     * rescan=false returns cached rows without triggering a new scan.
     *
     * A pre-inserted row must appear in hits. The summary is not re-computed
     * when rescan=false, so only the hits array is asserted.
     */
    public function test_execute_rescan_false_returns_cached_hits(): void {
        $this->resetAfterTest();

        $course  = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $hitid = $this->insert_hit((int) $course->id, (int) $course->id);

        $result = get_text_hits::execute((int) $course->id, false);

        $this->assertArrayHasKey('hits', $result);
        $this->assertArrayHasKey('summary', $result);

        $ids = array_column($result['hits'], 'id');
        $this->assertContains($hitid, $ids);

        // Summary is not populated when rescan=false — only hits array matters.
        $this->assertCount(1, $result['hits']);
    }

    /**
     * rescan=false with no cached rows returns an empty hits array and zero summary.
     */
    public function test_execute_rescan_false_no_cache_returns_empty(): void {
        $this->resetAfterTest();

        $course  = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $result = get_text_hits::execute((int) $course->id, false);

        $this->assertEmpty($result['hits']);
        $this->assertEquals(0, $result['summary']['total']);
    }

    // A3.2  rescan = true.

    /**
     * rescan=true triggers a fresh scan; a dated course summary produces hits.
     */
    public function test_execute_rescan_true_produces_hits_for_dated_course(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course([
            'summary'       => '<p>Abgabe bis 01.06.2026 um 23:59 Uhr.</p>',
            'summaryformat' => FORMAT_HTML,
        ]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        $result = get_text_hits::execute((int) $course->id, true);

        $this->assertArrayHasKey('hits', $result);
        $this->assertArrayHasKey('summary', $result);

        // At minimum the structure contract must be satisfied.
        $this->assertIsArray($result['hits']);
        foreach ($result['hits'] as $hit) {
            $this->assertArrayHasKey('id', $hit);
            $this->assertArrayHasKey('entitytype', $hit);
            $this->assertArrayHasKey('entityid', $hit);
            $this->assertArrayHasKey('fieldname', $hit);
            $this->assertArrayHasKey('matchedtext', $hit);
            $this->assertArrayHasKey('normalizedvalue', $hit);
            $this->assertArrayHasKey('confidence', $hit);
            $this->assertArrayHasKey('contextjson', $hit);
        }
    }

    /**
     * rescan=true purges previously cached rows before writing new ones.
     */
    public function test_execute_rescan_true_purges_stale_cache(): void {
        global $DB;
        $this->resetAfterTest();

        $course  = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);

        // Insert stale cached row.
        $this->insert_hit((int) $course->id, (int) $course->id);
        $this->assertEquals(
            1,
            $DB->count_records('local_coursectrl_text_hit', ['courseid' => $course->id])
        );

        // Rescan a course with no date text — all cached rows should disappear.
        get_text_hits::execute((int) $course->id, true);

        // DB now reflects the real scan result for a course with no dates.
        $count = $DB->count_records('local_coursectrl_text_hit', ['courseid' => $course->id]);
        $this->assertEquals(0, $count);
    }

    // A3.3  capability gate.

    /**
     * An unenrolled user triggers require_login_exception.
     */
    public function test_execute_blocks_unenrolled_user(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $user   = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->expectException(\require_login_exception::class);
        get_text_hits::execute((int) $course->id, false);
    }

    /**
     * An enrolled student (no local/coursectrl:view) triggers required_capability_exception.
     */
    public function test_execute_blocks_student_without_capability(): void {
        $this->resetAfterTest();

        $course  = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $this->expectException(\required_capability_exception::class);
        get_text_hits::execute((int) $course->id, false);
    }

    /**
     * A failing scan is reported as failed, not as "no hits" (Local #74).
     */
    public function test_execute_reports_failed_scan(): void {
        $this->resetAfterTest();
        $course  = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $this->insert_hit((int) $course->id, (int) $course->id);
        // Make the inventory fail: the course disappears from under the scan.
        $failing = new class extends \local_coursectrl\local\inventory\inventory_service {
            /**
             * Fail.
             *
             * @param int $courseid Course id.
             * @return \local_coursectrl\local\inventory\inventory_snapshot Never returns.
             */
            public function build_for_course(int $courseid): \local_coursectrl\local\inventory\inventory_snapshot {
                throw new \coding_exception('inventory broken');
            }
        };
        $external = new class extends get_text_hits {
            /** @var \local_coursectrl\local\inventory\inventory_service|null Inventory to use. */
            public static $inventory = null;

            /**
             * Manager with the failing inventory.
             *
             * @return \local_coursectrl\manager\textreview_manager
             */
            protected static function create_manager(): \local_coursectrl\manager\textreview_manager {
                return new \local_coursectrl\manager\textreview_manager(null, null, static::$inventory);
            }
        };
        $external::$inventory = $failing;
        $result = $external::execute((int) $course->id, true);
        $result = \core_external\external_api::clean_returnvalue(get_text_hits::execute_returns(), $result);

        $this->assertDebuggingCalled();
        $this->assertSame(get_text_hits::SCAN_FAILED, $result['scanstatus']);
        $this->assertSame([], $result['hits']);
    }

    /**
     * The summary always matches the returned hits, and the status tells cached from fresh.
     */
    public function test_execute_summary_and_status(): void {
        $this->resetAfterTest();
        $course  = $this->getDataGenerator()->create_course(['summary' => '<p>Abgabe bis 01.06.2026.</p>']);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $none = get_text_hits::execute((int) $course->id, false);
        $this->assertSame(get_text_hits::SCAN_NOT_SCANNED, $none['scanstatus']);

        $fresh = get_text_hits::execute((int) $course->id, true);
        $this->assertSame(get_text_hits::SCAN_OK, $fresh['scanstatus']);
        $this->assertSame(count($fresh['hits']), $fresh['summary']['total']);
        $this->assertGreaterThanOrEqual(1, $fresh['summary']['total']);

        $cached = get_text_hits::execute((int) $course->id, false);
        $this->assertSame(get_text_hits::SCAN_CACHED, $cached['scanstatus']);
        $this->assertSame($fresh['summary'], $cached['summary']);
        \core_external\external_api::clean_returnvalue(get_text_hits::execute_returns(), $cached);
    }

    /**
     * A scan without hits is "ok" with zero hits and the course counts as scanned.
     */
    public function test_execute_zero_hits_is_a_result(): void {
        $this->resetAfterTest();
        $course  = $this->getDataGenerator()->create_course(['summary' => '<p>No dates.</p>']);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);

        $result = get_text_hits::execute((int) $course->id, true);
        $this->assertSame(get_text_hits::SCAN_OK, $result['scanstatus']);
        $this->assertSame(0, $result['summary']['total']);

        $again = get_text_hits::execute((int) $course->id, false);
        $this->assertSame(get_text_hits::SCAN_CACHED, $again['scanstatus']);
    }

    /**
     * A rescan while another scan of the course runs answers "busy" (Local #74, AK3).
     */
    public function test_execute_busy_while_scanning(): void {
        $this->resetAfterTest();
        $course  = $this->getDataGenerator()->create_course(['summary' => '<p>Abgabe bis 01.06.2026.</p>']);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        // Database lock rows are not re-entrant, so this process can play the other request.
        set_config('lock_factory', '\\core\\lock\\db_record_lock_factory');
        $lock = \core\lock\lock_config::get_lock_factory('local_coursectrl_textscan')
            ->get_lock('course_' . $course->id, 0);
        try {
            $result = get_text_hits::execute((int) $course->id, true);
        } finally {
            $lock->release();
        }
        $result = \core_external\external_api::clean_returnvalue(get_text_hits::execute_returns(), $result);
        $this->assertSame(get_text_hits::SCAN_BUSY, $result['scanstatus']);
        $this->assertSame('unscanned', $result['scanstate']);
        $this->assertSame([], $result['hits']);
    }

    /**
     * Names that contain markup pass the check of the web service and arrive as stored.
     */
    public function test_names_with_markup(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'content' => 'Until 20.03.2027']);
        $name = 'Goal <b>one</b> "<5"';
        $DB->set_field('page', 'name', $name, ['id' => $page->id]);
        $DB->set_field('course', 'fullname', $name, ['id' => $course->id]);
        rebuild_course_cache($course->id, true);
        $clean = fn (string $class, array $result) => external_api::clean_returnvalue($class::execute_returns(), $result);
        $hits = $clean(get_text_hits::class, get_text_hits::execute((int) $course->id));
        $this->assertSame([$name], array_column($hits['hits'], 'cmname'));
        $inventory = $clean(get_inventory::class, get_inventory::execute((int) $course->id));
        $this->assertSame($name, $inventory['course']['fullname']);
        $this->assertSame([$name], array_column($inventory['cms'], 'name'));
    }
}
