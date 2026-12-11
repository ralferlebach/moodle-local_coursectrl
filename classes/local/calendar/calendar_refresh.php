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
 * Calendar side effects of a shift or rollback: refresh, report, retry (#53).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\calendar;

use local_coursectrl\local\contract\activity_adapter;
use local_coursectrl\local\persistent\batch;
use local_coursectrl\task\refresh_calendar;

/**
 * Refreshes core calendar events after committed date writes and never hides a failure.
 *
 * The date writes are committed before the calendar is refreshed, so a refresh failure does
 * not make the batch fail: the dates are right, only their calendar events are stale. Each
 * failure is therefore recorded on the batch (sideeffectsjson), shown in the result and the
 * history, and handed to an adhoc task that retries with Moodle's back-off until it succeeds.
 * The task marks the entry as recovered.
 */
final class calendar_refresh {
    /** @var string Pseudo component for core "expect completion on" events. */
    public const COMPLETION = 'core_completion';

    /** @var string Entry state: refresh failed, retry task queued. */
    public const STATE_PENDING = 'retry_queued';

    /** @var string Entry state: a later retry succeeded. */
    public const STATE_RECOVERED = 'recovered';

    /**
     * Refresh module events per adapter and completion events per course module.
     *
     * @param array $byadapter Map component => ['adapter' => activity_adapter, 'cmids' => int[]].
     * @param int[] $completioncmids Course modules whose completionexpected was written directly.
     * @param int $batchid Batch the writes belong to (0 = none, nothing is recorded or queued).
     * @param string $phase 'execute' or 'rollback'.
     * @return array List of failure entries: component, cmids, message, phase, state.
     */
    public static function run(array $byadapter, array $completioncmids, int $batchid, string $phase): array {
        $failures = [];
        foreach ($byadapter as $component => $entry) {
            $cmids = array_values(array_unique(array_map('intval', $entry['cmids'] ?? [])));
            if (empty($cmids) || !($entry['adapter'] ?? null) instanceof activity_adapter) {
                continue;
            }
            try {
                $entry['adapter']->refresh_calendar_for_cmids($cmids);
            } catch (\Throwable $e) {
                $failures[] = self::entry((string) $component, $cmids, $e->getMessage(), $phase);
            }
        }
        $report = completion_calendar_sync::sync_report($completioncmids);
        if (!empty($report['failed'])) {
            $failures[] = self::entry(
                self::COMPLETION,
                array_keys($report['failed']),
                implode('; ', array_unique($report['failed'])),
                $phase
            );
        }
        if ($batchid > 0 && !empty($failures)) {
            self::record($batchid, $failures);
            foreach ($failures as $failure) {
                $task = new refresh_calendar();
                $task->set_custom_data(['batchid' => $batchid, 'component' => $failure['component'],
                    'cmids' => $failure['cmids'], 'phase' => $phase]);
                \core\task\manager::queue_adhoc_task($task);
            }
        }
        return $failures;
    }

    /**
     * Retry one recorded failure (adhoc task). Throws when the refresh fails again, so that the
     * task API schedules the next attempt.
     *
     * @param int $batchid Batch id.
     * @param string $component Adapter component or COMPLETION.
     * @param int[] $cmids Course module ids.
     * @param string $phase Phase of the failed refresh.
     * @return void
     * @throws \moodle_exception When the refresh fails again or the adapter is gone.
     */
    public static function retry(int $batchid, string $component, array $cmids, string $phase): void {
        global $DB;
        $cmids = array_values(array_filter(array_map('intval', $cmids)));
        // Course modules deleted in the meantime have no events left to refresh.
        if (!empty($cmids)) {
            [$insql, $params] = $DB->get_in_or_equal($cmids);
            $cmids = array_map('intval', $DB->get_fieldset_select('course_modules', 'id', "id $insql", $params));
        }
        if (!empty($cmids)) {
            if ($component === self::COMPLETION) {
                $report = completion_calendar_sync::sync_report($cmids);
                if (!empty($report['failed'])) {
                    throw new \moodle_exception(
                        'calendar_refresh_failed',
                        'local_coursectrl',
                        '',
                        implode('; ', array_unique($report['failed']))
                    );
                }
            } else {
                $adapter = (new \local_coursectrl\manager\registry())->get_for_component($component);
                if ($adapter === null) {
                    throw new \moodle_exception('calendar_refresh_failed', 'local_coursectrl', '', $component);
                }
                $adapter->refresh_calendar_for_cmids($cmids);
            }
        }
        self::mark_recovered($batchid, $component, $phase);
    }

    /**
     * Recorded side effects of a batch.
     *
     * @param batch|\stdClass $batch Batch persistent or record.
     * @return array List of entries.
     */
    public static function recorded($batch): array {
        $raw = $batch instanceof batch ? $batch->get('sideeffectsjson') : ($batch->sideeffectsjson ?? null);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        return is_array($decoded['calendar'] ?? null) ? $decoded['calendar'] : [];
    }

    /**
     * Number of recorded refreshes that still wait for a successful retry.
     *
     * @param batch|\stdClass $batch Batch persistent or record.
     * @return int
     */
    public static function pending_count($batch): int {
        return count(array_filter(self::recorded($batch), fn (array $e) => ($e['state'] ?? '') === self::STATE_PENDING));
    }

    /**
     * One failure entry.
     *
     * @param string $component Component.
     * @param int[] $cmids Course module ids.
     * @param string $message Error message.
     * @param string $phase Phase.
     * @return array
     */
    private static function entry(string $component, array $cmids, string $message, string $phase): array {
        return ['component' => $component, 'cmids' => array_values($cmids), 'message' => \core_text::substr($message, 0, 500),
            'phase' => $phase, 'state' => self::STATE_PENDING, 'time' => time()];
    }

    /**
     * Append failures to the batch record.
     *
     * @param int $batchid Batch id.
     * @param array $failures Entries.
     * @return void
     */
    private static function record(int $batchid, array $failures): void {
        $batch = new batch($batchid);
        $entries = array_merge(self::recorded($batch), $failures);
        $batch->set('sideeffectsjson', json_encode(['calendar' => $entries]));
        $batch->update();
    }

    /**
     * Mark the pending entries of a component and phase as recovered.
     *
     * @param int $batchid Batch id.
     * @param string $component Component.
     * @param string $phase Phase.
     * @return void
     */
    private static function mark_recovered(int $batchid, string $component, string $phase): void {
        if (!batch::record_exists($batchid)) {
            return;
        }
        $batch = new batch($batchid);
        $entries = self::recorded($batch);
        foreach ($entries as &$entry) {
            if ($entry['component'] === $component && $entry['phase'] === $phase && $entry['state'] === self::STATE_PENDING) {
                $entry['state'] = self::STATE_RECOVERED;
                $entry['recovered'] = time();
            }
        }
        unset($entry);
        $batch->set('sideeffectsjson', json_encode(['calendar' => $entries]));
        $batch->update();
    }
}
