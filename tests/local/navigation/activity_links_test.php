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

    /**
     * Every page of the plugin builds activity links through activity_links only.
     */
    public function test_no_other_place_builds_activity_links(): void {
        global $CFG;
        $root = $CFG->dirroot . '/local/coursectrl';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace($root, '', $file->getPathname());
            if (
                !preg_match('/\.(php|mustache)$/', $path) || preg_match('#^/(tests|tools|docs)/|/tests/|node_modules#', $path)
                    || $path === '/classes/local/navigation/activity_links.php'
            ) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            if (preg_match('#\'/view\.php\'|/mod/[^\s\'"]*view\.php|/course/(modedit|editsection)\.php#', $code, $match)) {
                $found[] = $path . ': ' . $match[0];
            }
        }
        $this->assertSame([], $found);
    }

    /**
     * The position is what each course format defines, and the anchor of core's own activity markup.
     *
     * @dataProvider formats
     * @param string $format Course format.
     * @param array $options Format options.
     * @param string $pattern Pattern of the position.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('formats')]
    public function test_positions_in_course_formats(string $format, array $options, string $pattern): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['format' => $format, 'numsections' => 2] + $options);
        $page = $gen->create_module('page', ['course' => $course->id, 'section' => $format === 'singleactivity' ? 0 : 2]);
        $label = $gen->create_module('label', ['course' => $course->id, 'section' => $format === 'singleactivity' ? 0 : 1]);
        $links = activity_links::for_cmid((int) $course->id, (int) $page->cmid);
        $this->assertMatchesRegularExpression($pattern, $links['position']);
        $this->assertStringEndsWith('#module-' . $page->cmid, $links['position']);
        $positions = activity_links::positions((int) $course->id);
        $this->assertSame($links['position'], $positions[(int) $page->cmid]);
        // A label has no own page: no view link is invented.
        $labellinks = activity_links::for_cmid((int) $course->id, (int) $label->cmid);
        $this->assertSame('', $labellinks['view']);
        $this->assertNotSame('', $labellinks['position']);
        if ($format === 'topics') {
            // Core really renders an element with this id.
            $PAGE->set_url('/course/view.php', ['id' => $course->id]);
            $PAGE->set_course($course);
            $courseformat = course_get_format($course);
            $renderer = $PAGE->get_renderer('format_topics');
            $class = $courseformat->get_output_classname('content');
            if (!empty($options['coursedisplay'])) {
                $courseformat->set_sectionnum(2);
            }
            $this->assertStringContainsString('id="module-' . $page->cmid . '"', $renderer->render(new $class($courseformat)));
        }
    }

    /**
     * Course formats.
     *
     * @return array
     */
    public static function formats(): array {
        return [
            'topics, all sections' => ['topics', ['coursedisplay' => COURSE_DISPLAY_SINGLEPAGE], '#/course/(view|section)\.php\?#'],
            'topics, one section per page' => ['topics', ['coursedisplay' => COURSE_DISPLAY_MULTIPAGE],
                '#/course/(section\.php\?id=|view\.php\?id=\d+&section=2)#'],
            'weeks' => ['weeks', [], '#/course/(view|section)\.php\?#'],
            'social' => ['social', [], '#/course/view\.php\?#'],
        ];
    }

    /**
     * Activities in a subsection lead to the subsection's place; hidden sections are closed to learners.
     */
    public function test_subsections_and_hidden_sections(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['numsections' => 2]);
        $student = $gen->create_and_enrol($course, 'student');
        \core\plugininfo\mod::enable_plugin('subsection', 1);
        $subsection = $gen->create_module('subsection', ['course' => $course->id, 'section' => 1]);
        $child = $DB->get_record('course_sections', ['course' => $course->id, 'component' => 'mod_subsection',
            'itemid' => $subsection->id], '*', MUST_EXIST);
        $page = $gen->create_module('page', ['course' => $course->id, 'section' => $child->section]);
        $links = activity_links::for_cmid((int) $course->id, (int) $page->cmid);
        $this->assertStringEndsWith('#module-' . $page->cmid, $links['position']);
        $this->assertStringContainsString('/course/', $links['position']);
        $this->assertStringNotContainsString('edit', $links['position']);
        $hidden = $gen->create_module('page', ['course' => $course->id, 'section' => 2]);
        \core_courseformat\formatactions::section((int) $course->id)
            ->update(get_fast_modinfo($course->id)->get_section_info(2), ['visible' => 0]);
        $this->setUser($student);
        $this->assertSame(
            ['position' => '', 'view' => '', 'settings' => ''],
            activity_links::for_cmid((int) $course->id, (int) $hidden->cmid)
        );
        // An activity of another course is not found through this course.
        $this->assertSame('', activity_links::for_cmid((int) $gen->create_course()->id, (int) $page->cmid)['position']);
    }
}
