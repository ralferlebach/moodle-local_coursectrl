<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Real concurrent rollbacks in separate PHP processes (Local #41, DoD3).
 *
 * Creates a throw-away course with one shifted assignment and its batch, starts N processes that
 * all call rollback_manager::rollback_batch() for the same batch at the same instant (each with
 * its own database connection and the site's lock factory), then checks: exactly one rollback
 * succeeded, every other one was refused without writing, the date is restored once, the batch
 * is rolled back and exactly one batch_rolled_back event was logged. A second round races a
 * rollback against a new batch on the same course. The course is deleted afterwards.
 *
 * Usage (development site, not a production site):
 *   php local/coursectrl/tools/concurrency/rollback_race.php [--processes=6]
 * Exit 0 when every check passed. Development tooling; not part of the release.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('CLI_SCRIPT', true);
$config = __DIR__ . '/../../../../config.php';
if (!is_file($config)) {
    $config = __DIR__ . '/../../../../../config.php';
}
require($config);

// Globals set up by config.php, declared for static analysis.
global $CFG, $DB;
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');

use local_coursectrl\local\shift\entity_state;
use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\registry;
use local_coursectrl\manager\rollback_manager;

[$options] = cli_get_params(['processes' => 6, 'child' => '', 'course' => 0, 'batch' => 0, 'start' => 0.0]);

// Child process: wait for the common start instant, run one operation, print JSON.
if ($options['child'] !== '') {
    \core\session\manager::set_user(get_admin());
    while (microtime(true) < (float) $options['start']) {
        usleep(200);
    }
    $courseid = (int) $options['course'];
    if ($options['child'] === 'rollback') {
        $result = (new rollback_manager())->rollback_batch($courseid, (int) $options['batch'], (int) get_admin()->id);
        echo json_encode(['op' => 'rollback', 'success' => $result['success'], 'error' => $result['error']]);
    } else {
        try {
            $cmid = (int) $options['batch'];
            $id = (new batch_manager())->execute($courseid, 'shift_dates', ['delta' => 3600], [$cmid], (int) get_admin()->id);
            echo json_encode(['op' => 'batch', 'success' => true, 'error' => '', 'batchid' => $id]);
        } catch (\moodle_exception $e) {
            echo json_encode(['op' => 'batch', 'success' => false, 'error' => $e->errorcode]);
        }
    }
    exit(0);
}

/**
 * Start processes that all begin at the same instant and collect their JSON answers.
 *
 * @param array $jobs List of [kind, courseid, batchid-or-cmid].
 * @return array Decoded answers.
 */
function race(array $jobs): array {
    $start = microtime(true) + 2.0;
    $procs = [];
    foreach ($jobs as [$kind, $courseid, $id]) {
        $cmd = [PHP_BINARY, __FILE__, '--child=' . $kind, '--course=' . $courseid, '--batch=' . $id, '--start=' . $start];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $procs[] = [$proc, $pipes];
    }
    $answers = [];
    foreach ($procs as [$proc, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($proc);
        $answer = json_decode(trim($out), true);
        $answers[] = $answer ?? ['op' => '?', 'success' => false, 'error' => 'no answer: ' . trim($out . $err)];
    }
    return $answers;
}

$checks = [];
$check = function (bool $ok, string $what) use (&$checks) {
    $checks[] = $ok;
    echo ($ok ? 'PASS ' : 'FAIL ') . $what . "\n";
};

\core\session\manager::set_user(get_admin());
$category = core_course_category::get_default();
$course = create_course((object) ['fullname' => 'Rollback race ' . time(), 'shortname' => 'race' . time(),
    'category' => $category->id]);
$generator = new testing_data_generator();
$old = mktime(9, 0, 0, 6, 1, 2026);
$assign = $generator->create_module('assign', ['course' => $course->id]);
$cmid = (int) $assign->cmid;
$DB->set_field('course_modules', 'completionexpected', $old + 86400, ['id' => $cmid]);
$batchid = (int) $DB->insert_record('local_coursectrl_batch', (object) ['courseid' => $course->id, 'userid' => get_admin()->id,
    'action' => 'shift_dates', 'payloadjson' => '{}', 'status' => 'executed', 'timecreated' => time(), 'timemodified' => time()]);
$state = ['completionexpected' => $old, 'availability' => ''];
$state[entity_state::AFTER_KEY] = entity_state::read('core_coursemodule', $cmid, new registry());
$DB->insert_record('local_coursectrl_snapshot', (object) ['batchid' => $batchid, 'entitytype' => 'cm', 'entityid' => $cmid,
    'component' => 'core_coursemodule', 'statejson' => json_encode($state), 'timecreated' => time()]);
$events = fn () => $DB->count_records(
    'logstore_standard_log',
    ['eventname' => '\\local_coursectrl\\event\\batch_rolled_back', 'objectid' => $batchid]
);
$eventsbefore = $events();

echo "Round 1: {$options['processes']} concurrent rollbacks of batch $batchid (course {$course->id})\n";
$answers = race(array_fill(0, (int) $options['processes'], ['rollback', (int) $course->id, $batchid]));
foreach ($answers as $answer) {
    echo '  ' . json_encode($answer) . "\n";
}
$successes = count(array_filter($answers, fn ($a) => $a['success']));
$refusals = array_filter($answers, fn ($a) => !$a['success']);
$check($successes === 1, "exactly one rollback succeeded ($successes)");
$check(
    !array_diff(array_unique(array_column($refusals, 'error')), ['course_change_running', 'batch_not_rollbackable']),
    'every other rollback was refused as busy or already rolled back'
);
$check((int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cmid]) === $old, 'date restored to the snapshot');
$check($DB->get_field('local_coursectrl_batch', 'status', ['id' => $batchid]) === 'rolled_back', 'batch is rolled back');
$check($events() - $eventsbefore === 1, 'exactly one batch_rolled_back event (' . ($events() - $eventsbefore) . ')');

// Round 2: a rollback and new batches race on the same course.
$batch2 = (int) $DB->insert_record('local_coursectrl_batch', (object) ['courseid' => $course->id, 'userid' => get_admin()->id,
    'action' => 'shift_dates', 'payloadjson' => '{}', 'status' => 'executed', 'timecreated' => time(), 'timemodified' => time()]);
$DB->set_field('course_modules', 'completionexpected', $old + 7200, ['id' => $cmid]);
$state = ['completionexpected' => $old, 'availability' => ''];
$state[entity_state::AFTER_KEY] = entity_state::read('core_coursemodule', $cmid, new registry());
$DB->insert_record('local_coursectrl_snapshot', (object) ['batchid' => $batch2, 'entitytype' => 'cm', 'entityid' => $cmid,
    'component' => 'core_coursemodule', 'statejson' => json_encode($state), 'timecreated' => time()]);
echo "Round 2: rollback of batch $batch2 against two new batches on the same course\n";
$cid = (int) $course->id;
$answers = race([['rollback', $cid, $batch2], ['batch', $cid, $cmid], ['batch', $cid, $cmid]]);
foreach ($answers as $answer) {
    echo '  ' . json_encode($answer) . "\n";
}
$busy = array_filter($answers, fn ($a) => !$a['success']);
$check(
    !array_diff(array_unique(array_column($busy, 'error')), ['course_change_running', 'changed_since_batch']),
    'refused operations report a running change or a later change, nothing else'
);
$rollback = $answers[0];
$final = (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cmid]);
$status2 = $DB->get_field('local_coursectrl_batch', 'status', ['id' => $batch2]);
$check(
    ($rollback['success'] && $status2 === 'rolled_back') || (!$rollback['success'] && $status2 === 'executed'),
    "batch status matches the rollback outcome ($status2)"
);
echo "  final completionexpected: $final (snapshot $old)\n";

delete_course($course, false);
$failed = count(array_filter($checks, fn ($c) => !$c));
echo $failed ? "$failed check(s) FAILED\n" : "All checks passed.\n";
exit($failed ? 1 : 0);
