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

namespace local_coursectrl\local\inventory;

/**
 * Names of sections as plain text.
 *
 * Moodle returns the name escaped for HTML. The templates of this plugin escape everything they show,
 * so an escaped name would appear with visible entities ("Week 1 &amp; 2").
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class section_names {
    /**
     * Name of a section as its course format gives it, without HTML entities. Escape it for display.
     *
     * @param \stdClass|int $course Course or its id.
     * @param \section_info $section Section.
     * @return string
     */
    public static function plain($course, \section_info $section): string {
        return html_entity_decode((string) get_section_name($course, $section), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
