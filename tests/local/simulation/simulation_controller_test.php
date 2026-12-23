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

namespace local_coursectrl\local\simulation;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\simulation_controller::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\simulation_scenario::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\scenario_store::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\course_meta::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\simulation\simulation_request::class)]
/**
 * Scenario creation, storage and replay (issues #67-#69).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\simulation\simulation_controller
 * @covers     \local_coursectrl\local\simulation\simulation_scenario
 * @covers     \local_coursectrl\local\simulation\scenario_store
 * @covers     \local_coursectrl\local\simulation\course_meta
 * @covers     \local_coursectrl\local\simulation\simulation_request
 */
final class simulation_controller_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var int Assignment requiring a pass grade of 50 %. */
    private int $assigncmid;

    /** @var int Page with completion only. */
    private int $pagecmid;

    /** @var int Group id. */
    private int $groupid;

    /**
     * Course with an assignment (pass grade 50 of 100, completion requires pass) and a page.
     */
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $assign = $gen->create_module('assign', ['course' => $this->course->id, 'grade' => 100,
            'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1]);
        $page = $gen->create_module('page', ['course' => $this->course->id,
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $this->assigncmid = (int) $assign->cmid;
        $this->pagecmid = (int) $page->cmid;
        $DB->set_field('grade_items', 'gradepass', 50, ['itemmodule' => 'assign', 'iteminstance' => $assign->id]);
        $DB->set_field('course_modules', 'completionpassgrade', 1, ['id' => $this->assigncmid]);
        $this->groupid = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        $this->setAdminUser();
    }

    /**
     * Controller for the course.
     *
     * @return simulation_controller
     */
    private function controller(): simulation_controller {
        return new simulation_controller(course_meta::load((int) $this->course->id));
    }

    /**
     * Course meta derives the state model meta from completion and grade settings.
     */
    public function test_course_meta(): void {
        $meta = course_meta::load((int) $this->course->id);
        $this->assertTrue($meta->cmmeta[$this->assigncmid]['requires_pass']);
        $this->assertEquals(50.0, $meta->cmmeta[$this->assigncmid]['gradepass_pct']);
        $this->assertFalse($meta->cmmeta[$this->pagecmid]['grade_enabled']);
        $this->assertTrue($meta->cmmeta[$this->pagecmid]['completion_enabled']);
        $this->assertSame([$this->groupid], $meta->groupids);
    }

    /**
     * Plain form input becomes a stored, normalised scenario that replays identically.
     */
    public function test_create_store_and_replay(): void {
        $c = $this->controller();
        $fields = [
            'simdate' => '2026-07-01', 'simtime' => '10:00',
            'groupids' => [$this->groupid, 999999],
            'sim_present' => [$this->assigncmid => 1, $this->pagecmid => 1],
            'sim_complete' => [$this->pagecmid => 1],
            'sim_passed' => [$this->assigncmid => 1],
            'sim_grade' => [$this->assigncmid => ''],
        ];
        $result = $c->create($fields, '');
        $this->assertSame([], $result['errors']);
        $this->assertNotNull($result['token']);
        $codes = array_column($result['messages'], 'code');
        $this->assertContains('scenario_group_removed', $codes);
        $this->assertContains('conflict_passed_without_grade', $codes);

        $request = $c->load($result['token']);
        $this->assertNotNull($request->scenario);
        $this->assertSame([$this->groupid], $request->scenario->groupids);
        $this->assertSame(
            ['completed' => false, 'passed' => true, 'grade' => 50.0],
            $request->scenario->get_cm_state($this->assigncmid)
        );
        $this->assertTrue($request->scenario->get_cm_state($this->pagecmid)['completed']);
        $this->assertSame('form', $request->origin);

        // Equal input gives an equal scenario hash: the run is reproducible.
        $again = $c->load($c->create($fields, '')['token']);
        $this->assertSame($request->scenario->hash(), $again->scenario->hash());

        // Learner state for the rule engine.
        $state = $request->scenario->to_learner_state(course_meta::load((int) $this->course->id)->cmmeta);
        $this->assertSame(0, $state->get_completion($this->assigncmid));
        $this->assertSame(1, $state->get_completion($this->pagecmid));
        $this->assertEquals(50.0, $state->get_grade($this->assigncmid));
    }

    /**
     * Issue #68: unchecking "passed" with a leftover grade never re-checks it silently.
     */
    public function test_unchecked_pass_with_old_grade_is_reported(): void {
        $c = $this->controller();
        $result = $c->create([
            'simdate' => '2026-07-01', 'simtime' => '10:00',
            'sim_present' => [$this->assigncmid => 1],
            'sim_grade' => [$this->assigncmid => '80'],
        ], '');
        $state = $c->load($result['token'])->scenario->get_cm_state($this->assigncmid);
        $this->assertFalse($state['passed']);
        $this->assertFalse($state['completed']);
        $this->assertNull($state['grade']);
        $this->assertContains('conflict_unpassed_grade_above_threshold', array_column($result['messages'], 'code'));
    }

    /**
     * The JSON field of the JavaScript form wins over the plain fields.
     */
    public function test_json_field(): void {
        $c = $this->controller();
        $json = json_encode(['version' => 1, 'cms' => [
            (string) $this->assigncmid => ['completed' => true, 'passed' => true, 'grade' => 75],
        ]]);
        $result = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00', 'scenario' => $json,
            'sim_present' => [$this->assigncmid => 1]], '');
        $state = $c->load($result['token'])->scenario->get_cm_state($this->assigncmid);
        $this->assertSame(['completed' => true, 'passed' => true, 'grade' => 75.0], $state);
    }

    /**
     * Duplicate fields, invalid dates and foreign activities are handled without guessing.
     */
    public function test_rejections_and_notices(): void {
        $c = $this->controller();
        $dup = $c->create(['simdate' => '2026-07-01'], 'sim_grade%5B5%5D=1&sim_grade%5B5%5D=2');
        $this->assertNull($dup['token']);
        $this->assertSame(['scenario_duplicate_field'], $dup['errors']);

        $baddate = $c->create(['simdate' => '2026-13-01', 'simtime' => '10:00'], '');
        $this->assertSame(['scenario_timestamp'], $baddate['errors']);

        $foreign = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00', 'sim_present' => [987654 => 1]], '');
        $this->assertNotNull($foreign['token']);
        $this->assertContains('scenario_cm_removed', array_column($foreign['messages'], 'code'));

        // A scenario of another course is refused.
        $payload = ['version' => 1, 'courseid' => $this->course->id + 1, 'timestamp' => 100, 'cms' => []];
        $this->assertSame(['scenario_course'], $c->store($payload, 'form')['errors']);
        $payload = ['version' => 2, 'timestamp' => 100, 'cms' => []];
        $this->assertSame(['scenario_version'], $c->store($payload, 'form')['errors']);
    }

    /**
     * Tokens are bound to the course and the session, expire, and are capped per course.
     */
    public function test_store_security(): void {
        global $SESSION;
        $c = $this->controller();
        $token = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00'], '')['token'];

        $other = $this->getDataGenerator()->create_course();
        $this->assertNull(scenario_store::get((int) $other->id, $token));
        $this->assertNull(scenario_store::get((int) $this->course->id, 'short'));
        $this->assertNull(scenario_store::get((int) $this->course->id, str_repeat('A', 20)));
        $this->assertSame('scenario_expired', $c->load(str_repeat('A', 20))->messages[0]['code']);

        // Expired.
        $SESSION->local_coursectrl_simscenarios[$this->course->id][$token]['created'] = time() - scenario_store::LIFETIME - 1;
        $this->assertNull(scenario_store::get((int) $this->course->id, $token));

        // Another session (fresh $SESSION) does not see the scenario.
        $token = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00'], '')['token'];
        $saved = $SESSION->local_coursectrl_simscenarios;
        unset($SESSION->local_coursectrl_simscenarios);
        $this->assertNull(scenario_store::get((int) $this->course->id, $token));
        $SESSION->local_coursectrl_simscenarios = $saved;

        // Cap per course.
        for ($i = 0; $i < scenario_store::MAX_PER_COURSE + 3; $i++) {
            $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00'], '');
        }
        $this->assertCount(scenario_store::MAX_PER_COURSE, $SESSION->local_coursectrl_simscenarios[$this->course->id]);

        scenario_store::clear((int) $this->course->id);
        $this->assertArrayNotHasKey($this->course->id, $SESSION->local_coursectrl_simscenarios);
    }

    /**
     * A structure change is detected on replay and the scenario is re-validated.
     */
    public function test_revision_change_on_replay(): void {
        $c = $this->controller();
        $token = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00',
            'sim_present' => [$this->pagecmid => 1], 'sim_complete' => [$this->pagecmid => 1]], '')['token'];
        if (method_exists(\core_courseformat\local\cmactions::class, 'delete')) {
            // Moodle 5.2+: course_delete_module() is deprecated.
            \core_courseformat\formatactions::cm((int) $this->course->id)->delete($this->pagecmid);
        } else {
            course_delete_module($this->pagecmid);
        }
        rebuild_course_cache((int) $this->course->id);
        $request = $this->controller()->load($token);
        $codes = array_column($request->messages, 'code');
        $this->assertContains('scenario_revision_changed', $codes);
        $this->assertContains('scenario_cm_removed', $codes);
        $this->assertArrayNotHasKey($this->pagecmid, $request->scenario->cms);
    }

    /**
     * Deep links from findings open the stored witness scenario of the same course only.
     */
    public function test_from_finding(): void {
        global $DB;
        $witness = ['version' => 1, 'timestamp' => 1767225600, 'groupids' => [$this->groupid], 'groupingids' => [],
            'cms' => [(string) $this->assigncmid => ['completed' => true, 'passed' => true, 'grade' => 100]]];
        $riskid = $DB->insert_record('local_coursectrl_risk', (object) ['courseid' => $this->course->id,
            'risktype' => 'journey_unreachable', 'severity' => 'warning', 'entitytype' => 'cm',
            'entityid' => $this->assigncmid, 'detailsjson' => json_encode(['witness_scenario' => $witness]),
            'timecreated' => time()]);
        $result = $this->controller()->from_finding((int) $riskid);
        $request = $this->controller()->load($result['token']);
        $this->assertSame('finding', $request->origin);
        $this->assertSame(1767225600, $request->scenario->timestamp);

        $other = $this->getDataGenerator()->create_course();
        $foreign = new simulation_controller(course_meta::load((int) $other->id));
        $this->assertSame(['scenario_finding_missing'], $foreign->from_finding((int) $riskid)['errors']);
    }

    /**
     * Issue #66: groupings follow from groups; a grouping without a selected group is reported.
     */
    public function test_groupings_are_derived_from_groups(): void {
        $gen = $this->getDataGenerator();
        $grouping = (int) $gen->create_grouping(['courseid' => $this->course->id])->id;
        $gen->create_grouping_group(['groupingid' => $grouping, 'groupid' => $this->groupid]);
        $c = $this->controller();
        $alone = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00', 'groupingids' => [$grouping]], '');
        $this->assertContains('scenario_grouping_not_derived', array_column($alone['messages'], 'code'));
        $this->assertSame([], $c->load($alone['token'])->scenario->groupingids);

        $withgroup = $c->create(['simdate' => '2026-07-01', 'simtime' => '10:00', 'groupids' => [$this->groupid]], '');
        $this->assertSame([$grouping], $c->load($withgroup['token'])->scenario->groupingids);
    }

    /**
     * Only run=1 marks a legacy query.
     */
    public function test_is_legacy_query(): void {
        $this->assertTrue(simulation_controller::is_legacy_query(['run' => '1', 'simdate' => '2026-01-01']));
        $this->assertFalse(simulation_controller::is_legacy_query(['scenario' => 'x']));
    }

    /**
     * Whatever the course size and the order of the inputs: every value arrives as entered (#67, #69).
     */
    public function test_transport_is_lossless_for_large_courses(): void {
        mt_srand(67);
        foreach ([1, 10, 100, 500] as $number) {
            $cmmeta = [];
            $cms = [];
            for ($cmid = 1001; $cmid <= 1000 + $number; $cmid++) {
                $cmmeta[$cmid] = simulation_state_model::meta(['completion_enabled' => true, 'grade_enabled' => true,
                    'has_pass_grade' => true, 'gradepass_pct' => 50.0]);
                $grade = [null, 0.0, 49.9, 50.0, 100.0][mt_rand(0, 4)];
                $cms[$cmid] = ['completed' => (bool) mt_rand(0, 1), 'passed' => $grade !== null && $grade >= 50, 'grade' => $grade];
            }
            $keys = array_keys($cms);
            shuffle($keys);
            $shuffled = [];
            $fields = ['sim_present' => [], 'sim_complete' => [], 'sim_passed' => [], 'sim_grade' => []];
            foreach ($keys as $cmid) {
                $shuffled[$cmid] = $cms[$cmid];
                $fields['sim_present'][$cmid] = 1;
                $fields['sim_grade'][$cmid] = $cms[$cmid]['grade'] === null ? '' : (string) $cms[$cmid]['grade'];
                // An unchecked box is absent from the request.
                foreach (['completed' => 'sim_complete', 'passed' => 'sim_passed'] as $key => $name) {
                    if ($cms[$cmid][$key]) {
                        $fields[$name][$cmid] = 1;
                    }
                }
            }
            $json = scenario_request_parser::payload_from_json(json_encode(['version' => 1, 'cms' => $shuffled]), 100, []);
            $this->assertNull($json['error'], "$number activities fit into one request");
            $form = scenario_request_parser::payload_from_fields($fields, 100);
            foreach ([$json['payload'], $form] as $payload) {
                $scenario = simulation_scenario::from_payload($payload, 5, $cmmeta, [], [], 'r', [])['scenario'];
                $this->assertCount($number, $scenario->cms);
                foreach ($cms as $cmid => $expected) {
                    $actual = array_intersect_key($scenario->cms[$cmid], $expected);
                    ksort($actual);
                    ksort($expected);
                    $this->assertSame($expected, $actual, "$number activities, cmid $cmid");
                }
            }
        }
    }
}
