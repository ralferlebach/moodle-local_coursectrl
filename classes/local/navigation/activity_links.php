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
 * One URL contract for activities and sections across the CourseCtrl family.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\navigation;

/**
 * Links of an activity or section (issues #64, #54, dates #7).
 *
 *  - position: the place in the course (name link);
 *  - view:     the activity itself (magnifier);
 *  - settings: the settings form (cog).
 *
 * Every link comes from cm_info / section_info of the viewing user, so the course
 * format (including subsections) decides the target, and a link is empty when the
 * viewer could not use it: no view link for an activity the user cannot open, no
 * settings link without the capability to edit.
 */
final class activity_links {
    /**
     * Links of one activity for the current user.
     *
     * @param \cm_info $cm Course module of the viewer's modinfo.
     * @return array{position: string, view: string, settings: string}
     */
    public static function for_cm(\cm_info $cm): array {
        $position = self::section_position_url($cm->get_section_info());
        $position = $position !== '' ? $position . '#module-' . $cm->id : '';
        $view = ($cm->uservisible && $cm->url) ? $cm->url->out(false) : '';
        $settings = has_capability('moodle/course:manageactivities', $cm->context)
            ? (new \moodle_url('/course/modedit.php', ['update' => $cm->id, 'return' => 1]))->out(false)
            : '';
        return ['position' => $position, 'view' => $view, 'settings' => $settings];
    }

    /**
     * Links of an activity by id; all empty when it does not exist in the course.
     *
     * @param int $courseid Course id.
     * @param int $cmid     Course module id.
     * @return array{position: string, view: string, settings: string}
     */
    public static function for_cmid(int $courseid, int $cmid): array {
        try {
            return self::for_cm(get_fast_modinfo($courseid)->get_cm($cmid));
        } catch (\Throwable $e) {
            return ['position' => '', 'view' => '', 'settings' => ''];
        }
    }

    /**
     * View and settings of an activity under the names of the template activity_link.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id; an unknown one gives empty links.
     * @return array{viewurl: string, settingsurl: string}
     */
    public static function actions(int $courseid, int $cmid): array {
        $links = self::for_cmid($courseid, $cmid);
        return ['viewurl' => $links['view'], 'settingsurl' => $links['settings']];
    }

    /**
     * Positions of all activities of a course, for the links on their names.
     *
     * @param int $courseid Course id.
     * @return string[] Course module id => URL, '' when the viewer cannot reach the section.
     */
    public static function positions(int $courseid): array {
        $modinfo = get_fast_modinfo($courseid);
        $sections = [];
        $positions = [];
        foreach ($modinfo->get_cms() as $cm) {
            $id = (int) $cm->sectionid;
            $sections[$id] ??= self::section_position_url($cm->get_section_info());
            $positions[(int) $cm->id] = $sections[$id] !== '' ? $sections[$id] . '#module-' . $cm->id : '';
        }
        return $positions;
    }

    /**
     * Links of a section for the current user.
     *
     * @param \section_info $section Section.
     * @return array{position: string, settings: string}
     */
    public static function for_section(\section_info $section): array {
        $context = \context_course::instance($section->course);
        $settings = has_capability('moodle/course:update', $context)
            ? (new \moodle_url('/course/editsection.php', ['id' => $section->id, 'sr' => 0]))->out(false)
            : '';
        return ['position' => self::section_position_url($section), 'settings' => $settings];
    }

    /**
     * URL of a section in the course, decided by the course format.
     *
     * @param \section_info $section Section.
     * @return string
     */
    private static function section_position_url(\section_info $section): string {
        $context = \context_course::instance($section->course);
        if (!$section->uservisible && !has_capability('moodle/course:viewhiddensections', $context)) {
            return '';
        }
        // By id: Moodle keeps the course format, so further activities cost no query.
        $url = course_get_url((int) $section->course, $section, ['navigation' => true]);
        return $url ? $url->out(false) : (new \moodle_url('/course/view.php', ['id' => $section->course]))->out(false);
    }
}
