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
 * Shared fixture for manager tests: one course with an assign, a quiz and a feedback.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\tests;

/**
 * Creates the mixed course used by the preview and batch manager tests.
 *
 * The using test class defines BASE_TIME and ONE_DAY.
 */
trait mixed_course_trait {
    /**
     * Create a course with one assign, one quiz and one feedback instance, all dated.
     *
     * @return array courseid, *_cmid and *_iid for assign, quiz and feedback.
     */
    protected function create_mixed_course(): array {
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course'   => $course->id,
            'name'     => 'A1',
            'duedate'  => self::BASE_TIME,
        ]);
        $window = ['course' => $course->id, 'timeopen' => self::BASE_TIME, 'timeclose' => self::BASE_TIME + self::ONE_DAY];
        $quiz = $this->getDataGenerator()->create_module('quiz', $window + ['name' => 'Q1']);
        $feedback = $this->getDataGenerator()->create_module('feedback', $window + ['name' => 'F1']);
        return [
            'courseid'      => (int)$course->id,
            'assign_cmid'   => (int)$assign->cmid,
            'quiz_cmid'     => (int)$quiz->cmid,
            'feedback_cmid' => (int)$feedback->cmid,
            'assign_iid'    => (int)$assign->id,
            'quiz_iid'      => (int)$quiz->id,
            'feedback_iid'  => (int)$feedback->id,
        ];
    }
}
