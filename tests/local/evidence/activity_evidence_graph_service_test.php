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

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\simulation\learner_state;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\activity_evidence_graph_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\evidence_graph::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\course_structure::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\hypothetical_profile_context::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\recovery::class)]
/**
 * Evidence graph: the five questions on real test courses (issue #70, #66).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\evidence\activity_evidence_graph_service
 * @covers     \local_coursectrl\local\evidence\evidence_graph
 * @covers     \local_coursectrl\local\evidence\course_structure
 * @covers     \local_coursectrl\local\evidence\hypothetical_profile_context
 * @covers     \local_coursectrl\local\evidence\recovery
 */
final class activity_evidence_graph_service_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /**
     * Fresh course with completion enabled.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        recovery::reset_caches();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->setAdminUser();
    }

    /**
     * Create a page with manual completion and optional availability.
     *
     * @param string $name Name.
     * @param array|null $conditions Availability conditions (AND) or a full tree with 'op'.
     * @param array $extra Extra module fields.
     * @return int cmid
     */
    private function page(string $name, ?array $conditions = null, array $extra = []): int {
        $record = ['course' => $this->course->id, 'name' => $name, 'completion' => COMPLETION_TRACKING_MANUAL] + $extra;
        if ($conditions !== null) {
            $record['availability'] = json_encode(isset($conditions['op']) ? $conditions
                : ['op' => '&', 'c' => $conditions, 'showc' => array_fill(0, count($conditions), true)]);
        }
        return (int) $this->getDataGenerator()->create_module('page', $record)->cmid;
    }

    /**
     * Completion condition.
     *
     * @param int $cmid Target.
     * @param int $e Expected state.
     * @return array
     */
    private static function done(int $cmid, int $e = 1): array {
        return ['type' => 'completion', 'cm' => $cmid, 'e' => $e];
    }

    /**
     * Build the graph for a hypothetical profile.
     *
     * @param array $completions Completion states.
     * @param int[] $groupids Groups.
     * @param array $grades Grades.
     * @param int|null $now Time base.
     * @param array $attempts Assumed attempts.
     * @return evidence_graph
     */
    private function graph(
        array $completions = [],
        array $groupids = [],
        array $grades = [],
        ?int $now = null,
        array $attempts = []
    ): evidence_graph {
        rebuild_course_cache((int) $this->course->id, true);
        $structure = course_structure::load((int) $this->course->id);
        $state = new learner_state($now ?? time(), $completions, $groupids, [], $grades);
        $service = new activity_evidence_graph_service($structure);
        return $service->build(new hypothetical_profile_context($structure, $state, 'test', $attempts));
    }

    /**
     * Dates: a future start is "scheduled" with its date; an expired end is "unreachable".
     */
    public function test_dates(): void {
        $now = time();
        $future = $this->page('Future', [['type' => 'date', 'd' => '>=', 't' => $now + DAYSECS]]);
        $expired = $this->page('Expired', [['type' => 'date', 'd' => '<', 't' => $now - DAYSECS]]);
        $open = $this->page('Open');
        $graph = $this->graph([], [], [], $now);

        $this->assertFalse($graph->get($future)['access_now']['accessible']);
        $this->assertSame('scheduled', $graph->get($future)['future_access']['status']);
        $this->assertSame($now + DAYSECS, $graph->get($future)['future_access']['earliest_ts']);
        $this->assertSame('unreachable', $graph->get($expired)['future_access']['status']);
        $this->assertContains('condition.date_passed', $graph->get($expired)['evidence']);
        $this->assertSame('available_now', $graph->get($open)['future_access']['status']);
        $this->assertSame('certain', $graph->get($future)['certainty']);
    }

    /**
     * Timing deadlock: a prerequisite opens only after the deadline of the dependent activity.
     */
    public function test_timing_deadlock(): void {
        $now = time();
        $late = $this->page('Opens late', [['type' => 'date', 'd' => '>=', 't' => $now + 10 * DAYSECS]]);
        $deadline = $this->page('Deadline before', [self::done($late),
            ['type' => 'date', 'd' => '<', 't' => $now + 5 * DAYSECS]]);
        $fine = $this->page('Deadline after', [self::done($late),
            ['type' => 'date', 'd' => '<', 't' => $now + 20 * DAYSECS]]);
        $window = $this->page('Empty window', [['type' => 'date', 'd' => '>=', 't' => $now + 3 * DAYSECS],
            ['type' => 'date', 'd' => '<', 't' => $now + 2 * DAYSECS]]);
        $graph = $this->graph([], [], [], $now);

        $this->assertSame('unreachable', $graph->get($deadline)['future_access']['status']);
        $this->assertContains('condition.timing_deadlock', $graph->get($deadline)['evidence']);
        $this->assertSame('conditional', $graph->get($fine)['future_access']['status']);
        $this->assertSame($now + 10 * DAYSECS, $graph->get($fine)['future_access']['earliest_ts']);
        $this->assertSame('unreachable', $graph->get($window)['future_access']['status']);
        $this->assertContains('condition.timing_deadlock', $graph->get($window)['evidence']);
    }

    /**
     * Chains: prerequisites are conditional; unlock impact is direct and indirect.
     */
    public function test_chain_and_unlock_impact(): void {
        $a = $this->page('A');
        $b = $this->page('B', [self::done($a)]);
        $c = $this->page('C', [self::done($b)]);
        $graph = $this->graph();

        $this->assertTrue($graph->get($a)['access_now']['accessible']);
        $this->assertSame('conditional', $graph->get($b)['future_access']['status']);
        $this->assertSame('conditional', $graph->get($c)['future_access']['status']);
        $this->assertSame([$b], $graph->get($a)['unlock_impact']['direct']);
        $this->assertSame([$c], $graph->get($a)['unlock_impact']['indirect']);
        $this->assertSame($a, $graph->get($c)['unlock_impact']['recommended_unblock_cmid']);
        $this->assertSame($a, $graph->get($b)['prerequisites'][0]['cmid']);
        $this->assertSame([$a], $graph->next_steps());
        $this->assertEqualsCanonicalizing([$b, $c], $graph->blocked());

        // After completing A, B is open and C still waits for B.
        $graph = $this->graph([$a => 1]);
        $this->assertTrue($graph->get($b)['access_now']['accessible']);
        $this->assertSame([$b], $graph->next_steps());
        $this->assertSame([$c], $graph->get($b)['unlock_impact']['direct']);
    }

    /**
     * Cycles and prerequisites without completion tracking can never be satisfied.
     */
    public function test_cycle_and_untracked_prerequisite(): void {
        $d = $this->page('D');
        $e = $this->page('E', [self::done($d)]);
        // Close the cycle: D now requires E.
        global $DB;
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'c' => [self::done($e)],
            'showc' => [true]]), ['id' => $d]);
        $untracked = (int) $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'name' => 'Untracked', 'completion' => COMPLETION_TRACKING_NONE])->cmid;
        $f = $this->page('F', [self::done($untracked)]);
        $graph = $this->graph();

        $this->assertSame('unreachable', $graph->get($d)['future_access']['status']);
        $this->assertSame('unreachable', $graph->get($e)['future_access']['status']);
        $this->assertSame('unreachable', $graph->get($f)['future_access']['status']);
        $this->assertContains('prerequisite.no_tracking', $graph->get($f)['evidence']);
        $this->assertContains('completion.no_tracking', $graph->get($untracked)['evidence']);
    }

    /**
     * Issue #66: "any group" needs at least one membership; explicit groups need that group.
     */
    public function test_group_conditions(): void {
        $gen = $this->getDataGenerator();
        $g1 = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $g2 = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $any = $this->page('Any group', [['type' => 'group']]);
        $only1 = $this->page('Group 1', [['type' => 'group', 'id' => $g1]]);

        $none = $this->graph([], []);
        $this->assertFalse($none->get($any)['access_now']['accessible']);
        $this->assertSame('unreachable', $none->get($any)['future_access']['status']);
        $this->assertContains('condition.group_none', $none->get($any)['evidence']);

        $one = $this->graph([], [$g2]);
        $this->assertTrue($one->get($any)['access_now']['accessible']);
        $this->assertFalse($one->get($only1)['access_now']['accessible']);
        $this->assertContains('condition.group_missing', $one->get($only1)['evidence']);

        $two = $this->graph([], [$g1, $g2]);
        $this->assertTrue($two->get($any)['access_now']['accessible']);
        $this->assertTrue($two->get($only1)['access_now']['accessible']);
    }

    /**
     * Issue #66: groupings derive from groups; activity groupings need a configured grouping.
     */
    public function test_grouping_conditions(): void {
        $gen = $this->getDataGenerator();
        $g1 = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $grouping = (int) $gen->create_grouping(['courseid' => $this->course->id])->id;
        $gen->create_grouping_group(['groupingid' => $grouping, 'groupid' => $g1]);
        $explicit = $this->page('Grouping', [['type' => 'grouping', 'id' => $grouping]]);
        $withgrouping = $this->page(
            'Own grouping',
            [['type' => 'grouping', 'activity' => true]],
            ['groupingid' => $grouping]
        );
        $without = $this->page('No own grouping', [['type' => 'grouping', 'activity' => true]]);

        $member = $this->graph([], [$g1]);
        $this->assertTrue($member->get($explicit)['access_now']['accessible']);
        $this->assertTrue($member->get($withgrouping)['access_now']['accessible']);
        $this->assertFalse($member->get($without)['access_now']['accessible']);
        $this->assertSame('unknown', $member->get($without)['future_access']['status']);
        $this->assertSame('uncertain', $member->get($without)['certainty']);
        $this->assertContains('condition.grouping_unresolved', $member->get($without)['evidence']);

        $nonmember = $this->graph([], []);
        $this->assertFalse($nonmember->get($explicit)['access_now']['accessible']);
        $this->assertSame('unreachable', $nonmember->get($explicit)['future_access']['status']);
    }

    /**
     * OR alternatives, NOT sets, previous activity and unsupported condition plugins.
     */
    public function test_operators_previous_and_unsupported(): void {
        $now = time();
        $a = $this->page('A');
        $either = $this->page('Either', ['op' => '|', 'show' => true, 'c' => [
            self::done($a), ['type' => 'date', 'd' => '>=', 't' => $now + WEEKSECS],
        ]]);
        $notdone = $this->page('Not done A', ['op' => '!&', 'show' => true, 'c' => [self::done($a)]]);
        $previous = $this->page('After previous', [self::done(-1)]);
        $plugin = $this->page('Plugin', [['type' => 'profile', 'sf' => 'email', 'op' => 'isequalto', 'v' => 'x']]);
        $graph = $this->graph([], [], [], $now);

        $this->assertSame('conditional', $graph->get($either)['future_access']['status']);
        $this->assertTrue($graph->get($notdone)['access_now']['accessible']);
        $this->assertSame($notdone, $graph->get($previous)['prerequisites'][0]['cmid']);
        $this->assertSame('unknown', $graph->get($plugin)['future_access']['status']);
        $this->assertContains('condition.unsupported', $graph->get($plugin)['evidence']);

        $graph = $this->graph([$a => 1], [], [], $now);
        $this->assertTrue($graph->get($either)['access_now']['accessible']);
        $this->assertFalse($graph->get($notdone)['access_now']['accessible']);
        $this->assertSame('unknown', $graph->get($notdone)['future_access']['status']);
    }

    /**
     * Question 4b: a failed quiz without attempts left makes grade-dependent activities unreachable.
     */
    public function test_recovery_and_grade_conditions(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $limited = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Limited', 'attempts' => 1,
            'grade' => 10, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1]);
        $unlimited = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Unlimited', 'attempts' => 0,
            'grade' => 10, 'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1]);
        $DB->set_field('grade_items', 'gradepass', 5, ['itemmodule' => 'quiz']);
        $itemlimited = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'quiz', 'iteminstance' => $limited->id]);
        $itemunlimited = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'quiz', 'iteminstance' => $unlimited->id]);
        $afterlimited = $this->page('After limited', [['type' => 'grade', 'id' => $itemlimited, 'min' => 50]]);
        $afterunlimited = $this->page('After unlimited', [['type' => 'grade', 'id' => $itemunlimited, 'min' => 50]]);
        $pass = $this->page('Pass limited', [self::done((int) $limited->cmid, COMPLETION_COMPLETE_PASS)]);

        // Before any attempt: everything is still possible.
        $fresh = $this->graph();
        $this->assertSame('conditional', $fresh->get($afterlimited)['future_access']['status']);
        $this->assertSame('possible', $fresh->get((int) $limited->cmid)['recovery']['status']);
        $this->assertSame('pending', $fresh->get((int) $limited->cmid)['grade']['status']);

        // Failed both quizzes, all attempts used.
        $failed = $this->graph(
            [(int) $limited->cmid => 3, (int) $unlimited->cmid => 3],
            [],
            [(int) $limited->cmid => 20.0, (int) $unlimited->cmid => 20.0],
            null,
            [(int) $limited->cmid => 1, (int) $unlimited->cmid => 1]
        );
        $this->assertSame('exhausted', $failed->get((int) $limited->cmid)['recovery']['status']);
        $this->assertSame('received_failed', $failed->get((int) $limited->cmid)['grade']['status']);
        $this->assertSame('unreachable', $failed->get($afterlimited)['future_access']['status']);
        $this->assertContains('recovery.exhausted', $failed->get($afterlimited)['evidence']);
        $this->assertSame('unreachable', $failed->get($pass)['future_access']['status']);
        $this->assertSame('possible', $failed->get((int) $unlimited->cmid)['recovery']['status']);
        $this->assertSame('conditional', $failed->get($afterunlimited)['future_access']['status']);

        // An unknown module type is never "finally failed".
        $this->assertSame(recovery::UNKNOWN, recovery::assess(
            999999,
            ['grade_enabled' => true, 'has_pass_grade' => true,
            'gradepass_pct' => 50.0, 'requires_pass' => false],
            3,
            10.0,
            new hypothetical_profile_context(course_structure::load((int) $this->course->id), new learner_state())
        )['status']);
    }

    /**
     * Sections gate their activities; hidden activities are unreachable for students.
     */
    public function test_sections_and_hidden(): void {
        global $DB;
        $now = time();
        $hidden = $this->page('Hidden', null, ['visible' => 0]);
        $insection = $this->page('In section 1', null, ['section' => 1]);
        $section = $DB->get_record('course_sections', ['course' => $this->course->id, 'section' => 1]);
        $DB->set_field('course_sections', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'date', 'd' => '>=', 't' => $now + DAYSECS]]]), ['id' => $section->id]);
        $graph = $this->graph([], [], [], $now);

        $this->assertFalse($graph->get($hidden)['access_now']['visible']);
        $this->assertSame('unreachable', $graph->get($hidden)['future_access']['status']);
        $this->assertNotContains($hidden, array_keys($graph->nodes()));
        $this->assertFalse($graph->get($insection)['access_now']['accessible']);
        $this->assertContains('access.section_blocked', $graph->get($insection)['evidence']);
        $this->assertSame('scheduled', $graph->get($insection)['future_access']['status']);
    }

    /**
     * Filters and the versioned export.
     */
    public function test_filters_and_export(): void {
        $now = time();
        $a = $this->page('A');
        $expired = $this->page('Expired', [['type' => 'date', 'd' => '<', 't' => $now - 1]]);
        $later = $this->page('Later', [self::done($a)]);
        $graph = $this->graph([$a => 1], [], [], $now);

        $this->assertArrayNotHasKey($expired, $graph->nodes(evidence_graph::FILTER_STILL_REACHABLE));
        $this->assertArrayHasKey($a, $graph->nodes(evidence_graph::FILTER_STILL_REACHABLE));
        $this->assertArrayNotHasKey($a, $graph->nodes(evidence_graph::FILTER_STILL_OPEN));
        $this->assertArrayHasKey($later, $graph->nodes(evidence_graph::FILTER_STILL_OPEN));

        $export = $graph->to_array();
        $this->assertSame(activity_evidence_graph_service::VERSION, $export['analysis_scope']['version']);
        $this->assertSame(learner_context::SCOPE_HYPOTHETICAL, $export['analysis_scope']['scope']);
        $this->assertSame('test', $export['analysis_scope']['label']);
        $this->assertFalse($export['analysis_scope']['truncated']);
        foreach (
            ['access_now', 'future_access', 'completion', 'grade', 'recovery', 'prerequisites', 'unlock_impact',
                'evidence', 'certainty'] as $key
        ) {
            $this->assertArrayHasKey($key, $export['activities'][0]);
        }
        $this->assertNotFalse(json_encode($export));
    }
}
