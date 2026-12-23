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
 * Scheduled task: send due reminders (issue #60).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\task;

use local_coursectrl\local\reminder\calendar_feed;
use local_coursectrl\local\reminder\reminders;

/**
 * Sends reminders learners asked for and removes what is no longer needed.
 */
class send_reminders extends \core\task\scheduled_task {
    /**
     * Name of the task.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_send_reminders', 'local_coursectrl');
    }

    /**
     * Run.
     */
    public function execute(): void {
        $now = time();
        $numbers = (new reminders())->process($now);
        mtrace(sprintf('  reminders: %d checked, %d sent, %d failed', ...array_values($numbers)));
        reminders::purge($now - 30 * DAYSECS);
        calendar_feed::purge($now);
    }
}
