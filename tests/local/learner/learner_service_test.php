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
 * Tests for the learner service and its external function (local #61).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use core_external\external_api;
use local_coursectrl\external\get_my_recommendations;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\learner_service::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\external\get_my_recommendations::class)]
/**
 * Learner service tests.
 *
 * @covers \local_coursectrl\local\learner\learner_service
 * @covers \local_coursectrl\external\get_my_recommendations
 */
final class learner_service_test extends \advanced_testcase {
    /**
     * Course: Intro (manual) unlocks Chapter (manual); Quiz with pass grade; hidden page.
     *
     * @return array
     */
    private function course(): array {
        global $DB;
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1]);
        $student = $gen->create_and_enrol($course, 'student');
        $intro = $gen->create_module('page', ['course' => $course->id, 'name' => 'Intro',
            'completion' => COMPLETION_TRACKING_MANUAL]);
        $chapter = $gen->create_module('page', ['course' => $course->id, 'name' => 'Chapter',
            'completion' => COMPLETION_TRACKING_MANUAL,
            'availability' => json_encode(['op' => '&', 'showc' => [true],
                'c' => [['type' => 'completion', 'cm' => (int) $intro->cmid, 'e' => 1]]])]);
        $assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Essay', 'grade' => 100,
            'duedate' => time() + 30 * DAYSECS, 'assignsubmission_onlinetext_enabled' => 1]);
        $DB->set_field('grade_items', 'gradepass', 50, ['itemmodule' => 'assign', 'iteminstance' => $assign->id]);
        $secret = $gen->create_module('page', ['course' => $course->id, 'name' => 'Secret', 'visible' => 0]);
        rebuild_course_cache((int) $course->id, true);
        return compact('course', 'student', 'intro', 'chapter', 'assign', 'secret');
    }

    /**
     * The tip names what unlocks the most; locked and hidden activities are handled correctly.
     */
    public function test_overview_and_tip(): void {
        $this->resetAfterTest();
        $f = $this->course();
        $overview = (new learner_service())->get_overview((int) $f['course']->id, (int) $f['student']->id);

        $this->assertSame(learner_service::API_VERSION, $overview['version']);
        $bycm = array_column($overview['activities'], null, 'cmid');
        $this->assertArrayNotHasKey((int) $f['secret']->cmid, $bycm, 'Hidden activities are not listed');
        $this->assertTrue($bycm[(int) $f['intro']->cmid]['available']);
        $this->assertFalse($bycm[(int) $f['chapter']->cmid]['available']);
        $this->assertTrue($bycm[(int) $f['chapter']->cmid]['opens_later']);
        $this->assertSame('incomplete', $bycm[(int) $f['intro']->cmid]['completion']);
        $this->assertSame('pending', $bycm[(int) $f['assign']->cmid]['grade']);

        $this->assertSame((int) $f['intro']->cmid, $overview['tip']['cmid']);
        $this->assertSame('unlocks', $overview['tip']['reason']);
        $this->assertSame(1, $overview['tip']['unlocks']);
        $this->assertSame((int) $f['assign']->cmid, $overview['alternative']['cmid']);
        $this->assertNotContains(
            (int) $f['chapter']->cmid,
            [$overview['tip']['cmid'], $overview['alternative']['cmid']],
            'A locked activity is never recommended'
        );
        $this->assertSame(['total' => 3, 'succeeded' => 0, 'open' => 2, 'locked' => 1], $overview['counts']);
    }

    /**
     * A failed attempt that can be repeated comes first; a completed activity is no longer recommended.
     */
    public function test_retry_comes_first_and_done_is_not_recommended(): void {
        $this->resetAfterTest();
        $f = $this->course();
        $course = $f['course'];
        $completion = new \completion_info($course);
        $completion->update_state(
            get_fast_modinfo($course)->get_cm((int) $f['intro']->cmid),
            COMPLETION_COMPLETE,
            (int) $f['student']->id
        );
        $gradeitem = \grade_item::fetch(['itemmodule' => 'assign', 'iteminstance' => $f['assign']->id,
            'courseid' => $course->id]);
        $gradeitem->update_final_grade((int) $f['student']->id, 20);
        rebuild_course_cache((int) $course->id, true);

        $overview = (new learner_service())->get_overview((int) $course->id, (int) $f['student']->id);
        $bycm = array_column($overview['activities'], null, 'cmid');
        $this->assertSame('succeeded', $bycm[(int) $f['intro']->cmid]['outcome']);
        $this->assertSame('failed', $bycm[(int) $f['assign']->cmid]['grade']);
        $this->assertSame((int) $f['assign']->cmid, $overview['tip']['cmid']);
        $this->assertSame('retry', $overview['tip']['reason']);
        $this->assertSame((int) $f['chapter']->cmid, $overview['alternative']['cmid']);
        $this->assertNotSame((int) $f['intro']->cmid, $overview['alternative']['cmid']);
    }

    /**
     * External function: only for the calling user, capability checked, return structure valid.
     */
    public function test_external_function(): void {
        $this->resetAfterTest();
        $f = $this->course();
        $this->setUser($f['student']);
        $result = external_api::clean_returnvalue(
            get_my_recommendations::execute_returns(),
            get_my_recommendations::execute((int) $f['course']->id)
        );
        $this->assertSame((int) $f['intro']->cmid, $result['tip']['cmid']);
        $this->assertCount(3, $result['activities']);

        // Someone not enrolled cannot read anything.
        $outsider = $this->getDataGenerator()->create_user();
        $this->setUser($outsider);
        $this->expectException(\require_login_exception::class);
        get_my_recommendations::execute((int) $f['course']->id);
    }

    /**
     * Without the capability the call is refused.
     */
    public function test_external_function_requires_capability(): void {
        global $DB;
        $this->resetAfterTest();
        $f = $this->course();
        $role = $DB->get_field('role', 'id', ['shortname' => 'student']);
        assign_capability(
            'local/coursectrl:viewownrecommendations',
            CAP_PROHIBIT,
            (int) $role,
            \context_course::instance((int) $f['course']->id)->id,
            true
        );
        $this->setUser($f['student']);
        $this->expectException(\required_capability_exception::class);
        get_my_recommendations::execute((int) $f['course']->id);
    }

    /**
     * The service is registered for Learn Tip.
     */
    public function test_function_is_registered(): void {
        global $DB;
        $this->resetAfterTest();
        $this->assertTrue($DB->record_exists(
            'external_functions',
            ['name' => 'local_coursectrl_get_my_recommendations', 'component' => 'local_coursectrl']
        ));
    }
}
