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
 * Page "My study times and reminders" of a learner (Learn Tip #9, #10).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\output;

use local_coursectrl\local\learner\time_preferences;
use local_coursectrl\local\reminder\calendar_feed;
use local_coursectrl\local\reminder\learner_deadlines;
use local_coursectrl\local\reminder\reminders;
use renderable;
use renderer_base;
use templatable;

/**
 * Shows only the learner's own settings.
 */
class learner_page implements renderable, templatable {
    /** @var int Course. */
    private int $courseid;

    /** @var int Learner. */
    private int $userid;

    /** @var int Time base. */
    private int $now;

    /** @var string|null Address of a new feed, shown once. */
    private ?string $newfeed;

    /** @var string Rendered preferences form. */
    private string $form;

    /**
     * Constructor.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param string $form Rendered preferences form.
     * @param string|null $token Secret of a feed that was just created.
     * @param int|null $now Time base.
     */
    public function __construct(int $courseid, int $userid, string $form, ?string $token = null, ?int $now = null) {
        $this->courseid = $courseid;
        $this->userid = $userid;
        $this->form = $form;
        $this->now = $now ?? time();
        $this->newfeed = $token !== null
            ? (new \moodle_url('/local/coursectrl/feed.php', ['token' => $token]))->out(false) : null;
    }

    /**
     * Template context.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $datetime = get_string('strftimedaydatetime', 'core_langconfig');
        $date = get_string('strftimedaydate', 'core_langconfig');
        $deadlines = new learner_deadlines();
        $service = new reminders($deadlines);
        $reminders = [];
        $set = [];
        foreach ($service->get_for_user($this->userid, $this->now) as $record) {
            if ($record->name === '') {
                continue;
            }
            $set[(int) $record->cmid] = true;
            $reminders[] = [
                'cmid' => (int) $record->cmid,
                'name' => $record->name,
                'course' => $record->course,
                'url' => $record->url,
                'deadline' => userdate((int) $record->deadline, $datetime),
                'state' => get_string('reminder_state_' . $record->status, 'local_coursectrl', userdate(
                    (int) ($record->status === reminders::SENT ? $record->timesent : $record->timeplanned),
                    $datetime
                )),
            ];
        }
        $possible = [];
        foreach ($deadlines->get($this->courseid, $this->userid, $this->now) as $cmid => $deadline) {
            if ($deadline['deadline'] !== null && !$deadline['done'] && !isset($set[$cmid])) {
                $possible[$cmid] = ['cmid' => $cmid, 'time' => $deadline['deadline'],
                    'label' => get_string('reminder_option', 'local_coursectrl', (object) ['name' => $deadline['name'],
                        'date' => userdate($deadline['deadline'], $datetime)])];
            }
        }
        usort($possible, fn ($a, $b) => $a['time'] <=> $b['time'] ?: $a['cmid'] <=> $b['cmid']);
        $leads = array_map(fn ($seconds) => ['hours' => intdiv($seconds, HOURSECS),
            'label' => get_string('reminder_lead', 'local_coursectrl', format_time($seconds))], reminders::get_leads());
        $feeds = [];
        foreach (calendar_feed::get_for_user($this->userid, $this->now) as $feed) {
            $feeds[] = [
                'id' => (int) $feed->id,
                'scope' => (int) $feed->courseid > 0
                    ? format_string(
                        get_course((int) $feed->courseid)->shortname,
                        true,
                        ['context' => \context_course::instance((int) $feed->courseid), 'escape' => false]
                    )
                    : get_string('feed_scope_all', 'local_coursectrl'),
                'selection' => get_string('feed_selection_' . $feed->selection, 'local_coursectrl'),
                'expires' => userdate((int) $feed->timeexpires, $date),
                'used' => (int) $feed->timeused > 0 ? userdate((int) $feed->timeused, $date)
                    : get_string('feed_unused', 'local_coursectrl'),
            ];
        }
        $exceptions = [];
        foreach (time_preferences::load($this->userid)->exceptions as $day => $kind) {
            // Noon avoids a shift to the neighbouring day in any time zone of the server.
            $noon = (new \DateTimeImmutable($day . ' 12:00', \core_date::get_user_timezone_object()))->getTimestamp();
            $exceptions[] = ['date' => $day, 'label' => userdate($noon, $date),
                'kind' => get_string('timeprefs_exception_' . $kind, 'local_coursectrl')];
        }
        return [
            'courseid' => $this->courseid,
            'courseurl' => (new \moodle_url('/course/view.php', ['id' => $this->courseid]))->out(false),
            'actionurl' => (new \moodle_url('/local/coursectrl/mylearning.php'))->out(false),
            'sesskey' => sesskey(),
            'form' => $this->form,
            'exceptions' => $exceptions,
            'hasexceptions' => (bool) $exceptions,
            'reminders' => $reminders,
            'hasreminders' => (bool) $reminders,
            'possible' => $possible,
            'haspossible' => (bool) $possible,
            'leads' => $leads,
            'maxhours' => intdiv(reminders::MAX_LEAD, HOURSECS),
            'feeds' => $feeds,
            'hasfeeds' => (bool) $feeds,
            'newfeed' => $this->newfeed,
            'feeddays' => intdiv(calendar_feed::LIFETIME, DAYSECS),
            'downloadall' => $this->download('all'),
            'downloadreminders' => $this->download('reminders'),
            'notificationurl' => (new \moodle_url('/message/notificationpreferences.php'))->out(false),
        ];
    }

    /**
     * Address of the .ics file.
     *
     * @param string $selection all or reminders.
     * @return string
     */
    private function download(string $selection): string {
        return (new \moodle_url(
            '/local/coursectrl/mylearning.php',
            ['courseid' => $this->courseid, 'download' => $selection]
        ))->out(false);
    }
}
