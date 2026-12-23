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
 * Course Control Hub dashboard entry point.
 *
 * @package    local_coursectrl
 * @copyright  2026 Course Control Hub Contributors
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_coursectrl\local\navigation\navigation_builder;

// Globals set up by config.php, declared for static analysis.
global $OUTPUT, $PAGE;

$courseid = optional_param('courseid', 0, PARAM_INT);

$resolved = \local_coursectrl\local\page\course_context_resolver::resolve($courseid);
if (!$resolved) {
    \local_coursectrl\local\page\course_context_resolver::render_invalid_course_page();
}
$course  = $resolved['course'];
$context = $resolved['context'];
require_login($course);   // Enforces enrolment check for course-scoped pages.
require_capability('local/coursectrl:view', $context);

$PAGE->set_course($course);
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/local/coursectrl/index.php', ['courseid' => $courseid]));
$PAGE->set_title(format_string($course->fullname) . ' - ' . get_string('pluginname', 'local_coursectrl'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->set_pagetype('course-view-' . $course->format);
// The page type belongs to the course so that its blocks appear; the styles of the plugin need their own scope.
$PAGE->add_body_class('path-local-coursectrl');

$service = new \local_coursectrl\local\inventory\inventory_service();
$snapshot = $service->build_for_course((int) $courseid);

$renderable = new \local_coursectrl\output\dashboard_page($snapshot);
/** @var \local_coursectrl\output\renderer $renderer */
$renderer = $PAGE->get_renderer('local_coursectrl');

echo $OUTPUT->header();

$navbar = navigation_builder::make($courseid, navigation_builder::KEY_DASHBOARD);

echo $OUTPUT->render($navbar);

echo $renderer->render_dashboard_page($renderable);
echo $OUTPUT->footer();
