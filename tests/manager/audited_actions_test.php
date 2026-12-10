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
 * Every change runs through an audited service; every write entry point checks the same things (#50).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\local\persistent\text_hit;

#[\PHPUnit\Framework\Attributes\CoversClass(batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(rollback_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(textreview_manager::class)]
/**
 * Audited actions and entry-point contract.
 *
 * @covers \local_coursectrl\manager\batch_manager
 * @covers \local_coursectrl\manager\rollback_manager
 * @covers \local_coursectrl\manager\textreview_manager
 */
final class audited_actions_test extends \advanced_testcase {
    /**
     * The checks page's "show" fix is a batch with snapshot, history row and undo.
     */
    public function test_unhide_is_an_undoable_batch(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $shown = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $sink = $this->redirectEvents();

        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            batch_manager::ACTION_UNHIDE,
            [],
            [(int) $hidden->cmid, (int) $shown->cmid],
            2
        );

        $this->assertSame('1', (string) $DB->get_field('course_modules', 'visible', ['id' => $hidden->cmid]));
        $batch = $DB->get_record('local_coursectrl_batch', ['id' => $batchid]);
        $this->assertSame(['unhide_cms', 'executed'], [$batch->action, $batch->status]);
        $items = $DB->get_records('local_coursectrl_batch_item', ['batchid' => $batchid], 'entityid');
        $this->assertCount(2, $items);
        $this->assertSame(1, $DB->count_records('local_coursectrl_snapshot', ['batchid' => $batchid,
            'component' => 'core_cmvisibility']));
        $names = array_map(fn ($e) => $e->eventname, $sink->get_events());
        $this->assertContains('\\local_coursectrl\\event\\batch_created', $names);
        $this->assertContains('\\local_coursectrl\\event\\batch_executed', $names);

        $undo = (new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2);
        $this->assertTrue($undo['success']);
        $this->assertSame('0', (string) $DB->get_field('course_modules', 'visible', ['id' => $hidden->cmid]));
        $this->assertSame('1', (string) $DB->get_field('course_modules', 'visible', ['id' => $shown->cmid]));
    }

    /**
     * Showing an activity that was hidden again by someone else is not undone over that change,
     * and a module of another course rejects the whole request without a trace.
     */
    public function test_unhide_conflicts_and_foreign_modules(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $hidden = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'visible' => 0]);
        $foreign = $this->getDataGenerator()->create_module('page', ['course' => $other->id, 'visible' => 0]);

        try {
            (new batch_manager())->execute(
                (int) $course->id,
                batch_manager::ACTION_UNHIDE,
                [],
                [(int) $hidden->cmid, (int) $foreign->cmid],
                2
            );
            $this->fail('A module of another course must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidcmid', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch'));
        $this->assertSame('0', (string) $DB->get_field('course_modules', 'visible', ['id' => $hidden->cmid]));
        $this->assertSame('0', (string) $DB->get_field('course_modules', 'visible', ['id' => $foreign->cmid]));

        $batchid = (new batch_manager())->execute(
            (int) $course->id,
            batch_manager::ACTION_UNHIDE,
            [],
            [(int) $hidden->cmid],
            2
        );
        set_coursemodule_visible((int) $hidden->cmid, 0);
        set_coursemodule_visible((int) $hidden->cmid, 1);
        // Toggled in between but visible again: the batch's after-state holds, so the undo runs.
        $this->assertTrue((new rollback_manager())->rollback_batch((int) $course->id, $batchid, 2)['success']);

        $second = (new batch_manager())->execute(
            (int) $course->id,
            batch_manager::ACTION_UNHIDE,
            [],
            [(int) $hidden->cmid],
            2
        );
        set_coursemodule_visible((int) $hidden->cmid, 0);
        $undo = (new rollback_manager())->rollback_batch((int) $course->id, $second, 2);
        $this->assertFalse($undo['success']);
        $this->assertSame('changed_since_batch', $undo['error']);
    }

    /**
     * Applying text changes records a batch with the text before and after, and events.
     */
    public function test_text_changes_are_audited(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '<p>Abgabe bis 01.06.2026 um 23:59 Uhr.</p>',
            'summaryformat' => FORMAT_HTML]);
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $manager = new textreview_manager();
        $manager->scan_course((int) $course->id);
        $hitids = array_map(
            fn ($h) => (int) $h->get('id'),
            $manager->get_hits((int) $course->id, text_hit::CONFIDENCE_SAFE)
        );
        $this->assertNotEmpty($hitids, 'The course summary date must be found as a safe hit.');
        $sink = $this->redirectEvents();

        $result = $manager->apply_changes((int) $course->id, $hitids, DAYSECS);

        $batch = $DB->get_record('local_coursectrl_batch', ['id' => $result['batchid']], '*', MUST_EXIST);
        $this->assertSame(
            ['apply_text_changes', 'executed', (string) $teacher->id],
            [$batch->action, $batch->status, (string) $batch->userid]
        );
        $item = $DB->get_record('local_coursectrl_batch_item', ['batchid' => $batch->id], '*', MUST_EXIST);
        $audit = json_decode($item->resultjson, true);
        $this->assertSame(
            ['course', (string) $course->id, 'core_text', 'success'],
            [$item->entitytype, (string) $item->entityid, $item->component, $item->status]
        );
        $this->assertStringContainsString('01.06.2026', $audit['before']);
        $this->assertStringContainsString('02.06.2026', $audit['after']);
        $this->assertSame($audit['after'], $DB->get_field('course', 'summary', ['id' => $course->id]));
        $names = array_map(fn ($e) => $e->eventname, $sink->get_events());
        $this->assertContains('\\local_coursectrl\\event\\batch_executed', $names);
        // No undo button for text batches: they have no snapshots.
        $this->assertSame(0, $DB->count_records('local_coursectrl_snapshot', ['batchid' => $batch->id]));
    }

    /**
     * Every script that changes data binds the course, logs in, checks the session key and the
     * capability before it writes, and delegates the write to a manager (static contract over the
     * full list of write entry points; the list itself is checked against the directory).
     */
    public function test_write_entry_points_share_one_contract(): void {
        global $CFG;
        $root = $CFG->dirroot . '/local/coursectrl/';
        $writers = [
            'shift.php' => ['local/coursectrl:bulkaction', 'batch_manager'],
            'execute.php' => ['local/coursectrl:bulkaction', 'batch_manager'],
            'fix_action.php' => ['local/coursectrl:bulkaction', 'batch_manager'],
            'rollback.php' => ['local/coursectrl:rollback', 'rollback_manager'],
        ];
        $direct = '/\\$DB->(update_record|set_field|insert_record|delete_records)|set_coursemodule_visible\\(/';
        foreach (glob($root . '*.php') as $file) {
            $source = file_get_contents($file);
            $name = basename($file);
            if (preg_match($direct, $source)) {
                $this->assertArrayHasKey($name, $writers, "$name writes directly and is not a known entry point");
            }
            if (!isset($writers[$name])) {
                continue;
            }
            [$capability, $service] = $writers[$name];
            $this->assertDoesNotMatchRegularExpression($direct, $source, "$name must delegate its writes");
            $this->assertStringContainsString('course_context_resolver::resolve(', $source, "$name course binding");
            $this->assertStringContainsString("require_capability('$capability'", $source, "$name capability");
            $this->assertStringContainsString($service, $source, "$name service");
            $sesskey = strpos($source, 'require_sesskey()');
            $login = strpos($source, 'require_login(');
            $write = strpos($source, 'new \\local_coursectrl\\manager\\' . $service);
            $this->assertNotFalse($write, "$name creates the $service");
            $this->assertNotFalse($sesskey, "$name sesskey");
            $this->assertNotFalse($login, "$name login");
            $this->assertLessThan($write, $sesskey, "$name checks the session key before the write");
            $this->assertLessThan($write, $login, "$name logs in before the write");
        }
        // External write functions validate the context and the capability, then use the services.
        foreach (['execute_bulk_action' => 'batch_manager', 'apply_text_changes' => 'textreview_manager'] as $class => $service) {
            $source = file_get_contents($root . "classes/external/$class.php");
            $this->assertStringContainsString('self::validate_context(', $source, $class);
            $this->assertStringContainsString("require_capability('local/coursectrl:bulkaction'", $source, $class);
            $this->assertStringContainsString($service, $source, $class);
            $this->assertDoesNotMatchRegularExpression($direct, $source, "$class must delegate its writes");
        }
    }
}
