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
 * Tests of the learner status contract and of agreement between all consumers of the graph.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\analysis\dependency_index;
use local_coursectrl\local\analysis\group_profile_extractor;
use local_coursectrl\local\analysis\risk_assessment_runner;
use local_coursectrl\local\inventory\inventory_service;
use local_coursectrl\local\learner\learner_service;
use local_coursectrl\local\simulation\learner_state;
use local_coursectrl\output\simulation_page;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\evidence_graph::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\activity_evidence_graph_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\group_profile_extractor::class)]
/**
 * One course, all consumers: the learner's status, the simulation and the deep analysis agree.
 *
 * @covers \local_coursectrl\local\evidence\evidence_graph
 * @covers \local_coursectrl\local\evidence\activity_evidence_graph_service
 * @covers \local_coursectrl\local\analysis\group_profile_extractor
 */
final class learner_status_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var int Time base. */
    private int $now;

    /**
     * Course with completion.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->now = time();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
    }

    /**
     * Create an activity.
     *
     * @param string $modname Module.
     * @param string $name Name.
     * @param array|null $conditions AND conditions, or a tree with 'op'.
     * @param array $extra Module fields.
     * @return int cmid
     */
    private function activity(string $modname, string $name, ?array $conditions = null, array $extra = []): int {
        $record = ['course' => $this->course->id, 'name' => $name] + $extra + ['completion' => COMPLETION_TRACKING_MANUAL];
        if ($conditions !== null) {
            $record['availability'] = json_encode(isset($conditions['op']) ? $conditions : ['op' => '&',
                'c' => $conditions, 'showc' => array_fill(0, count($conditions), true)]);
        }
        return (int) $this->getDataGenerator()->create_module($modname, $record)->cmid;
    }

    /**
     * Graph of a hypothetical state.
     *
     * @param array $completions Completion states.
     * @param int[] $groupids Groups.
     * @param array $grades Grades.
     * @return evidence_graph
     */
    private function graph(array $completions = [], array $groupids = [], array $grades = []): evidence_graph {
        rebuild_course_cache((int) $this->course->id, true);
        $structure = course_structure::load((int) $this->course->id);
        return (new activity_evidence_graph_service($structure))->build(new hypothetical_profile_context(
            $structure,
            new learner_state($this->now, $completions, $groupids, [], $grades)
        ));
    }

    /**
     * Grade item of an activity.
     *
     * @param int $cmid Course module id.
     * @return int
     */
    private function item(int $cmid): int {
        global $DB;
        $cm = get_coursemodule_from_id('', $cmid);
        return (int) $DB->get_field('grade_items', 'id', ['itemmodule' => $cm->modname, 'iteminstance' => $cm->instance,
            'itemnumber' => 0]);
    }

    /**
     * Questions 1 and 2: access now and in the future, with the vocabulary of the contract.
     */
    public function test_access_states(): void {
        global $DB;
        $n = $this->now;
        $open = $this->activity('page', 'Open');
        $cond = $this->activity('page', 'Conditional open', [['type' => 'date', 'd' => '>=', 't' => $n - 10]]);
        $soon = $this->activity('page', 'Soon', [['type' => 'date', 'd' => '>=', 't' => $n + DAYSECS]]);
        $over = $this->activity('page', 'Over', [['type' => 'date', 'd' => '<', 't' => $n - 10]]);
        $after = $this->activity('page', 'After', [['type' => 'completion', 'cm' => $open, 'e' => 1]]);
        $both = $this->activity('page', 'Both', [['type' => 'completion', 'cm' => $open, 'e' => 1],
            ['type' => 'date', 'd' => '>=', 't' => $n + DAYSECS]]);
        $foreign = $this->activity('page', 'Foreign');
        // The restriction plugin has been removed: core cannot create this, but courses contain it.
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'somethingelse', 'x' => 1]]]), ['id' => $foreign]);
        $label = $this->activity('label', 'Label', null, ['completion' => COMPLETION_TRACKING_NONE]);
        $graph = $this->graph();
        $expected = [
            $open => ['always_open', null, 'yes', 'no', true],
            $cond => ['conditional_open_now', null, 'yes', 'no', true],
            $soon => ['locked', 'scheduled', 'no', 'no', true],
            $over => ['expired', 'currently_unreachable', 'no', 'no', false],
            $after => ['locked', 'prerequisite_pending', 'no', 'no', true],
            $both => ['locked', 'scheduled_and_conditional', 'no', 'no', true],
            $foreign => ['unknown', 'unknown', 'no', 'no', null],
            $label => ['always_open', null, 'no', 'not_applicable', true],
        ];
        foreach ($expected as $cmid => $values) {
            $status = $graph->status($cmid);
            $this->assertSame(
                $values,
                [$status['access_state'], $status['future_access_state'],
                $status['currently_actionable'], $status['fulfilled'], $status['has_viable_path']],
                get_coursemodule_from_id('', $cmid)->name
            );
            $this->assertTrue($status['visible_to_user']);
        }
        $this->assertSame($n + DAYSECS, $graph->status($soon)['earliest_known_open_ts']);
        $this->assertNotEmpty($graph->status($after)['blocking_reasons']);
        $this->assertNull($graph->status(999999));
        // Question 4a: what finishing the activity opens.
        $this->assertEqualsCanonicalizing([$after, $both], $graph->status($open)['is_unmet_prerequisite_for']);
        $this->assertSame(2, $graph->status($open)['unlock_impact_count']);
    }

    /**
     * Questions 3 and 4b: goals are judged independently of each other, recovery only from the module.
     *
     * @dataProvider goals
     * @param array $settings Quiz settings.
     * @param int $state Completion state.
     * @param float|null $grade Grade percentage.
     * @param array $expected fulfilled, recovery_state, completion_can_still_be_met, grade_improvable.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('goals')]
    public function test_goals(array $settings, int $state, ?float $grade, array $expected): void {
        $quiz = $this->activity('quiz', 'Quiz', null, $settings + ['grade' => 100, 'gradepass' => 50, 'attempts' => 0]);
        $graph = $this->graph([$quiz => $state], [], $grade === null ? [] : [$quiz => $grade]);
        $status = $graph->status($quiz);
        $this->assertSame($expected, [$status['fulfilled'], $status['recovery_state'],
            $status['completion_can_still_be_met'], $status['grade_improvable']]);
        // A grade that arrives does not change what is configured.
        $this->assertTrue($status['grade_configured']);
        $this->assertSame(($settings['completion'] ?? 1) > 0, $status['completion_configured']);
    }

    /**
     * Completion and pass grade in all combinations.
     *
     * @return array
     */
    public static function goals(): array {
        $none = ['completion' => 0];
        $once = ['attempts' => 1];
        return [
            'nothing done' => [[], 0, null, ['no', 'can_improve_now', true, true]],
            'completed, no grade yet' => [[], 1, null, ['partial', 'can_improve_now', true, true]],
            'completed, below the pass grade' => [[], 1, 30.0, ['partial', 'can_improve_now', true, true]],
            'passed, completion open' => [[], 0, 80.0, ['partial', 'not_needed', true, null]],
            'both reached' => [[], 1, 80.0, ['yes', 'not_needed', true, null]],
            'only a pass grade, reached' => [$none, 0, 80.0, ['yes', 'not_needed', true, null]],
            'only a pass grade, missed' => [$none, 0, 30.0, ['no', 'can_improve_now', true, true]],
            'missed, attempts limited, use not known' => [$once, 0, 30.0, ['no', 'unknown', null, null]],
        ];
    }

    /**
     * Two requirements that exclude each other can never be met; alternatives can.
     */
    public function test_contradicting_requirements(): void {
        $quiz = $this->activity('quiz', 'Quiz', null, ['grade' => 100, 'gradepass' => 50, 'completionusegrade' => 1,
            'completion' => COMPLETION_TRACKING_AUTOMATIC]);
        $item = $this->item($quiz);
        $grade = fn (array $range) => ['type' => 'grade', 'id' => $item] + $range;
        $done = fn (int $e) => ['type' => 'completion', 'cm' => $quiz, 'e' => $e];
        $never = [
            $this->activity('page', 'Range', [$grade(['min' => 75]), $grade(['max' => 50])]),
            $this->activity('page', 'Empty range', [$grade(['min' => 50, 'max' => 50])]),
            $this->activity('page', 'Done and not done', [$done(1), $done(0)]),
            $this->activity('page', 'Pass and fail', [$done(2), $done(3)]),
            $this->activity('page', 'Nested', [$grade(['min' => 75]), ['op' => '&', 'c' => [$grade(['max' => 50])]]]),
        ];
        $possible = [
            $this->activity('page', 'Interval', [$grade(['min' => 50]), $grade(['max' => 75])]),
            $this->activity('page', 'Done and passed', [$done(1), $done(2)]),
            $this->activity('page', 'Below or above', ['op' => '|', 'c' => [$grade(['min' => 75]), $grade(['max' => 50])],
                'show' => true]),
        ];
        $graph = $this->graph();
        foreach ($never as $cmid) {
            $this->assertSame('never', $graph->get($cmid)['future_access']['value'], get_coursemodule_from_id('', $cmid)->name);
            $this->assertContains('condition.contradiction', $graph->get($cmid)['evidence']);
        }
        foreach ($possible as $cmid) {
            $this->assertNotSame('never', $graph->get($cmid)['future_access']['value'], get_coursemodule_from_id('', $cmid)->name);
        }
    }

    /**
     * Deleted, foreign and empty groups are configuration errors, not a missing membership.
     */
    public function test_broken_group_references(): void {
        $gen = $this->getDataGenerator();
        $member = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $other = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $foreign = (int) $gen->create_group(['courseid' => $gen->create_course()->id])->id;
        $empty = (int) $gen->create_grouping(['courseid' => $this->course->id])->id;
        $cases = [
            'condition.group_missing' => ['type' => 'group', 'id' => $other],
            'condition.group_deleted' => ['type' => 'group', 'id' => $foreign],
            'condition.grouping_empty' => ['type' => 'grouping', 'id' => $empty],
            'condition.grouping_deleted' => ['type' => 'grouping', 'id' => 987654],
        ];
        $cmids = [];
        foreach ($cases as $code => $condition) {
            $cmids[$code] = $this->activity('page', $code, [$condition]);
        }
        $graph = $this->graph([], [$member]);
        foreach ($cmids as $code => $cmid) {
            $this->assertContains($code, $graph->get($cmid)['evidence']);
            $this->assertTrue(get_string_manager()->string_exists(
                'risk_cause_' . str_replace('.', '_', $code),
                'local_coursectrl'
            ));
        }
    }

    /**
     * A group restriction on the section alone still yields a profile that can open it.
     */
    public function test_section_groups_are_profiled(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $group = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $cmid = $this->activity('page', 'In restricted section', null, ['section' => 1]);
        $DB->set_field('course_sections', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'group', 'id' => $group]]]), ['course' => $this->course->id, 'section' => 1]);
        rebuild_course_cache((int) $this->course->id, true);
        $snapshot = (new inventory_service())->build_for_course((int) $this->course->id);
        $structure = course_structure::load((int) $this->course->id);
        $trees = array_filter(array_column($structure->sections, 'availability'));
        $profiles = (new group_profile_extractor())->extract((int) $this->course->id, $snapshot->cms, $trees);
        $this->assertContains([$group], array_column($profiles, 'groupids'));
        $this->assertSame([], array_filter(
            (new group_profile_extractor())->extract((int) $this->course->id, $snapshot->cms),
            fn ($profile) => $profile['groupids'] === [$group]
        ), 'Activities alone do not name the group');

        $depindex = new dependency_index($snapshot->cms);
        $items = (new risk_assessment_runner())->run($snapshot->cms, $depindex, [], (int) $this->course->id);
        foreach ($items as $item) {
            $this->assertFalse(
                (int) $item['cmid'] === $cmid && ($item['severity'] ?? '') === 'error',
                'The deep analysis must not call the activity unreachable: ' . json_encode($item)
            );
        }
        $this->assertTrue($this->graph([], [$group])->get($cmid)['access_now']['accessible']);
    }

    /**
     * Same facts, same status: learner API, simulation page and hypothetical profile of the analysis.
     */
    public function test_all_consumers_agree(): void {
        global $DB, $PAGE;
        $gen = $this->getDataGenerator();
        $student = $gen->create_and_enrol($this->course, 'student');
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $othergroup = $gen->create_group(['courseid' => $this->course->id]);
        groups_add_member($group, $student);
        $done = $this->activity('page', 'Done');
        $quiz = $this->activity('quiz', 'Quiz', null, ['grade' => 100, 'gradepass' => 50, 'attempts' => 1]);
        $cmids = [
            'done' => $done,
            'quiz' => $quiz,
            'opened' => $this->activity('page', 'Opened', [['type' => 'completion', 'cm' => $done, 'e' => 1]]),
            'grade' => $this->activity('page', 'Needs grade', [['type' => 'grade', 'id' => $this->item($quiz), 'min' => 50]]),
            'group' => $this->activity('page', 'Own group', [['type' => 'group', 'id' => (int) $group->id]]),
            'other' => $this->activity('page', 'Other group', [['type' => 'group', 'id' => (int) $othergroup->id]]),
            'either' => $this->activity('page', 'Either', ['op' => '|', 'show' => true, 'c' => [
                ['type' => 'group', 'id' => (int) $othergroup->id], ['type' => 'completion', 'cm' => $done, 'e' => 1]]]),
            'not' => $this->activity('page', 'Not', ['op' => '!&', 'show' => true, 'c' => [
                ['type' => 'completion', 'cm' => $done, 'e' => 1]]]),
            'later' => $this->activity('page', 'Later', [['type' => 'date', 'd' => '>=', 't' => $this->now + WEEKSECS]]),
        ];
        // Reality: page done, quiz failed in the only attempt.
        $completion = new \completion_info($this->course);
        $completion->update_state(get_fast_modinfo($this->course)->get_cm($done), COMPLETION_COMPLETE, $student->id);
        $quizid = (int) get_coursemodule_from_id('quiz', $quiz)->instance;
        $DB->insert_record('quiz_attempts', (object) ['quiz' => $quizid, 'userid' => $student->id, 'attempt' => 1,
            'uniqueid' => 771, 'layout' => '', 'currentpage' => 0, 'preview' => 0, 'state' => 'finished',
            'timestart' => $this->now - 9, 'timefinish' => $this->now - 5, 'timemodified' => $this->now - 5,
            'timemodifiedoffline' => 0, 'sumgrades' => 1]);
        \grade_item::fetch(['id' => $this->item($quiz)])->update_final_grade((int) $student->id, 20);
        rebuild_course_cache((int) $this->course->id, true);

        $structure = course_structure::load((int) $this->course->id);
        $service = new activity_evidence_graph_service($structure);
        $real = $service->build(new real_learner_context($structure, (int) $student->id, $this->now));
        $state = new learner_state($this->now, [$done => 1], [(int) $group->id], [], [$quiz => 20.0]);
        $assumed = $service->build(new hypothetical_profile_context($structure, $state, 'same facts', [$quiz => 1]));
        $comparable = function (?array $status): array {
            // Assumed grades may be named in a reason, real ones are not.
            $status['blocking_reasons'] = array_map(
                fn ($reason) => [$reason['code'] ?? $reason['type'], $reason['cmid'] ?? null, $reason['future'] ?? null],
                $status['blocking_reasons']
            );
            return $status;
        };
        foreach ($cmids as $name => $cmid) {
            $this->assertSame($comparable($real->status($cmid)), $comparable($assumed->status($cmid)), $name);
        }
        $this->assertSame('cannot_improve_final', $real->status($quiz)['recovery_state']);
        $this->assertSame('currently_unreachable', $real->status($cmids['grade'])['future_access_state']);

        // The learner API is a view on the same status.
        $this->setUser($student);
        $overview = (new learner_service())->get_overview((int) $this->course->id, (int) $student->id, $this->now);
        $this->setAdminUser();
        foreach ($overview['activities'] as $activity) {
            $status = $real->status($activity['cmid']);
            $this->assertSame(
                in_array($status['access_state'], ['always_open', 'conditional_open_now'], true),
                $activity['available'],
                $activity['name']
            );
        }
        $this->assertCount(count($cmids), $overview['activities']);

        // The simulation page shows the same accessible activities for the same assumptions.
        $snapshot = (new inventory_service())->build_for_course((int) $this->course->id);
        $page = new simulation_page($snapshot, $state);
        $flat = self::rows_by_cmid($page->export_for_template($PAGE->get_renderer('core')));
        foreach ($cmids as $name => $cmid) {
            $this->assertArrayHasKey($cmid, $flat, $name);
            $this->assertSame($real->get($cmid)['access_now']['accessible'], $flat[$cmid], $name);
        }
    }

    /**
     * Accessible flags of a simulation export, wherever a row carries cmid and accessible.
     *
     * @param array $data Export.
     * @return array Course module id => accessible.
     */
    private static function rows_by_cmid(array $data): array {
        $rows = isset($data['cmid'], $data['accessible']) ? [(int) $data['cmid'] => (bool) $data['accessible']] : [];
        foreach ($data as $value) {
            if (is_array($value)) {
                $rows += self::rows_by_cmid($value);
            }
        }
        return $rows;
    }
}
