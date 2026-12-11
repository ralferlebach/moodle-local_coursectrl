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

namespace local_coursectrl\local\analysis;

use local_coursectrl\local\evidence\course_structure;
use local_coursectrl\local\evidence\recovery;
use local_coursectrl\local\simulation\course_meta;
use local_coursectrl\local\simulation\simulation_scenario;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\evidence_findings::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\finding_migration::class)]
/**
 * Deep analysis case classes: one matching and one non-matching fixture each (issue #71 DoD).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\analysis\evidence_findings
 * @covers     \local_coursectrl\local\analysis\finding_migration
 */
final class evidence_findings_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var int Time base. */
    private int $now;

    /**
     * Fresh course.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        recovery::reset_caches();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $this->now = time();
        $this->setAdminUser();
    }

    /**
     * Page with manual completion.
     *
     * @param string $name Name.
     * @param array $conditions AND conditions.
     * @param array $extra Extra fields.
     * @return int cmid
     */
    private function page(string $name, array $conditions = [], array $extra = []): int {
        $record = ['course' => $this->course->id, 'name' => $name, 'completion' => COMPLETION_TRACKING_MANUAL] + $extra;
        if ($conditions) {
            $record['availability'] = json_encode(['op' => '&', 'c' => $conditions,
                'showc' => array_fill(0, count($conditions), true)]);
        }
        return (int) $this->getDataGenerator()->create_module('page', $record)->cmid;
    }

    /**
     * Make an activity a course completion criterion.
     *
     * @param int $cmid Course module id.
     */
    private function criterion(int $cmid): void {
        global $DB;
        $DB->insert_record('course_completion_criteria', (object) ['course' => $this->course->id, 'criteriatype' => 4,
            'module' => 'page', 'moduleinstance' => $cmid]);
    }

    /**
     * Run the analysis.
     *
     * @param array|null $profiles Profiles (default: no groups).
     * @param bool $truncated Coverage capped.
     * @return array Findings keyed by "case_class:cmid".
     */
    private function analyse(?array $profiles = null, bool $truncated = false): array {
        rebuild_course_cache((int) $this->course->id, true);
        $structure = course_structure::load((int) $this->course->id);
        $result = (new evidence_findings($structure))->analyse(
            $profiles ?? [['groupids' => [], 'label' => 'none']],
            $truncated,
            $this->now
        );
        $out = [];
        foreach ($result['findings'] as $finding) {
            $this->assertArrayNotHasKey('probability', $finding);
            $this->assertContains($finding['status'], ['confirmed', 'conditional', 'unknown', 'not_applicable']);
            foreach ($finding['cmids'] as $cmid) {
                $out[$finding['case_class'] . ':' . $cmid] = $finding;
            }
        }
        return $out;
    }

    /**
     * Timing deadlock: matching (prerequisite opens after the deadline) and non-matching.
     */
    public function test_timing_deadlock(): void {
        $late = $this->page('Opens late', [['type' => 'date', 'd' => '>=', 't' => $this->now + 10 * DAYSECS]]);
        $bad = $this->page('Too early deadline', [['type' => 'completion', 'cm' => $late, 'e' => 1],
            ['type' => 'date', 'd' => '<', 't' => $this->now + 5 * DAYSECS]]);
        $good = $this->page('Late deadline', [['type' => 'completion', 'cm' => $late, 'e' => 1],
            ['type' => 'date', 'd' => '<', 't' => $this->now + 30 * DAYSECS]]);
        $findings = $this->analyse();
        $this->assertArrayHasKey('timing_deadlock:' . $bad, $findings);
        $finding = $findings['timing_deadlock:' . $bad];
        $this->assertSame('confirmed', $finding['status']);
        $this->assertSame('condition.timing_deadlock', $finding['cause']['code']);
        $this->assertSame('evidence.timing_deadlock', $finding['evidence_code']);
        $this->assertSame('settings', $finding['actions'][0]['kind']);
        $this->assertSame([$late], array_column($finding['journey_steps'], 'cmid'));
        $this->assertSame('unreachable', $finding['questions']['future_access']);
        $this->assertEmpty(array_filter(array_keys($findings), fn($k) => str_ends_with($k, ':' . $good)));
    }

    /**
     * Impossible prerequisite with downstream folding: matching (untracked) and non-matching (tracked).
     */
    public function test_impossible_prerequisite_and_root_folding(): void {
        $untracked = (int) $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'name' => 'Untracked', 'completion' => 0])->cmid;
        $root = $this->page('Needs untracked', [['type' => 'completion', 'cm' => $untracked, 'e' => 1]]);
        $downstream = $this->page('Downstream', [['type' => 'completion', 'cm' => $root, 'e' => 1]]);
        $tracked = $this->page('Tracked');
        $fine = $this->page('Needs tracked', [['type' => 'completion', 'cm' => $tracked, 'e' => 1]]);
        $findings = $this->analyse();

        $finding = $findings['impossible_prerequisite:' . $root];
        $this->assertSame('confirmed', $finding['status']);
        $this->assertSame('prerequisite.no_tracking', $finding['cause']['code']);
        $this->assertSame([$downstream], $finding['cascade_cmids']);
        $this->assertArrayNotHasKey('impossible_prerequisite:' . $downstream, $findings);
        $this->assertEmpty(array_filter(array_keys($findings), fn($k) => str_ends_with($k, ':' . $fine)));
    }

    /**
     * Group conflict: matching (needs two exclusive groups) and non-matching (single group, no criterion).
     */
    public function test_group_conflict(): void {
        $gen = $this->getDataGenerator();
        $g1 = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $g2 = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $both = $this->page('Both groups', [['type' => 'group', 'id' => $g1], ['type' => 'group', 'id' => $g2]]);
        $one = $this->page('Group 1 only', [['type' => 'group', 'id' => $g1]]);
        $critone = $this->page('Criterion group 1', [['type' => 'group', 'id' => $g1]]);
        $this->criterion($critone);
        $profiles = [['groupids' => [], 'label' => 'none'], ['groupids' => [$g1], 'label' => 'g1'],
            ['groupids' => [$g2], 'label' => 'g2']];
        $findings = $this->analyse($profiles);

        $this->assertSame('confirmed', $findings['group_conflict:' . $both]['status']);
        $this->assertArrayNotHasKey('group_conflict:' . $one, $findings);
        $this->assertSame('conditional', $findings['group_conflict:' . $critone]['status']);
        $this->assertTrue($findings['group_conflict:' . $critone]['completion_block']);
        // A conflict for everybody becomes conditional when the profile set was capped.
        $capped = $this->analyse($profiles, true);
        $this->assertSame('conditional', $capped['group_conflict:' . $both]['status']);
    }

    /**
     * Deadline too early: matching (expected completion before opening) and non-matching.
     */
    public function test_deadline_too_early(): void {
        $bad = $this->page(
            'Expected too early',
            [['type' => 'date', 'd' => '>=', 't' => $this->now + 10 * DAYSECS]],
            ['completionexpected' => $this->now + 2 * DAYSECS]
        );
        $good = $this->page(
            'Expected later',
            [['type' => 'date', 'd' => '>=', 't' => $this->now + 10 * DAYSECS]],
            ['completionexpected' => $this->now + 20 * DAYSECS]
        );
        $findings = $this->analyse();
        $this->assertSame('deadline_before_access', $findings['deadline_too_early:' . $bad]['type']);
        $this->assertArrayNotHasKey('deadline_too_early:' . $good, $findings);
    }

    /**
     * Impossible completion criterion: matching and non-matching.
     */
    public function test_impossible_completion_criterion(): void {
        $untracked = (int) $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'name' => 'Untracked', 'completion' => 0])->cmid;
        $blocked = $this->page('Blocked criterion', [['type' => 'completion', 'cm' => $untracked, 'e' => 1]]);
        $this->criterion($blocked);
        $findings = $this->analyse();
        $finding = $findings['impossible_completion_criterion:' . $blocked];
        $this->assertSame('completion_unreachable', $finding['type']);
        $this->assertSame('confirmed', $finding['status']);
        $this->assertSame('error', $findings['impossible_prerequisite:' . $blocked]['severity']);

        global $DB;
        $DB->delete_records('course_completion_criteria');
        $open = $this->page('Open criterion');
        $this->criterion($open);
        $this->assertArrayNotHasKey('impossible_completion_criterion:' . $open, $this->analyse());
    }

    /**
     * Retake exhausted: matching (one attempt) and non-matching (unlimited attempts).
     */
    public function test_retake_exhausted(): void {
        global $DB;
        $gen = $this->getDataGenerator();
        $limited = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'One attempt', 'attempts' => 1,
            'grade' => 10]);
        $unlimited = $gen->create_module('quiz', ['course' => $this->course->id, 'name' => 'Unlimited', 'attempts' => 0,
            'grade' => 10]);
        $DB->set_field('grade_items', 'gradepass', 5, ['itemmodule' => 'quiz']);
        $item1 = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'quiz', 'iteminstance' => $limited->id]);
        $item2 = (int) $DB->get_field('grade_items', 'id', ['itemmodule' => 'quiz', 'iteminstance' => $unlimited->id]);
        $after1 = $this->page('After one attempt', [['type' => 'grade', 'id' => $item1, 'min' => 50]]);
        $after2 = $this->page('After unlimited', [['type' => 'grade', 'id' => $item2, 'min' => 50]]);
        $findings = $this->analyse();

        $finding = $findings['retake_exhausted:' . $after1];
        $this->assertSame('conditional', $finding['status']);
        $this->assertSame('fail', $finding['grademode']);
        $this->assertSame('recovery.exhausted', $finding['cause']['code']);
        $this->assertEmpty(array_filter(array_keys($findings), fn($k) => str_ends_with($k, ':' . $after2)));
    }

    /**
     * Unknown behaviour: matching (unsupported condition plugin) and non-matching.
     */
    public function test_unknown_behavior_and_witness_scenario(): void {
        $plugin = $this->page('Profile field', [['type' => 'profile', 'sf' => 'email', 'op' => 'isequalto', 'v' => 'x']]);
        $plain = $this->page('Plain');
        $findings = $this->analyse();
        $finding = $findings['unknown_behavior:' . $plugin];
        $this->assertSame('unknown', $finding['status']);
        $this->assertSame('uncertain', $finding['certainty']);
        $this->assertEmpty(array_filter(array_keys($findings), fn($k) => str_ends_with($k, ':' . $plain)));

        // The witness scenario is a valid simulation scenario of this course.
        $meta = course_meta::load((int) $this->course->id);
        $result = simulation_scenario::from_payload(
            $finding['witness_scenario'],
            (int) $this->course->id,
            $meta->cmmeta,
            $meta->groupids,
            $meta->groupingids,
            $meta->revision
        );
        $this->assertSame([], $result['errors']);
    }

    /**
     * Migration: old types and persisted legacy results map to evidence codes without probability.
     */
    public function test_migration(): void {
        $old = finding_migration::annotate(['type' => 'journey_unreachable', 'probability' => 1.0, 'severity' => 'error']);
        $this->assertArrayNotHasKey('probability', $old);
        $this->assertTrue($old['legacy']);
        $this->assertSame('conditional', $old['status']);
        $this->assertSame('evidence.unknown_behavior', $old['evidence_code']);
        $cycle = finding_migration::annotate(['type' => 'circular_dep_transitive', 'status' => 'confirmed']);
        $this->assertSame('impossible_prerequisite', $cycle['case_class']);
        $this->assertSame('certain', $cycle['certainty']);
        $hint = finding_migration::annotate(['type' => 'long_dep_chain']);
        $this->assertSame('not_applicable', $hint['status']);
        $new = finding_migration::annotate(['type' => 'evidence_blockage', 'case_class' => 'timing_deadlock',
            'status' => 'confirmed']);
        $this->assertSame('evidence.timing_deadlock', $new['evidence_code']);
        foreach (array_keys(finding_migration::MAP) as $type) {
            $this->assertNotEmpty(finding_migration::annotate(['type' => $type])['case_class']);
        }
    }
}
