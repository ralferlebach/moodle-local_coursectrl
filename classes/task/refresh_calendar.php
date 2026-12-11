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
 * Adhoc task: retry a failed calendar refresh of a shift or rollback (#53).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\task;

use local_coursectrl\local\calendar\calendar_refresh;

/**
 * Retries one recorded calendar refresh failure. A renewed failure throws, so the task API
 * reschedules the task with its back-off; success marks the batch entry as recovered.
 */
class refresh_calendar extends \core\task\adhoc_task {
    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_refresh_calendar', 'local_coursectrl');
    }

    /**
     * Run the retry.
     *
     * @return void
     */
    public function execute(): void {
        $data = (array) $this->get_custom_data();
        calendar_refresh::retry(
            (int) ($data['batchid'] ?? 0),
            (string) ($data['component'] ?? ''),
            array_map('intval', (array) ($data['cmids'] ?? [])),
            (string) ($data['phase'] ?? 'execute')
        );
    }
}
