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

namespace local_coursectrl\output;

use local_coursectrl\local\inventory\inventory_service;
use local_coursectrl\local\learner\learner_service;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\inventory\section_names::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\learner_service::class)]
/**
 * Names with an ampersand or an angle bracket appear as the teacher typed them.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_coursectrl\local\inventory\section_names
 * @covers \local_coursectrl\local\learner\learner_service
 */
final class plain_names_test extends \advanced_testcase {
    /** @var string End of every name. */
    private const NAME = ' & more, 2 < 3';

    /**
     * Course in which every name needs escaping.
     *
     * @return \stdClass course and learner
     */
    private function setup_course(): \stdClass {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('dashboard_inventory', 'show', 'local_coursectrl');
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['fullname' => 'Course' . self::NAME, 'shortname' => 'Short' . self::NAME,
            'enablecompletion' => 1, 'numsections' => 1], ['createsections' => true]);
        $DB->set_field('course_sections', 'name', 'Week' . self::NAME, ['course' => $course->id]);
        $group = $generator->create_group(['courseid' => $course->id, 'name' => 'Group' . self::NAME]);
        $one = $generator->create_module('assign', ['course' => $course->id, 'section' => 1, 'name' => 'Goal' . self::NAME,
            'duedate' => time() + WEEKSECS, 'completion' => COMPLETION_TRACKING_MANUAL]);
        $conditions = [['type' => 'completion', 'cm' => (int) $one->cmid, 'e' => 1], ['type' => 'group', 'id' => (int) $group->id]];
        $generator->create_module('assign', ['course' => $course->id, 'section' => 1, 'name' => 'Next' . self::NAME,
            'duedate' => time() - DAYSECS, 'completion' => COMPLETION_TRACKING_MANUAL,
            'availability' => json_encode(['op' => '&', 'c' => $conditions, 'showc' => [true, true]])]);
        rebuild_course_cache($course->id, true);
        $learner = $generator->create_and_enrol($course, 'student');
        return (object) ['course' => get_course($course->id), 'learner' => $learner];
    }

    /**
     * No page shows an entity where the name has a character.
     */
    public function test_pages(): void {
        global $PAGE;
        $courseid = (int) $this->setup_course()->course->id;
        $PAGE->set_url('/local/coursectrl/index.php');
        (new \local_coursectrl\manager\batch_manager())
            ->execute($courseid, 'shift_dates', ['delta' => DAYSECS], [], (int) get_admin()->id);
        $snapshot = (new inventory_service())->build_for_course($courseid);
        $renderer = $PAGE->get_renderer('local_coursectrl');
        $pages = [
            'dashboard' => new dashboard_page($snapshot),
            'consistency' => new checks_page(get_course($courseid)),
            'risks' => new checks_page(get_course($courseid), 'risks', true),
            'simulation' => new checks_page(get_course($courseid), 'simulation'),
            'dependencies' => new graph_page($snapshot, ['hideindependents' => false]),
            'manage' => new manage_page($snapshot),
            'timeline' => new timeline_page($snapshot),
            'gantt' => new timeline_page($snapshot, ['tab' => 'gantt']),
            'history' => new history_page($courseid),
        ];
        foreach ($pages as $name => $page) {
            $html = $renderer->render($page);
            $this->assertStringContainsString('&amp;', $html, $name);
            $this->assertDoesNotMatchRegularExpression('/&amp;(amp|lt|gt|quot);/', $html, $name);
        }
    }

    /**
     * The learner service gives plain text, so blocks, messages and calendars show the name as it is.
     */
    public function test_learner_service(): void {
        $setup = $this->setup_course();
        $this->setUser($setup->learner);
        $service = new learner_service();
        $overview = $service->get_overview((int) $setup->course->id, (int) $setup->learner->id);
        $this->assertSame(['Goal' . self::NAME, 'Next' . self::NAME], array_column($overview['activities'], 'name'));
        $this->assertSame(['Week' . self::NAME], array_unique(array_column($overview['activities'], 'sectionname')));
        $this->assertSame('Goal' . self::NAME, $overview['tip']['name']);
        $deadlines = $service->get_deadlines((int) $setup->course->id, (int) $setup->learner->id, time());
        $this->assertContains('Goal' . self::NAME, array_column($deadlines, 'name'));
        $this->assertSame(['Short' . self::NAME], array_unique(array_column($deadlines, 'course')));
    }
}
