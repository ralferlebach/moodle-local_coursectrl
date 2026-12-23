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
 * English strings for coursectrlcal_manual.
 *
 * @package    coursectrlcal_manual
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname']       = 'Course Control Hub: Manual Free Days';
$string['privacy:metadata'] = 'The manual calendar adapter stores no personal data. Entered dates are plugin configuration.';
$string['setting_enabled']       = 'Enable manual free-day provider';
$string['setting_entries']       = 'Free day entries';
$string['setting_entries_desc']  = 'One per line: YYYY-MM-DD,Name,category or YYYY-MM-DD/YYYY-MM-DD,Name,category. Categories: public_holiday, school_holiday, lecture_free, exam_period, institution_closed, teaching_day, custom. Lines starting with # are comments.';
