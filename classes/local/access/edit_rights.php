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

namespace local_coursectrl\local\access;

/**
 * Whether Moodle itself lets a user change an object.
 *
 * The capabilities of this plugin open its tools in a course. They never replace the permission of
 * core for the object that is changed: what a user may not edit in Moodle stays unchanged here as
 * well. Core also denies every change in a frozen context this way.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class edit_rights {
    /** @var string Code of refused and skipped objects. */
    public const CODE = 'no_permission';
    /** @var string Dates, settings and texts of an activity. */
    public const SETTINGS = 'moodle/course:manageactivities';
    /** @var string Showing and hiding an activity. */
    public const VISIBILITY = 'moodle/course:activityvisibility';
    /** @var array<string, string[]> Permissions for the texts of a course, all of them needed. */
    private const COURSE_TEXTS = [
        'summary' => ['moodle/course:update', 'moodle/course:changesummary'],
        'fullname' => ['moodle/course:update', 'moodle/course:changefullname'],
        'shortname' => ['moodle/course:update', 'moodle/course:changeshortname'],
    ];

    /**
     * Course modules of a course that the user may not change.
     *
     * @param int $courseid Course all modules belong to.
     * @param int[] $cmids Course modules.
     * @param int $userid User.
     * @param string $capability SETTINGS or VISIBILITY.
     * @return int[] Course module ids without permission.
     */
    public static function denied_cms(int $courseid, array $cmids, int $userid, string $capability = self::SETTINGS): array {
        if (!$cmids) {
            return [];
        }
        // One query for the contexts of the whole course instead of one for each module.
        \context_helper::preload_course($courseid);
        return array_values(array_filter(
            array_unique(array_map('intval', $cmids)),
            fn (int $cmid) => !has_capability($capability, \context_module::instance($cmid), $userid)
        ));
    }

    /**
     * Whether the user may change a text.
     *
     * @param int $courseid Course.
     * @param string $entitytype course, section or cm.
     * @param int $entityid Id of the entity; of the course module for cm.
     * @param string $fieldname Field of the entity.
     * @param int $userid User.
     * @return bool
     */
    public static function may_change_text(
        int $courseid,
        string $entitytype,
        int $entityid,
        string $fieldname,
        int $userid
    ): bool {
        if ($entitytype === 'cm') {
            $context = \context_module::instance($entityid, IGNORE_MISSING);
            return $context && has_capability(self::SETTINGS, $context, $userid);
        }
        $needed = $entitytype === 'course' ? self::COURSE_TEXTS[$fieldname] ?? ['moodle/course:update'] : ['moodle/course:update'];
        return has_all_capabilities($needed, \context_course::instance($courseid), $userid);
    }
}
