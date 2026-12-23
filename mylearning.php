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
 * "My study times and reminders": settings of a learner, usable without JavaScript.
 *
 * Also receives the small forms of Learn Tip. Every change needs a POST request with a session key
 * and affects only the logged-in learner.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_coursectrl\form\time_preferences_form;
use local_coursectrl\local\learner\learner_actions;
use local_coursectrl\local\learner\time_preferences;
use local_coursectrl\local\reminder\calendar_feed;
use local_coursectrl\output\learner_page;

require(__DIR__ . '/../../config.php');

global $OUTPUT, $PAGE, $SESSION, $USER;

$courseid = required_param('courseid', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$download = optional_param('download', '', PARAM_ALPHA);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($courseid);
require_capability('local/coursectrl:viewownrecommendations', $context);
$userid = (int) $USER->id;
$url = new moodle_url('/local/coursectrl/mylearning.php', ['courseid' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('learner_title', 'local_coursectrl'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('learner_title', 'local_coursectrl'));

if ($action !== '') {
    require_sesskey();
    if (!data_submitted()) {
        throw new moodle_exception('invalidrequest');
    }
    $actions = new learner_actions($courseid, $userid);
    $hours = optional_param('hours', '', PARAM_ALPHANUM);
    $result = $actions->execute($action, [
        'cmid' => optional_param('cmid', 0, PARAM_INT),
        'value' => optional_param('value', 0, PARAM_INT),
        'hours' => $hours === 'own' ? optional_param('ownhours', 0, PARAM_INT) : (int) $hours,
        'date' => optional_param('date', '', PARAM_RAW_TRIMMED),
        'kind' => optional_param('kind', '', PARAM_ALPHA),
        'selection' => optional_param('selection', '', PARAM_ALPHA),
        'scope' => optional_param('scope', '', PARAM_ALPHA),
    ]);
    if ($actions->get_token() !== null) {
        // The address is shown once, after the redirect, and never becomes part of a page address.
        $SESSION->local_coursectrl_newfeed = $actions->get_token();
    }
    $back = optional_param('returnto', '', PARAM_ALPHA) === 'course'
        ? new moodle_url('/course/view.php', ['id' => $courseid]) : $url;
    redirect(
        $back,
        get_string($result['message'], 'local_coursectrl'),
        null,
        $result['ok'] ? \core\output\notification::NOTIFY_SUCCESS : \core\output\notification::NOTIFY_WARNING
    );
}

if ($download !== '') {
    $selection = $download === 'all' ? calendar_feed::SELECT_ALL : calendar_feed::SELECT_REMINDERS;
    $calendar = (new calendar_feed())->build($userid, $courseid, $selection, time());
    send_file($calendar, 'coursectrl.ics', 0, 0, true, true, 'text/calendar');
}

$preferences = time_preferences::load($userid);
$form = new time_preferences_form($url->out(false), ['courseid' => $courseid]);
$form->set_data(array_map(fn ($value) => $value ?? '', array_diff_key($preferences->to_array(), ['exceptions' => true])));
if ($data = $form->get_data()) {
    time_preferences::from_array((array) $data + ['exceptions' => $preferences->exceptions])
        ->save($userid, (new learner_actions($courseid, $userid))->today());
    redirect(
        $url,
        get_string('learner_done_preferences', 'local_coursectrl'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

$token = $SESSION->local_coursectrl_newfeed ?? null;
unset($SESSION->local_coursectrl_newfeed);
$page = new learner_page($courseid, $userid, $form->render(), $token);
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('learner_title', 'local_coursectrl'));
echo $OUTPUT->render_from_template('local_coursectrl/learner', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
