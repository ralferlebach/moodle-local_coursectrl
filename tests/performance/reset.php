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
 * Controlled reset of the disposable write course of the k6 baseline (Local #52): undo every
 * executed batch, newest first, then compare every date with the seed rule. Exit 1 when a date
 * differs.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');

global $CFG, $DB;
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['course' => 0, 'base' => '1893456000'], []);
$courseid = (int) $options['course'];
$base = (int) $options['base'];
$admin = get_admin();
\core\session\manager::set_user($admin);

$manager = new \local_coursectrl\manager\rollback_manager();
$undone = 0;
foreach ($DB->get_records('local_coursectrl_batch', ['courseid' => $courseid, 'status' => 'executed'], 'id DESC') as $batch) {
    $result = $manager->rollback_batch($courseid, (int) $batch->id, (int) $admin->id);
    $undone += !empty($result['success']) ? 1 : 0;
}
$differs = 0;
$cms = $DB->get_records_sql("SELECT cm.id, cm.instance, m.name AS modname FROM {course_modules} cm
                               JOIN {modules} m ON m.id = cm.module WHERE cm.course = ? ORDER BY cm.id", [$courseid]);
$i = 0;
foreach ($cms as $cm) {
    $expected = $base + $i * DAYSECS;
    if ($cm->modname === 'assign') {
        $differs += (int) $DB->get_field('assign', 'duedate', ['id' => $cm->instance]) !== $expected ? 1 : 0;
    } else if ($cm->modname === 'quiz') {
        $differs += (int) $DB->get_field('quiz', 'timeclose', ['id' => $cm->instance]) !== $expected ? 1 : 0;
    }
    $i++;
}
echo "undone=$undone differing_dates=$differs\n";
exit($differs === 0 ? 0 : 1);
