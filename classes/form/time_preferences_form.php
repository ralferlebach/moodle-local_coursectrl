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
 * Form for the time preferences of a learner (Learn Tip #9).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\form;

use local_coursectrl\local\learner\time_preferences;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Every field starts with "no statement".
 */
class time_preferences_form extends \moodleform {
    /**
     * Define the fields.
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'courseid', $this->_customdata['courseid']);
        $mform->setType('courseid', PARAM_INT);
        foreach (['weekend' => ['prefer', 'flexible', 'avoid'], 'freedays' => ['avoid', 'flexible', 'prefer']] as $name => $kinds) {
            $options = [];
            foreach ($kinds as $kind) {
                $options[$kind] = get_string('timeprefs_' . $name . '_' . $kind, 'local_coursectrl');
            }
            $mform->addElement('select', $name, get_string('timeprefs_' . $name, 'local_coursectrl'), $options);
            $mform->setDefault($name, time_preferences::FLEXIBLE);
            $mform->addHelpButton($name, 'timeprefs_' . $name, 'local_coursectrl');
        }
        $times = ['' => get_string('timeprefs_notime', 'local_coursectrl')];
        for ($minutes = 0; $minutes < 1440; $minutes += 30) {
            $times[$minutes] = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }
        foreach (['window' => ['from', 'to'], 'quiet' => ['quietfrom', 'quietto']] as $name => [$from, $to]) {
            $elements = [];
            foreach ([$from, $to] as $field) {
                $label = get_string('timeprefs_' . $field, 'local_coursectrl');
                $elements[] = $mform->createElement('select', $field, $label, $times);
            }
            $mform->addGroup($elements, $name, get_string('timeprefs_' . $name, 'local_coursectrl'), ' – ', false);
            $mform->addHelpButton($name, 'timeprefs_' . $name, 'local_coursectrl');
        }
        $this->add_action_buttons(false, get_string('timeprefs_save', 'local_coursectrl'));
    }

    /**
     * A time span needs both ends.
     *
     * @param array $data Data.
     * @param array $files Files.
     * @return array
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        foreach (['window' => ['from', 'to'], 'quiet' => ['quietfrom', 'quietto']] as $name => [$from, $to]) {
            if (($data[$from] === '') !== ($data[$to] === '')) {
                $errors[$name] = get_string('timeprefs_error_both', 'local_coursectrl');
            }
        }
        if (empty($errors['window']) && $data['from'] !== '' && (int) $data['from'] >= (int) $data['to']) {
            $errors['window'] = get_string('timeprefs_error_order', 'local_coursectrl');
        }
        if (empty($errors['quiet']) && $data['quietfrom'] !== '' && $data['quietfrom'] === $data['quietto']) {
            $errors['quiet'] = get_string('timeprefs_error_order', 'local_coursectrl');
        }
        return $errors;
    }
}
