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
 * Simulation entry point for local_coursectrl.
 *
 * Renders the learner-journey simulation page.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Compatibility redirect: simulation.php → checks.php?tab=simulation.
 *
 * The simulation view has been moved into the unified checks page.
 * This file ensures that any external links (e.g. from simulation overlay
 * in the dependency graph) continue to work.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);

$resolved = \local_coursectrl\local\page\course_context_resolver::resolve($courseid);
if (!$resolved) {
    throw new \moodle_exception('error_no_course', 'local_coursectrl');
}
$course   = $resolved['course'];
$context  = $resolved['context'];
require_login($course);
require_capability('local/coursectrl:simulate', $context);

// Forward the raw query unchanged (except courseid and tab): checks.php converts an old-style
// scenario (run=1, sim_*, completions[], groupids[]) into a stored, validated scenario and
// redirects to its token. Re-encoding the query here would hide repeated keys from its
// duplicate check.
$pairs = array_filter(
    explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')),
    fn(string $pair) => $pair !== '' && !in_array(urldecode(explode('=', $pair, 2)[0]), ['courseid', 'tab'], true)
);
$target = new moodle_url('/local/coursectrl/checks.php', ['courseid' => $courseid, 'tab' => 'simulation']);
redirect($target->out(false) . (empty($pairs) ? '' : '&' . implode('&', $pairs)));
