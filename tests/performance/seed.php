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
 * CLI seed for the k6 baseline (Local #52): deterministic courses of three sizes and a disposable
 * course for writes. Prints shell "export" lines. Disposable test sites only.
 *
 * Every activity set is built from the same rule (index i: page/assign/quiz by i mod 3, a due or
 * close date i days after the base, every fifth activity restricted to completion of the previous
 * one), so two runs with the same sizes produce the same structure.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');

global $CFG, $DB;
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['sizes' => '20,100,300', 'base' => '1893456000'], []);
$CFG->debug = 0;
$CFG->debugdisplay = 0;
$CFG->noemailever = true;

$gen = new testing_data_generator();
$suffix = substr(md5(uniqid('', true)), 0, 6);
$password = 'Perf-' . $suffix . '!1';
$teacher = $gen->create_user(['username' => 'ccperf' . $suffix, 'password' => $password, 'firstname' => 'Pia',
    'lastname' => 'Perf']);
$student = $gen->create_user(['username' => 'ccperfs' . $suffix, 'password' => $password, 'firstname' => 'Sven',
    'lastname' => 'Student']);
$base = (int) $options['base'];

/**
 * Build one course with $count activities by the deterministic rule.
 *
 * @param testing_data_generator $gen Generator.
 * @param string $name Course name.
 * @param int $count Activities.
 * @param int $base Base timestamp.
 * @param array $users Users to enrol: [userid => role].
 * @return array [course, cmids]
 */
function local_coursectrl_perf_course(testing_data_generator $gen, string $name, int $count, int $base, array $users): array {
    $course = $gen->create_course(['fullname' => $name, 'shortname' => $name, 'enablecompletion' => 1,
        'numsections' => max(1, intdiv($count, 10))]);
    foreach ($users as $userid => $role) {
        $gen->enrol_user($userid, $course->id, $role);
    }
    $cmids = [];
    for ($i = 0; $i < $count; $i++) {
        $record = ['course' => $course->id, 'name' => 'A' . $i, 'section' => intdiv($i, 10) % max(1, intdiv($count, 10)) + 1,
            'completion' => COMPLETION_TRACKING_MANUAL];
        if ($i % 5 === 4 && $cmids) {
            $record['availability'] = json_encode(['op' => '&', 'showc' => [true],
                'c' => [['type' => 'completion', 'cm' => end($cmids), 'e' => 1]]]);
        }
        $date = $base + $i * DAYSECS;
        if ($i % 3 === 0) {
            $cm = $gen->create_module('page', $record);
        } else if ($i % 3 === 1) {
            $cm = $gen->create_module('assign', $record + ['duedate' => $date, 'allowsubmissionsfromdate' => 0,
                'cutoffdate' => 0, 'gradingduedate' => 0]);
        } else {
            $cm = $gen->create_module('quiz', $record + ['timeopen' => 0, 'timeclose' => $date]);
        }
        $cmids[] = (int) $cm->cmid;
    }
    rebuild_course_cache((int) $course->id, true);
    return [$course, $cmids];
}

$users = [(int) $teacher->id => 'editingteacher', (int) $student->id => 'student'];
$courses = [];
foreach (array_map('intval', explode(',', $options['sizes'])) as $size) {
    [$course] = local_coursectrl_perf_course($gen, "CCPERF{$size}-{$suffix}", $size, $base, $users);
    $courses[(string) $size] = (int) $course->id;
}
// Writes and undos only here: a disposable course, reset by the undo of each shift.
// The teacher is a course manager there: undoing a batch needs local/coursectrl:rollback.
[$writecourse, $writecmids] = local_coursectrl_perf_course(
    $gen,
    "CCPERFW-{$suffix}",
    20,
    $base,
    [(int) $teacher->id => 'manager', (int) $student->id => 'student']
);

$exports = [
    'COURSECTRL_BASE_URL' => $CFG->wwwroot,
    'COURSECTRL_PERF_COURSES' => json_encode($courses),
    'COURSECTRL_PERF_WRITECOURSE' => (string) $writecourse->id,
    'COURSECTRL_PERF_WRITECMIDS' => implode(',', $writecmids),
    'COURSECTRL_PERF_TEACHER' => $teacher->username,
    'COURSECTRL_PERF_STUDENT' => $student->username,
    'COURSECTRL_PERF_PASSWORD' => $password,
];
foreach ($exports as $key => $value) {
    echo 'export ' . $key . "='" . str_replace("'", "'\\''", $value) . "'\n";
}
