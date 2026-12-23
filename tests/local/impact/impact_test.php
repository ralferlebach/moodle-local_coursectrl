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
 * Tests of the comparison before and after a change (issue #57).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\impact;

use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\rollback_manager;
use local_coursectrl\output\impact_page;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\impact\course_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\impact\impact_report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\impact\impact_recorder::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\output\impact_page::class)]
/**
 * Real courses, real batches: the report has to match what Moodle's tables say.
 *
 * @covers \local_coursectrl\local\impact\course_state
 * @covers \local_coursectrl\local\impact\impact_report
 * @covers \local_coursectrl\local\impact\impact_recorder
 * @covers \local_coursectrl\output\impact_page
 */
final class impact_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var int[] Course module ids by name. */
    private array $cmids = [];

    /** @var int Now. */
    private int $now;

    /**
     * Quiz and assignment with dates, and a page that opens after the quiz and closes in five days.
     */
    protected function setUp(): void {
        global $DB, $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->now = time();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $soon = $this->now + 2 * DAYSECS;
        $this->cmids['gate'] = (int) $gen->create_module('url', ['course' => $this->course->id, 'name' => 'Gate',
            'completion' => COMPLETION_TRACKING_MANUAL, 'availability' => json_encode(['op' => '&', 'showc' => [true],
                'c' => [['type' => 'date', 'd' => '>=', 't' => $soon]]])])->cmid;
        $this->cmids['after'] = (int) $gen->create_module('page', ['course' => $this->course->id, 'name' => 'After',
            'completion' => COMPLETION_TRACKING_MANUAL, 'availability' => json_encode(['op' => '&', 'showc' => [true, true],
                'c' => [['type' => 'completion', 'cm' => $this->cmids['gate'], 'e' => 1],
                    ['type' => 'date', 'd' => '<', 't' => $this->now + 5 * DAYSECS]]])])->cmid;
        $this->cmids['quiz'] = (int) $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Quiz',
            'timeopen' => $this->now + DAYSECS, 'timeclose' => $this->now + 3 * DAYSECS])->cmid;
        $this->cmids['assign'] = (int) $gen->create_module('assign', ['course' => $this->course->id, 'name' => 'Assign',
            'duedate' => $this->now + 3 * DAYSECS, 'allowsubmissionsfromdate' => 0, 'cutoffdate' => 0,
            'gradingduedate' => 0])->cmid;
        $DB->insert_record('course_completion_criteria', (object) ['course' => $this->course->id, 'criteriatype' => 4,
            'module' => 'page', 'moduleinstance' => $this->cmids['after']]);
        // The generator does not create the events that saving the form creates.
        course_module_update_calendar_events('assign', null, get_coursemodule_from_id('assign', $this->cmids['assign']));
        course_module_update_calendar_events('quiz', null, get_coursemodule_from_id('quiz', $this->cmids['quiz']));
        rebuild_course_cache((int) $this->course->id, true);
    }

    /**
     * Shift activities.
     *
     * @param string[] $names Names.
     * @param int $days Days.
     * @return int Batch id.
     */
    private function shift(array $names, int $days): int {
        $cmids = array_map(fn ($name) => $this->cmids[$name], $names);
        return (new batch_manager())->execute((int) $this->course->id, 'shift_dates', ['delta' => $days * DAYSECS], $cmids, 2);
    }

    /**
     * Stored report.
     *
     * @param int $batchid Batch.
     * @param string $kind Kind.
     * @return array
     */
    private function report(int $batchid, string $kind = impact_recorder::EXECUTE): array {
        global $DB;
        return json_decode($DB->get_field('local_coursectrl_batch', 'impactjson', ['id' => $batchid]), true)[$kind];
    }

    /**
     * Items of a report as facet/name/field => [effect, cause].
     *
     * @param array $report Report.
     * @return array[]
     */
    private function items(array $report): array {
        $names = array_flip($this->cmids) + [0 => 'course'];
        $items = [];
        foreach ($report['items'] as $item) {
            $items[$item['facet'] . '/' . $names[$item['cmid']] . '/' . $item['field']] = [$item['effect'], $item['cause']];
        }
        ksort($items);
        return $items;
    }

    /**
     * A single shift: exactly its settings, their calendar event, and nothing else.
     */
    public function test_isolated_shift(): void {
        global $DB;
        $report = $this->report($this->shift(['assign'], 1));
        $this->assertSame([
            'config/assign/duedate' => ['changed', 'direct'],
            'event/assign/due' => ['changed', 'derived'],
        ], $this->items($report));
        $new = $this->now + 4 * DAYSECS;
        $assignid = get_coursemodule_from_id('assign', $this->cmids['assign'])->instance;
        $this->assertEquals($new, $DB->get_field('assign', 'duedate', ['id' => $assignid]));
        $this->assertEquals($new, $DB->get_field('event', 'timestart', ['modulename' => 'assign', 'instance' => $assignid,
            'eventtype' => 'due']));
        foreach ($report['items'] as $item) {
            $this->assertSame([$new - DAYSECS, $new], [$item['before'], $item['after']], 'As in the tables of the module');
        }
        $this->assertSame(['worsened' => 0, 'unclear' => 0, 'improved' => 0, 'changed' => 2], $report['counts']);
        $this->assertGreaterThan(10, array_sum($report['unchanged']));
    }

    /**
     * A shift that closes the only way: the consequence is found, assigned, and gone after the undo.
     */
    public function test_consequence_and_undo(): void {
        $before = course_state::capture((int) $this->course->id, $this->now);
        $this->assertSame('later', $before->facets['reach'][$this->cmids['after'] . '/-']);
        $batchid = $this->shift(['gate'], 7);
        $items = $this->items($this->report($batchid));
        $this->assertSame(['worsened', 'derived'], $items['reach/after/-']);
        $this->assertSame(['worsened', 'derived'], $items['criterion/after/-']);
        $this->assertSame(['changed', 'direct'], $items['config/gate/availability_from_0']);
        $this->assertArrayNotHasKey('reach/gate/-', $items, 'Still opens later');

        $this->assertTrue((new rollback_manager())->rollback_batch((int) $this->course->id, $batchid, 2)['success']);
        $undo = $this->report($batchid, impact_recorder::ROLLBACK);
        $this->assertSame('improved', $this->items($undo)['reach/after/-'][0]);
        $this->assertSame('direct', $this->items($undo)['config/gate/availability_from_0'][1]);
        // The course is what it was, by hash.
        $again = course_state::capture((int) $this->course->id, $this->now, $before->profiles);
        $this->assertSame($before->hash(), $again->hash());
        // The execution report is kept beside it.
        $this->assertSame($items, $this->items($this->report($batchid)));
    }

    /**
     * Several modules at once; an activity that cannot be shifted stays out of the report.
     */
    public function test_several_modules_and_partial_failure(): void {
        global $DB;
        $quizid = get_coursemodule_from_id('quiz', $this->cmids['quiz'])->instance;
        $report = $this->report($this->shift(['quiz', 'assign'], -2));
        $items = $this->items($report);
        $this->assertSame(['worsened', 'derived'], $items['deadline/quiz/timeopen'], 'The opening is over now');
        $this->assertSame(['changed', 'direct'], $items['config/quiz/timeclose']);
        $this->assertSame(['changed', 'direct'], $items['config/assign/duedate']);
        $this->assertEquals($this->now - DAYSECS, $DB->get_field('quiz', 'timeopen', ['id' => $quizid]));

        // Dates before 1970 are refused for the assignment only.
        $assignid = get_coursemodule_from_id('assign', $this->cmids['assign'])->instance;
        $DB->set_field('assign', 'duedate', 5 * DAYSECS, ['id' => $assignid]);
        rebuild_course_cache((int) $this->course->id, true);
        $report = $this->report($this->shift(['quiz', 'assign'], -10));
        $names = array_unique(array_map(fn ($key) => explode('/', $key)[1], array_keys($this->items($report))));
        $this->assertSame(['quiz'], array_values($names));
        $this->assertEquals(5 * DAYSECS, $DB->get_field('assign', 'duedate', ['id' => $assignid]));
    }

    /**
     * Something else changed meanwhile: it is named, and consequences are no longer assigned.
     */
    public function test_foreign_changes_are_not_claimed(): void {
        global $DB;
        $before = course_state::capture((int) $this->course->id, $this->now);
        $DB->set_field('course_modules', 'visible', 0, ['id' => $this->cmids['gate']]);
        $assignid = get_coursemodule_from_id('assign', $this->cmids['assign'])->instance;
        $DB->set_field('assign', 'duedate', $this->now + 9 * DAYSECS, ['id' => $assignid]);
        rebuild_course_cache((int) $this->course->id, true);
        $DB->insert_record('course_completion_criteria', (object) ['course' => $this->course->id, 'criteriatype' => 6,
            'gradepass' => 50]);
        $after = course_state::capture((int) $this->course->id, $this->now, $before->profiles);
        $items = $this->items(impact_report::compare($before, $after, [$this->cmids['assign'] => ['duedate']]));
        $this->assertSame(['changed', 'direct'], $items['config/assign/duedate']);
        $this->assertSame(['changed', 'foreign'], $items['config/gate/visible']);
        $this->assertSame(['worsened', 'open'], $items['reach/after/-']);
        $this->assertSame(['changed', 'foreign'], $items['config/course/criteria'], 'Grade needed for course completion');
    }

    /**
     * Effects of single values, and the same report for the same states.
     */
    public function test_effects(): void {
        $state = fn (array $reach, array $findings, array $deadlines) => new course_state(['config' => [], 'event' => [],
            'criterion' => [], 'reach' => $reach, 'finding' => $findings, 'deadline' => $deadlines], 100, [[]], false);
        $before = $state(
            ['1/-' => 'never', '2/-' => 'later', '3/-' => 'unknown', '4/-' => 'later', '5/-' => 'pass'],
            ['1/x/' => 'error', '2/x/' => 'warning', '4/x/' => 'notice'],
            ['1/d' => 'past', '2/d' => 'ahead']
        );
        $after = $state(
            ['1/-' => 'later', '2/-' => 'never', '3/-' => 'later', '4/-' => 'pass', '5/-' => 'pass'],
            ['1/x/' => 'warning', '3/x/' => 'notice', '4/x/' => 'notice'],
            ['1/d' => 'ahead', '2/d' => 'past']
        );
        $report = impact_report::compare($before, $after, []);
        $effects = [];
        foreach ($report['items'] as $item) {
            $effects[$item['facet'] . $item['cmid']] = $item['effect'];
        }
        ksort($effects);
        $this->assertSame(['deadline1' => 'improved', 'deadline2' => 'worsened', 'finding1' => 'improved',
            'finding2' => 'improved', 'finding3' => 'worsened', 'reach1' => 'improved', 'reach2' => 'worsened',
            'reach3' => 'unclear', 'reach4' => 'changed'], $effects);
        $this->assertSame('worsened', $report['items'][0]['effect'], 'The most important first');
        $this->assertSame($report, impact_report::compare($before, $after, []));
        $this->assertNotSame($before->hash(), $after->hash());
    }

    /**
     * No learner data: progress, grades and personal events do not change the state or appear in it.
     */
    public function test_no_learner_data(): void {
        global $DB;
        $before = course_state::capture((int) $this->course->id, $this->now);
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['firstname' => 'Zoe']);
        $DB->insert_record('course_modules_completion', (object) ['coursemoduleid' => $this->cmids['gate'],
            'userid' => $student->id, 'completionstate' => 1, 'timemodified' => time()]);
        $DB->insert_record('quiz_overrides', (object) ['quiz' => get_coursemodule_from_id('quiz', $this->cmids['quiz'])->instance,
            'userid' => $student->id, 'timeclose' => $this->now + 30 * DAYSECS]);
        $after = course_state::capture((int) $this->course->id, $this->now, $before->profiles);
        $this->assertSame($before->hash(), $after->hash());
    }

    /**
     * The comparison never prevents a change and can be switched off.
     */
    public function test_failure_and_setting(): void {
        global $PAGE, $DB;
        set_config('impactreport', 0, 'local_coursectrl');
        $batchid = $this->shift(['assign'], 1);
        $this->assertSame(['error' => 'disabled'], $this->report($batchid));
        $recorder = new impact_recorder(-1);
        $this->assertDebuggingNotCalled();
        set_config('impactreport', 1, 'local_coursectrl');
        $recorder = new impact_recorder(987654);
        $this->assertDebuggingCalled();
        $recorder->finish($batchid, impact_recorder::ROLLBACK);
        $this->assertNotEmpty($this->report($batchid, impact_recorder::ROLLBACK)['error']);
        $page = new impact_page($DB->get_record('local_coursectrl_batch', ['id' => $batchid]));
        $context = $page->export_for_template($PAGE->get_renderer('core'));
        $this->assertSame([false, false], array_column($context['parts'], 'evaluated'));
    }

    /**
     * The page names activities and causes; the export holds ids and codes only.
     */
    public function test_page_and_export(): void {
        global $PAGE, $DB;
        $batchid = $this->shift(['gate'], 7);
        $page = new impact_page($DB->get_record('local_coursectrl_batch', ['id' => $batchid]));
        $renderer = $PAGE->get_renderer('core');
        $html = $renderer->render_from_template('local_coursectrl/impact', $page->export_for_template($renderer));
        foreach (
            ['Worse (', 'After', 'Reachable for:', 'Needed for course completion', 'consequence of this action',
            'changed by this action', 'Unchanged:'] as $text
        ) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringNotContainsString('[[', $html);
        $export = json_encode($page->export_data());
        $this->assertStringContainsString('"format":"local_coursectrl\/impact","version":1', $export);
        $this->assertStringNotContainsString('Gate', $export);
        $this->assertMatchesRegularExpression('/"before":"[0-9a-f]{64}"/', $export);
    }
}
