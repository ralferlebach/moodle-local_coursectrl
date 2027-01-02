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
 * German strings for coursectrlcal_manual.
 *
 * @package    coursectrlcal_manual
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname']       = 'Kursablauf-Zentrale: Manuelle Feiertage';
$string['privacy:metadata'] = 'Der manuelle Kalender-Adapter speichert keine personenbezogenen Daten.';
$string['setting_enabled']       = 'Manuelle Feiertags-Eingabe aktivieren';
$string['setting_entries']       = 'Feiertags-Einträge';
$string['setting_entries_desc']  = 'Einen Eintrag pro Zeile: JJJJ-MM-TT,Bezeichnung,Kategorie oder JJJJ-MM-TT/JJJJ-MM-TT,Bezeichnung,Kategorie. Kategorien: public_holiday, school_holiday, lecture_free, exam_period, institution_closed, teaching_day, custom. Zeilen mit # werden ignoriert.';
