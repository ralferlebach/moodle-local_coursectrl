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
 * Records the comparison before and after a batch or an undo (issue #57).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\impact;

use local_coursectrl\local\error_policy;

/**
 * The comparison accompanies a change and never prevents it: if it fails, the batch says
 * "not evaluated" with the kind of error.
 */
final class impact_recorder {
    /** @var string Comparison of the execution. */
    public const EXECUTE = 'execute';

    /** @var string Comparison of the undo. */
    public const ROLLBACK = 'rollback';

    /** @var int Course. */
    private int $courseid;

    /** @var course_state|null State before. */
    private ?course_state $before = null;

    /** @var string|null Error that prevented the comparison. */
    private ?string $error = null;

    /**
     * Capture the state before a change.
     *
     * @param int $courseid Course.
     * @param int|null $now Time base.
     */
    public function __construct(int $courseid, ?int $now = null) {
        $this->courseid = $courseid;
        $setting = get_config('local_coursectrl', 'impactreport');
        if ($setting !== false && !$setting) {
            $this->error = 'disabled';
            return;
        }
        $this->guard(fn () => $this->before = course_state::capture($courseid, $now ?? time()));
    }

    /**
     * Capture the state after the change and store the comparison with the batch.
     *
     * @param int $batchid Batch.
     * @param string $kind EXECUTE or ROLLBACK.
     */
    public function finish(int $batchid, string $kind): void {
        global $DB;
        $report = null;
        if ($this->error === null) {
            $this->guard(function () use ($batchid, &$report) {
                $after = course_state::capture($this->courseid, $this->before->now, $this->before->profiles);
                $report = impact_report::compare($this->before, $after, self::written($batchid));
            });
        }
        $stored = json_decode((string) $DB->get_field('local_coursectrl_batch', 'impactjson', ['id' => $batchid]), true) ?: [];
        $stored[$kind] = $report ?? ['error' => $this->error];
        $DB->set_field('local_coursectrl_batch', 'impactjson', json_encode($stored), ['id' => $batchid]);
    }

    /**
     * Settings the batch wrote, from its own records.
     *
     * @param int $batchid Batch.
     * @return array[] cmid => fields
     */
    private static function written(int $batchid): array {
        global $DB;
        $written = [];
        $items = $DB->get_records('local_coursectrl_batch_item', ['batchid' => $batchid], 'id', 'id, entityid, resultjson');
        foreach ($items as $item) {
            foreach ((array) (json_decode((string) $item->resultjson, true)['changed'] ?? []) as $field) {
                $written[(int) $item->entityid][] = (string) $field;
            }
        }
        return $written;
    }

    /**
     * Run a step; an error is kept instead of thrown.
     *
     * @param callable $step Step.
     */
    private function guard(callable $step): void {
        try {
            $step();
        } catch (\Throwable $e) {
            $this->error = error_policy::describe($e);
            debugging('local_coursectrl comparison before/after failed: ' . $this->error, DEBUG_DEVELOPER);
        }
    }
}
