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
 * Course completion: all criterion types, core aggregation, unknown instead of reachable (#46).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\analysis\evidence_findings;

#[\PHPUnit\Framework\Attributes\CoversClass(completion_model::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\evidence_findings::class)]
/**
 * Completion model tests.
 *
 * @covers \local_coursectrl\local\evidence\completion_model
 * @covers \local_coursectrl\local\analysis\evidence_findings
 */
final class completion_model_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /**
     * Course with completion and two pages.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/completionlib.php');
        foreach (['activity', 'grade', 'self'] as $type) {
            require_once($CFG->dirroot . "/completion/criteria/completion_criteria_$type.php");
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
    }

    /**
     * A page with manual completion.
     *
     * @param array $extra Extra fields.
     * @return int cmid
     */
    private function page(array $extra = []): int {
        return (int) $this->getDataGenerator()->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL] + $extra)->cmid;
    }

    /**
     * Configure criteria through core's criterion classes, as the completion settings form does.
     *
     * @param int[] $activities Activity cmids.
     * @param float|null $grade Course grade criterion value.
     * @param bool $self Self completion.
     * @param int $overall Overall method.
     * @param int $activitymethod Activity method.
     */
    private function criteria(array $activities, ?float $grade, bool $self, int $overall, int $activitymethod): void {
        $data = (object) ['id' => $this->course->id];
        if ($activities) {
            $data->criteria_activity = array_fill_keys($activities, 1);
            (new \completion_criteria_activity())->update_config($data);
        }
        if ($grade !== null) {
            $data->criteria_grade = 1;
            $data->criteria_grade_value = $grade;
            (new \completion_criteria_grade())->update_config($data);
            // The gradebook creates the course item on first use; reading the model never does.
            \grade_item::fetch_course_item($this->course->id);
        }
        if ($self) {
            $data->criteria_self = 1;
            (new \completion_criteria_self())->update_config($data);
        }
        foreach ([null => $overall, COMPLETION_CRITERIA_TYPE_ACTIVITY => $activitymethod] as $type => $method) {
            $aggregation = new \completion_aggregation(['course' => $this->course->id, 'criteriatype' => $type ?: null]);
            $aggregation->setMethod($method);
            $aggregation->save();
        }
    }

    /**
     * The model reads what core reads: criteria of every type, methods and the course grade item.
     */
    public function test_load_matches_core(): void {
        $a = $this->page();
        $b = $this->page();
        $this->criteria([$a, $b], 60.0, true, COMPLETION_AGGREGATION_ANY, COMPLETION_AGGREGATION_ALL);
        $item = \grade_item::fetch_course_item($this->course->id);

        $model = completion_model::load((int) $this->course->id);
        $info = new \completion_info($this->course);

        $this->assertTrue($model->enabled);
        $this->assertCount(count($info->get_criteria()), $model->criteria);
        $this->assertEqualsCanonicalizing([COMPLETION_CRITERIA_TYPE_ACTIVITY, COMPLETION_CRITERIA_TYPE_ACTIVITY,
            COMPLETION_CRITERIA_TYPE_GRADE, COMPLETION_CRITERIA_TYPE_SELF], array_column($model->criteria, 'type'));
        $this->assertSame((int) $info->get_aggregation_method(), $model->overall);
        $this->assertSame(COMPLETION_AGGREGATION_ANY, $model->overall);
        $this->assertSame(
            (int) $info->get_aggregation_method(COMPLETION_CRITERIA_TYPE_ACTIVITY),
            $model->typemethods[COMPLETION_CRITERIA_TYPE_ACTIVITY]
        );
        $this->assertSame((int) $item->id, $model->coursegrade['itemid']);
        $this->assertSame((float) $item->grademax, $model->coursegrade['grademax']);
        $this->assertSame((float) $item->grademin, $model->coursegrade['grademin']);
        $this->assertArrayHasKey('aggregation', $model->coursegrade);
        $grade = array_values(array_filter($model->criteria, fn ($c) => $c['type'] === COMPLETION_CRITERIA_TYPE_GRADE))[0];
        $this->assertSame(60.0, $grade['gradepass']);
        $this->assertEqualsCanonicalizing([$a, $b], $model->activity_cmids());
    }

    /**
     * Three-valued ALL and ANY.
     */
    public function test_aggregate(): void {
        $y = completion_model::YES;
        $n = completion_model::NO;
        $u = completion_model::UNKNOWN;
        $this->assertSame($y, completion_model::aggregate(completion_model::ALL, [$y, $y]));
        $this->assertSame($n, completion_model::aggregate(completion_model::ALL, [$y, $n, $u]));
        $this->assertSame($u, completion_model::aggregate(completion_model::ALL, [$y, $u]));
        $this->assertSame($y, completion_model::aggregate(completion_model::ANY, [$n, $y, $u]));
        $this->assertSame($u, completion_model::aggregate(completion_model::ANY, [$n, $u]));
        $this->assertSame($n, completion_model::aggregate(completion_model::ANY, [$n, $n]));
    }

    /**
     * Activity ALL/ANY, the course grade and unexamined types, aggregated like core.
     *
     * @dataProvider evaluate_provider
     * @param array $activities Activity results by position (yes/no/unknown).
     * @param float|null $grade Course grade criterion.
     * @param bool $self Self completion.
     * @param int $overall Overall method.
     * @param int $activitymethod Activity method.
     * @param string $expected Expected result.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('evaluate_provider')]
    public function test_evaluate(
        array $activities,
        ?float $grade,
        bool $self,
        int $overall,
        int $activitymethod,
        string $expected
    ): void {
        $cmids = [];
        $values = [];
        foreach ($activities as $value) {
            $cmid = $this->page();
            $cmids[] = $cmid;
            $values[$cmid] = $value;
        }
        $this->criteria($cmids, $grade, $self, $overall, $activitymethod);
        $model = completion_model::load((int) $this->course->id);
        $result = $model->evaluate(fn (int $cmid) => $values[$cmid]);
        $this->assertSame($expected, $result['value']);
    }

    /**
     * Cases. Course grade maximum is 100.
     *
     * @return array
     */
    public static function evaluate_provider(): array {
        $all = 1;
        $any = 2;
        return [
            'all activities, one blocked' => [['yes', 'no'], null, false, $all, $all, 'no'],
            'any activity, one reachable' => [['yes', 'no'], null, false, $all, $any, 'yes'],
            'any activity, none reachable' => [['no', 'no'], null, false, $all, $any, 'no'],
            'activities fine, self completion unknown' => [['yes'], null, true, $all, $all, 'unknown'],
            'overall any: blocked activities or self' => [['no'], null, true, $any, $all, 'unknown'],
            'course grade above maximum' => [['yes'], 150.0, false, $all, $all, 'no'],
            'course grade within maximum' => [['yes'], 60.0, false, $all, $all, 'unknown'],
            'overall any: grade impossible, activity fine' => [['yes'], 150.0, false, $any, $all, 'yes'],
            'only an unexamined criterion' => [[], null, true, $all, $all, 'unknown'],
        ];
    }

    /**
     * Course-level findings: unknown criteria give a notice, never "reachable"; a grade pass above
     * the course maximum is an error even without any activity criterion.
     */
    public function test_findings_never_release_unknown_criteria(): void {
        $page = $this->page();
        $this->criteria([$page], null, true, COMPLETION_AGGREGATION_ALL, COMPLETION_AGGREGATION_ALL);
        $types = $this->finding_types();
        $this->assertContains('completion_unknown', $types);
        $this->assertNotContains('completion_reachable', $types);
        $this->assertNotContains('completion_unreachable', $types);

        $DB = $GLOBALS['DB'];
        $DB->delete_records('course_completion_criteria', ['course' => $this->course->id]);
        $this->criteria([], 150.0, false, COMPLETION_AGGREGATION_ALL, COMPLETION_AGGREGATION_ALL);
        $this->assertContains('completion_unreachable', $this->finding_types());

        // Criteria without module (the old checker skipped them before looking at the type).
        $DB->delete_records('course_completion_criteria', ['course' => $this->course->id]);
        $this->criteria([$page], null, false, COMPLETION_AGGREGATION_ALL, COMPLETION_AGGREGATION_ALL);
        $types = $this->finding_types();
        $this->assertNotContains('completion_unknown', $types);
        $this->assertNotContains('completion_unreachable', $types);
    }

    /**
     * Course-level finding types of an analysis.
     *
     * @return string[]
     */
    private function finding_types(): array {
        rebuild_course_cache((int) $this->course->id, true);
        $result = (new evidence_findings(course_structure::load((int) $this->course->id)))
            ->analyse([['groupids' => [], 'label' => 'none']], false, time());
        return array_column($result['findings'], 'type');
    }
}
