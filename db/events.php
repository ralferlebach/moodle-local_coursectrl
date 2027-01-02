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
 * Event observers of local_coursectrl.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$observers = [];
// Modules refresh their calendar events after every change of a date, including overrides.
foreach (
    [
        '\core\event\course_module_updated',
        '\core\event\course_module_deleted',
        '\core\event\calendar_event_created',
        '\core\event\calendar_event_updated',
        '\core\event\calendar_event_deleted',
    ] as $eventname
) {
    $observers[] = ['eventname' => $eventname, 'callback' => '\local_coursectrl\observer::dates_changed'];
}
$observers[] = ['eventname' => '\core\event\user_enrolment_deleted', 'callback' => '\local_coursectrl\observer::unenrolled'];
$observers[] = ['eventname' => '\core\event\course_deleted', 'callback' => '\local_coursectrl\observer::course_deleted'];
