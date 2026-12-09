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
 * CLI seed for the local_coursectrl Playwright user stories.
 *
 * Creates a course with a graded assignment (pass grade 50 %, completion requires a pass), a
 * page with manual completion, an untracked page and an activity restricted to it (a blockage
 * for the deep analysis), plus a teacher and a student. Prints shell "export" lines.
 *
 * Disposable test sites only.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
// Moodle 5.1+ keeps plugins below public/, where public/config.php is the entry point.
require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/gradelib.php');

// The output is sourced by a shell: no debugging output, and no welcome emails to fake addresses.
$CFG->debug = 0;
$CFG->debugdisplay = 0;
$CFG->debugdeveloper = false;
$CFG->noemailever = true;

$gen = new testing_data_generator();
$suffix = substr(md5(uniqid('', true)), 0, 6);
$course = $gen->create_course(['fullname' => 'Learning journey ' . $suffix, 'shortname' => 'CCPW' . $suffix,
    'enablecompletion' => 1, 'numsections' => 3]);
$password = 'Test-' . $suffix . '!1';
$teacher = $gen->create_user(['username' => 'ccteacher' . $suffix, 'password' => $password, 'firstname' => 'Tina',
    'lastname' => 'Teacher']);
$student = $gen->create_user(['username' => 'ccstudent' . $suffix, 'password' => $password, 'firstname' => 'Sam',
    'lastname' => 'Student']);
$gen->enrol_user($teacher->id, $course->id, 'editingteacher');
$gen->enrol_user($student->id, $course->id, 'student');

$assign = $gen->create_module('assign', ['course' => $course->id, 'name' => 'Graded Task', 'grade' => 100,
    'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionusegrade' => 1, 'section' => 1]);
$DB->set_field('grade_items', 'gradepass', 50, ['itemmodule' => 'assign', 'iteminstance' => $assign->id]);
$DB->set_field('course_modules', 'completionpassgrade', 1, ['id' => $assign->cmid]);
$gen->create_module('page', ['course' => $course->id, 'name' => 'Read Page', 'completion' => COMPLETION_TRACKING_MANUAL,
    'section' => 1]);
$untracked = $gen->create_module('page', ['course' => $course->id, 'name' => 'Untracked Page', 'completion' => 0,
    'section' => 2]);
$gen->create_module('page', ['course' => $course->id, 'name' => 'Blocked Page', 'completion' => COMPLETION_TRACKING_MANUAL,
    'section' => 2, 'availability' => json_encode(['op' => '&', 'showc' => [true],
        'c' => [['type' => 'completion', 'cm' => (int) $untracked->cmid, 'e' => 1]]])]);
$gen->create_module('page', ['course' => $course->id, 'name' => 'Opens Later', 'completion' => COMPLETION_TRACKING_MANUAL,
    'section' => 3, 'availability' => json_encode(['op' => '&', 'showc' => [true],
        'c' => [['type' => 'date', 'd' => '>=', 't' => time() + 30 * DAYSECS]]])]);
rebuild_course_cache((int) $course->id, true);

// A course without any dates in its texts (Local #74: no second scan when opened twice).
$emptycourse = $gen->create_course(['fullname' => 'Quiet course ' . $suffix, 'shortname' => 'CCPWE' . $suffix,
    'summary' => '<p>No dates here.</p>']);
$gen->enrol_user($teacher->id, $emptycourse->id, 'editingteacher');

// Stable screens: no user tours over the page, and the block drawer open for the teacher.
$DB->set_field('tool_usertours_tours', 'enabled', 0);
set_user_preference('drawer-open-block', 1, $teacher);
cache_helper::purge_by_definition('tool_usertours', 'tourdata');

$exports = [
    'COURSECTRL_BASE_URL' => $CFG->wwwroot,
    'COURSECTRL_COURSEID' => (string) $course->id,
    'COURSECTRL_COURSENAME' => $course->fullname,
    'COURSECTRL_EMPTYCOURSEID' => (string) $emptycourse->id,
    'COURSECTRL_TEACHER' => $teacher->username,
    'COURSECTRL_STUDENT' => $student->username,
    'COURSECTRL_PASSWORD' => $password,
];
foreach ($exports as $name => $value) {
    echo 'export ' . $name . "='" . str_replace("'", "'\\''", $value) . "'\n";
}
