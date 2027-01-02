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
 * DB reads, DB writes, time and peak RAM of the web services per course size and role (Local #52).
 *
 * Moodle's performance footer exists on pages only, so k6 cannot read these numbers from an AJAX
 * answer. The probe runs the same external functions with the same arguments in one PHP process
 * and prints one CSV line per call. "cold" = first call after purging all caches, "warm" = second.
 *
 * Usage: php probe.php --courses='{"20":5}' --teacher=<username> --student=<username>
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
require(__DIR__ . '/../../../../config.php');

global $CFG, $DB, $PAGE;
require_once($CFG->libdir . '/clilib.php');

[$options] = cli_get_params(['courses' => '{}', 'teacher' => '', 'student' => ''], []);
$courses = json_decode($options['courses'], true) ?: [];

$calls = [
    ['teacher', 'local_coursectrl_get_inventory', [], fn (array $data) => count($data['cms'])],
    ['teacher', 'local_coursectrl_preview_bulk_action',
        ['action' => 'shift_dates', 'payloadjson' => json_encode(['delta' => DAYSECS]), 'cmids' => []],
        fn (array $data) => $data['summary']['total']],
    ['student', 'local_coursectrl_get_my_recommendations', [], fn (array $data) => $data['counts']['total']],
];
echo "size,role,service,cache,db_reads,db_writes,ms,ram_peak_mb,activities\n";
$failed = 0;
foreach ($courses as $size => $courseid) {
    foreach ($calls as [$role, $service, $arguments, $activities]) {
        purge_all_caches();
        foreach (['cold', 'warm'] as $cache) {
            // A new request: no static caches of the previous call.
            get_fast_modinfo(0, 0, true);
            \core\session\manager::set_user($DB->get_record('user', ['username' => $options[$role]], '*', MUST_EXIST));
            $PAGE = new moodle_page();
            memory_reset_peak_usage();
            [$reads, $writes, $start] = [$DB->perf_get_reads(), $DB->perf_get_writes(), microtime(true)];
            // As external_api::call_external_function(), which refuses to run without a browser session.
            $info = \core_external\external_api::external_function_info($service);
            $data = \core_external\external_api::clean_returnvalue(
                $info->returns_desc,
                call_user_func_array([$info->classname, $info->methodname], array_values(['courseid' => $courseid] + $arguments))
            );
            $row = [$size, $role, $service, $cache, $DB->perf_get_reads() - $reads, $DB->perf_get_writes() - $writes,
                round((microtime(true) - $start) * 1000), round(memory_get_peak_usage() / 1048576, 1)];
            $found = $activities($data);
            $failed += $found === (int) $size ? 0 : 1;
            echo implode(',', $row) . ',' . $found . "\n";
        }
    }
}
exit($failed === 0 ? 0 : 1);
