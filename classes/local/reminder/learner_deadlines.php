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
 * Deadlines of a learner for reminders and calendar feeds (issue #60).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\reminder;

use local_coursectrl\local\learner\learner_service;

/**
 * Only what the learner sees in the course: name, date and link of visible activities. No grades,
 * results, groups or diagnoses are part of the result, so none can reach a feed or a message.
 */
class learner_deadlines {
    /** @var array[] Results of this request, by user and course. */
    private array $cache = [];

    /**
     * Whether the learner may use the learner functions of a course (enrolled, active, permitted).
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @return bool
     */
    public function has_access(int $courseid, int $userid): bool {
        global $DB;
        $user = \core_user::get_user($userid);
        $course = $DB->get_record('course', ['id' => $courseid]);
        return $user && $course && !$user->deleted && !$user->suspended && $user->confirmed
            && $user->auth !== 'nologin'
            && can_access_course($course, $user, '', true)
            && has_capability('local/coursectrl:viewownrecommendations', \context_course::instance($courseid), $user);
    }

    /**
     * Next deadline of every visible activity.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int $now Time base.
     * @return array[] cmid => name, course (short name), deadline (int|null), done (bool), url.
     */
    public function get(int $courseid, int $userid, int $now): array {
        $key = $userid . '/' . $courseid;
        if (!isset($this->cache[$key])) {
            $this->cache[$key] = $this->has_access($courseid, $userid)
                ? (new learner_service())->get_deadlines($courseid, $userid, $now) : [];
        }
        return $this->cache[$key];
    }

    /**
     * Courses with deadlines the learner may see.
     *
     * @param int $userid Learner.
     * @return int[]
     */
    public function get_courseids(int $userid): array {
        return array_values(array_filter(
            array_map('intval', array_keys(enrol_get_users_courses($userid, true, 'id'))),
            fn ($courseid) => $this->has_access($courseid, $userid)
        ));
    }
}
