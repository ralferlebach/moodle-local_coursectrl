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
 * What a change did to the course: comparison before and after a batch (issue #57).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_coursectrl\local\navigation\navigation_builder;
use local_coursectrl\output\impact_page;

require(__DIR__ . '/../../config.php');

global $DB, $OUTPUT, $PAGE;

$courseid = required_param('courseid', PARAM_INT);
$batchid = required_param('batchid', PARAM_INT);
$export = optional_param('export', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/coursectrl:view', $context);
$batch = $DB->get_record('local_coursectrl_batch', ['id' => $batchid, 'courseid' => $courseid], '*', MUST_EXIST);
$page = new impact_page($batch);

if ($export === 'json') {
    send_file(
        json_encode($page->export_data(), JSON_PRETTY_PRINT),
        'coursectrl-impact-' . $batchid . '.json',
        0,
        0,
        true,
        true,
        'application/json'
    );
}

$PAGE->set_url(new moodle_url('/local/coursectrl/impact.php', ['courseid' => $courseid, 'batchid' => $batchid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('impact_title', 'local_coursectrl'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(
    get_string('nav_history', 'local_coursectrl'),
    new moodle_url('/local/coursectrl/history.php', ['courseid' => $courseid])
);
$PAGE->navbar->add(get_string('impact_title', 'local_coursectrl'));

echo $OUTPUT->header();
echo $OUTPUT->render(navigation_builder::make(
    $courseid,
    navigation_builder::KEY_HISTORY,
    new moodle_url('/local/coursectrl/history.php', ['courseid' => $courseid])
));
echo $OUTPUT->heading(get_string('impact_title', 'local_coursectrl'));
echo $OUTPUT->render_from_template('local_coursectrl/impact', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
