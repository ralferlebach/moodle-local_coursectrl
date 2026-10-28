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
 * Tests for the family URL contract (#64).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\navigation;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\navigation\activity_links::class)]
/**
 * Unit tests for activity_links.
 *
 * @covers \local_coursectrl\local\navigation\activity_links
 */
final class activity_links_test extends \advanced_testcase {
    /**
     * Teachers get position, view and settings; students no settings; hidden activities no view link.
     */
    public function test_links_by_role_and_visibility(): void {
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['numsections' => 2]);
        $teacher = $gen->create_and_enrol($course, 'editingteacher');
        $student = $gen->create_and_enrol($course, 'student');
        $page = $gen->create_module('page', ['course' => $course->id, 'section' => 2]);
        $hidden = $gen->create_module('page', ['course' => $course->id, 'section' => 1, 'visible' => 0]);

        $this->setUser($teacher);
        $links = activity_links::for_cmid((int) $course->id, (int) $page->cmid);
        $this->assertStringContainsString('#module-' . $page->cmid, $links['position']);
        $this->assertStringContainsString('/mod/page/view.php?id=' . $page->cmid, $links['view']);
        $this->assertStringContainsString('/course/modedit.php?update=' . $page->cmid, $links['settings']);
        $section = get_fast_modinfo($course)->get_section_info(2);
        $expected = course_get_url($course, $section, ['navigation' => true])->out(false);
        $this->assertSame($expected . '#module-' . $page->cmid, $links['position']);
        $sectionlinks = activity_links::for_section($section);
        $this->assertSame($expected, $sectionlinks['position']);
        $this->assertStringContainsString('/course/editsection.php?id=' . $section->id, $sectionlinks['settings']);

        $this->setUser($student);
        $links = activity_links::for_cmid((int) $course->id, (int) $page->cmid);
        $this->assertNotSame('', $links['view']);
        $this->assertSame('', $links['settings']);
        $this->assertSame('', activity_links::for_section($section)['settings']);
        $hiddenlinks = activity_links::for_cmid((int) $course->id, (int) $hidden->cmid);
        $this->assertSame('', $hiddenlinks['view'], 'No view link for an activity the student cannot open');

        $this->assertSame(
            ['position' => '', 'view' => '', 'settings' => ''],
            activity_links::for_cmid((int) $course->id, 999999)
        );
    }
}
