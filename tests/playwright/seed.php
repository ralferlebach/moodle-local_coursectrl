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
 * for the deep analysis), plus a teacher and a student. A second course holds two assignments due
 * on 28.03.2026 09:00 Europe/Berlin, the day before the clock change, for the shift-mode story
 * (Local #44); its teacher uses that time zone. Prints shell "export" lines.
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

// Local #44: two assignments due the day before the spring clock change, for a teacher in Europe/Berlin.
$shiftcourse = $gen->create_course(['fullname' => 'Clock change ' . $suffix, 'shortname' => 'CCPWS' . $suffix]);
$shiftteacher = $gen->create_user(['username' => 'ccshift' . $suffix, 'password' => $password, 'firstname' => 'Bea',
    'lastname' => 'Berlin', 'timezone' => 'Europe/Berlin']);
// Course manager: the story also undoes its shift, which needs local/coursectrl:rollback.
$gen->enrol_user($shiftteacher->id, $shiftcourse->id, 'manager');
$springdue = (new DateTimeImmutable('2026-03-28 09:00', new DateTimeZone('Europe/Berlin')))->getTimestamp();
foreach (['Spring calendar', 'Spring elapsed'] as $name) {
    $gen->create_module('assign', ['course' => $shiftcourse->id, 'name' => $name, 'allowsubmissionsfromdate' => 0,
        'duedate' => $springdue, 'cutoffdate' => 0, 'gradingduedate' => 0]);
}
set_user_preference('drawer-open-block', 1, $shiftteacher);

// Local #39: a German language for the DE/EN story. Without a German language pack only this
// minimal one is created (core strings then fall back to English; the plugin's own strings are
// German), and the distinct EN/DE strings of the plugin are written for the story to compare.
$langdir = $CFG->dataroot . '/lang/de';
if (!file_exists($CFG->dirroot . '/lang/de/langconfig.php') && !file_exists($langdir . '/langconfig.php')) {
    check_dir_exists($langdir);
    file_put_contents($langdir . '/langconfig.php', "<?php\n\$string['thislanguage'] = 'Deutsch';\n"
        . "\$string['thislanguageint'] = 'German';\n\$string['parentlanguage'] = '';\n");
    get_string_manager()->reset_caches();
}
$pairs = [];
$en = get_string_manager()->load_component_strings('local_coursectrl', 'en', true, true);
$de = get_string_manager()->load_component_strings('local_coursectrl', 'de', true, true);
foreach ($en as $key => $english) {
    $german = $de[$key] ?? null;
    if (
        $german === null || $german === $english || strpos($english, '{$a') !== false || strpos($german, '{$a') !== false
            || core_text::strlen($english) < 12 || core_text::strlen($german) < 12
    ) {
        continue;
    }
    $pairs[] = ['key' => $key, 'en' => $english, 'de' => $german];
}
$pairsfile = make_temp_directory('local_coursectrl') . '/langpairs.json';
file_put_contents($pairsfile, json_encode($pairs));

// Stable screens: no user tours over the page, and the block drawer open for the teacher.
$DB->set_field('tool_usertours_tours', 'enabled', 0);
set_user_preference('drawer-open-block', 1, $teacher);
cache_helper::purge_by_definition('tool_usertours', 'tourdata');

// Assistants may look at everything and edit nothing (a role of the site: the capability is not a
// default of non-editing teachers); themes are chosen by address.
$viewer = $gen->create_role(['shortname' => 'ccviewer' . $suffix, 'archetype' => 'teacher']);
assign_capability('local/coursectrl:view', CAP_ALLOW, $viewer, context_system::instance()->id);
$assistant = $gen->create_user(['username' => 'ccassistant' . $suffix, 'password' => $password, 'firstname' => 'Alex',
    'lastname' => 'Assistant']);
$gen->enrol_user($assistant->id, $course->id, 'ccviewer' . $suffix);
$gen->enrol_user($assistant->id, $shiftcourse->id, 'ccviewer' . $suffix);
set_config('allowthemechangeonurl', 1);

$themes = core_component::get_plugin_list('theme');
$exports = [
    // Classic is part of Moodle up to 5.2.
    'COURSECTRL_THEMES' => implode(',', array_intersect(['boost', 'classic'], array_keys($themes))),
    'COURSECTRL_ASSISTANT' => $assistant->username,
    'COURSECTRL_BASE_URL' => $CFG->wwwroot,
    'COURSECTRL_COURSEID' => (string) $course->id,
    'COURSECTRL_COURSENAME' => $course->fullname,
    'COURSECTRL_EMPTYCOURSEID' => (string) $emptycourse->id,
    'COURSECTRL_TEACHER' => $teacher->username,
    'COURSECTRL_STUDENT' => $student->username,
    'COURSECTRL_SHIFTCOURSEID' => (string) $shiftcourse->id,
    'COURSECTRL_SHIFTTEACHER' => $shiftteacher->username,
    'COURSECTRL_PASSWORD' => $password,
    'COURSECTRL_LANGPAIRS' => $pairsfile,
];
foreach ($exports as $name => $value) {
    echo 'export ' . $name . "='" . str_replace("'", "'\\''", $value) . "'\n";
}
