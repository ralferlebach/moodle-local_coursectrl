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
 * Truth tables for learner outcome, filters and hidden-grade redaction (local #61, Learn Tip #8).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\evidence_graph::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\activity_evidence_graph_service::class)]
/**
 * Outcome and filter semantics.
 *
 * @covers \local_coursectrl\local\evidence\evidence_graph
 * @covers \local_coursectrl\local\evidence\activity_evidence_graph_service
 */
final class learner_outcome_test extends \advanced_testcase {
    /**
     * Build a synthetic node.
     *
     * @param array $o Overrides: tracking, state, passed, gradestatus, gradepass, recovery, visible, accessible, future.
     * @return array
     */
    private static function node(array $o): array {
        $node = [
            'access_now' => ['visible' => $o['visible'] ?? true, 'accessible' => $o['accessible'] ?? true],
            'future_access' => ['value' => $o['future'] ?? 'pass'],
            'completion' => [
                'tracking' => $o['tracking'] ?? 'automatic',
                'state' => $o['state'] ?? 0,
                'completed' => ($o['state'] ?? 0) > 0,
                'passed' => $o['passed'] ?? null,
                'requires_pass' => $o['requires_pass'] ?? false,
            ],
            'grade' => [
                'status' => $o['gradestatus'] ?? 'not_graded',
                'gradepass_pct' => $o['gradepass'] ?? null,
            ],
            'recovery' => ['status' => $o['recovery'] ?? recovery::NOT_APPLICABLE],
        ];
        $node['outcome'] = evidence_graph::compute_outcome(
            $node['completion'],
            $node['grade'],
            $node['recovery']['status']
        );
        return $node;
    }

    /**
     * Outcome, done and "still open" for the relevant learner situations.
     *
     * @dataProvider truth_table
     * @param array  $o        Node overrides.
     * @param string $outcome  Expected outcome.
     * @param bool   $done     Expected done().
     * @param bool   $open     Expected membership in FILTER_STILL_OPEN.
     * @param bool   $reachable Expected membership in FILTER_STILL_REACHABLE.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('truth_table')]
    public function test_truth_table(array $o, string $outcome, bool $done, bool $open, bool $reachable): void {
        $node = self::node($o);
        $this->assertSame($outcome, evidence_graph::outcome($node));
        $this->assertSame($done, evidence_graph::done($node));
        $graph = new evidence_graph([1 => $node], []);
        $this->assertSame($open, array_key_exists(1, $graph->nodes(evidence_graph::FILTER_STILL_OPEN)));
        $this->assertSame($reachable, array_key_exists(1, $graph->nodes(evidence_graph::FILTER_STILL_REACHABLE)));
    }

    /**
     * Cases: [overrides, outcome, done, still open, still reachable].
     *
     * @return array
     */
    public static function truth_table(): array {
        $s = evidence_graph::OUTCOME_SUCCEEDED;
        $fr = evidence_graph::OUTCOME_FAILED_RECOVERABLE;
        $ff = evidence_graph::OUTCOME_FAILED_FINAL;
        $pu = evidence_graph::OUTCOME_PASS_UNKNOWN;
        $op = evidence_graph::OUTCOME_OPEN;
        return [
            'accessible, not started' => [[], $op, false, true, true],
            'locked, opens later' => [['accessible' => false, 'future' => 'later'], $op, false, false, true],
            'locked, never' => [['accessible' => false, 'future' => 'never'], $op, false, false, false],
            'hidden' => [['visible' => false, 'accessible' => false, 'future' => 'never'], $op, false, false, false],
            'expired (locked, never)' => [['accessible' => false, 'future' => 'never', 'state' => 0], $op, false, false, false],
            'completed, no pass grade' => [['state' => 1], $s, true, false, true],
            'completed with pass' => [['state' => 2, 'gradepass' => 50.0, 'passed' => true], $s, true, false, true],
            'completed, grade below pass, retry possible' => [['state' => 1, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::POSSIBLE], $fr, false, true, true],
            'completed, grade below pass, no attempts left' => [['state' => 1, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::EXHAUSTED], $ff, false, false, true],
            'complete-fail, retry possible' => [['state' => 3, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::POSSIBLE], $fr, false, true, true],
            'complete-fail, teacher may reopen' => [['state' => 3, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::TEACHER_DEPENDENT], $fr, false, false, true],
            'complete-fail, retry later' => [['state' => 3, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::POSSIBLE_LATER], $fr, false, false, true],
            'complete-fail, retake rules unknown' => [['state' => 3, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::UNKNOWN], $fr, false, true, true],
            'complete-fail, exhausted' => [['state' => 3, 'gradepass' => 50.0, 'passed' => false,
                'recovery' => recovery::EXHAUSTED], $ff, false, false, true],
            'completed, pass unknown (hidden grade)' => [['state' => 1, 'gradepass' => 50.0, 'passed' => null,
                'gradestatus' => 'hidden_or_unavailable'], $pu, false, true, true],
            'no tracking, graded passed' => [['tracking' => 'none', 'gradestatus' => 'received_passed',
                'gradepass' => 50.0], $s, true, false, true],
            'no tracking, graded without pass grade' => [['tracking' => 'none',
                'gradestatus' => 'received_unknown_pass_status'], $pu, false, true, true],
            'no tracking, graded failed, retry' => [['tracking' => 'none', 'gradestatus' => 'received_failed',
                'gradepass' => 50.0, 'recovery' => recovery::POSSIBLE], $fr, false, true, true],
            'no tracking, graded failed, exhausted' => [['tracking' => 'none', 'gradestatus' => 'received_failed',
                'gradepass' => 50.0, 'recovery' => recovery::EXHAUSTED], $ff, false, false, true],
            'no tracking, hidden grade' => [['tracking' => 'none', 'gradestatus' => 'hidden_or_unavailable',
                'gradepass' => 50.0], $pu, false, true, true],
            'not completed, grade failed, retry' => [['state' => 0, 'gradestatus' => 'received_failed', 'gradepass' => 50.0,
                'passed' => false, 'recovery' => recovery::UNKNOWN], $fr, false, true, true],
        ];
    }

    /**
     * Two students with hidden grades on either side of the pass grade get identical public DTOs.
     */
    public function test_hidden_grade_has_no_side_channel(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $passing = $gen->create_and_enrol($course, 'student');
        $failing = $gen->create_and_enrol($course, 'student');
        $quiz = $gen->create_module('quiz', ['course' => $course->id, 'name' => 'Hidden quiz', 'grade' => 100,
            'attempts' => 1]);
        $DB->set_field('grade_items', 'gradepass', 50, ['itemmodule' => 'quiz', 'iteminstance' => $quiz->id]);
        $DB->set_field('grade_items', 'hidden', 1, ['itemmodule' => 'quiz', 'iteminstance' => $quiz->id]);
        $gradeitem = \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'courseid' => $course->id]);
        $gradeitem->update_final_grade((int) $passing->id, 90);
        $gradeitem->update_final_grade((int) $failing->id, 10);
        rebuild_course_cache((int) $course->id, true);

        $structure = course_structure::load((int) $course->id);
        $service = new activity_evidence_graph_service($structure);
        $public = [];
        foreach (['passing' => $passing, 'failing' => $failing] as $key => $user) {
            $graph = $service->build(new real_learner_context($structure, (int) $user->id));
            $node = $graph->get((int) $quiz->cmid);
            $this->assertSame('hidden_or_unavailable', $node['grade']['status']);
            $this->assertNull($node['grade']['grade_pct']);
            $this->assertNull($node['completion']['passed']);
            $public[$key] = [
                'grade' => $node['grade'],
                'completion' => $node['completion'],
                'recovery' => $node['recovery']['status'],
                'outcome' => $node['outcome'],
                'evidence' => $node['evidence'],
                'open' => array_key_exists((int) $quiz->cmid, $graph->nodes(evidence_graph::FILTER_STILL_OPEN)),
                'next' => in_array((int) $quiz->cmid, $graph->next_steps(), true),
            ];
        }
        $this->assertSame($public['passing'], $public['failing'], 'A hidden grade must not be inferable');
        $this->assertSame(evidence_graph::OUTCOME_PASS_UNKNOWN, $public['passing']['outcome']);
    }

    /**
     * When the grade becomes visible, the outcome follows it.
     */
    public function test_visible_grade_drives_outcome(): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $student = $gen->create_and_enrol($course, 'student');
        $assign = $gen->create_module('assign', ['course' => $course->id, 'grade' => 100]);
        $DB->set_field('grade_items', 'gradepass', 50, ['itemmodule' => 'assign', 'iteminstance' => $assign->id]);
        $gradeitem = \grade_item::fetch(['itemmodule' => 'assign', 'iteminstance' => $assign->id, 'courseid' => $course->id]);
        $gradeitem->update_final_grade((int) $student->id, 30);
        rebuild_course_cache((int) $course->id, true);

        $structure = course_structure::load((int) $course->id);
        $node = (new activity_evidence_graph_service($structure))
            ->build(new real_learner_context($structure, (int) $student->id))->get((int) $assign->cmid);
        $this->assertSame('received_failed', $node['grade']['status']);
        $this->assertFalse($node['completion']['passed']);
        $this->assertSame(evidence_graph::OUTCOME_FAILED_RECOVERABLE, $node['outcome']);
        $this->assertFalse(evidence_graph::done($node));
    }
}
