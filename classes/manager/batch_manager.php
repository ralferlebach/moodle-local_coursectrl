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
 * Course-wide bulk execute manager for the Course Control Hub bulk pipeline.
 *
 * Orchestrates the full execute path:
 *   1. Persist a batch row with status 'pending'.
 *   2. Open a delegated transaction.
 *   3. For each adapter group, run the adapter's execute_action once and
 *      persist one snapshot and one batch_item per affected cmid.
 *   4. For cmids without an adapter on shift_dates, apply system-level
 *      shifts (completionexpected, availability date conditions).
 *   5. Commit the transaction.
 *   6. Update the batch row status to 'executed' or 'failed'.
 *   7. Trigger refresh_calendar_for_cmids on each adapter with successes.
 *   8. Fire the batch_executed event.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use core\persistent;
use local_coursectrl\event\batch_created;
use local_coursectrl\local\dto\shift_target;
use local_coursectrl\local\dto\validation_result;
use local_coursectrl\event\batch_executed;
use local_coursectrl\local\access\edit_rights;
use local_coursectrl\local\calendar\calendar_refresh;
use local_coursectrl\local\impact\impact_recorder;
use local_coursectrl\local\contract\activity_adapter;
use local_coursectrl\local\persistent\batch;
use local_coursectrl\local\persistent\batch_item;
use local_coursectrl\local\persistent\snapshot;
use local_coursectrl\local\shift\availability_dates;
use local_coursectrl\local\shift\change_plan;
use local_coursectrl\local\shift\course_change_lock;
use local_coursectrl\local\shift\entity_state;
use local_coursectrl\local\shift\shift_plan;

/**
 * Orchestrates course-wide bulk execute calls and rollback persistence.
 */
class batch_manager {
    /** @var string System action of the checks page: make hidden course modules visible (#50). */
    public const ACTION_UNHIDE = 'unhide_cms';

    /** @var int Seconds during which a repeated request returns the batch of the first one. */
    private const REPLAY_WINDOW = DAYSECS;

    /** @var string|null Identity of the running request when it carries a request key. */
    private ?string $requesthash = null;

    /** @var registry Adapter registry used to look up activity adapters. */
    private registry $registry;

    /** @var impact_recorder|null Comparison before and after the running batch (#57). */
    private ?impact_recorder $impact = null;

    /**
     * Constructor.
     *
     * @param registry|null $registry optional registry instance, mainly for
     *                                tests. When null, a fresh registry with
     *                                live discovery is created.
     */
    public function __construct(?registry $registry = null) {
        $this->registry = $registry ?? new registry();
    }

    /**
     * Returns the registry instance backing this manager.
     *
     * @return registry
     */
    public function get_registry(): registry {
        return $this->registry;
    }

    /**
     * Execute a course-wide bulk action.
     *
     * Returns the persisted batch row id. Inspect the batch_item rows
     * via get_records(['batchid' => $id]) for per-cmid outcomes.
     *
     * @param int    $courseid target course id.
     * @param string $action   canonical action identifier, e.g. 'shift_dates'.
     * @param array  $payload  action-specific parameters.
     * @param int[]  $cmids    target course module ids; empty means "all".
     * @param int    $userid   acting user id for audit purposes.
     * @return int batch id of the persisted batch row.
     */
    public function execute(
        int $courseid,
        string $action,
        array $payload,
        array $cmids,
        int $userid
    ): int {
        // One date change or undo per course at a time (Local #41): a rollback's conflict check
        // must not be overtaken by a batch on the same course.
        $lock = course_change_lock::acquire($courseid);
        if ($lock === null) {
            throw new \moodle_exception('course_change_running', 'local_coursectrl');
        }
        try {
            if ($action === self::ACTION_UNHIDE) {
                return $this->execute_unhide_locked($courseid, $cmids, $userid);
            }
            $this->requesthash = self::request_hash($action, $payload, $cmids);
            unset($payload['requestkey']);
            $replayed = $this->find_replayed_batch($courseid, $userid, $action);
            if ($replayed !== null) {
                return $replayed;
            }
            return $this->execute_locked($courseid, $action, $payload, $cmids, $userid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Identity of a request that carries a request key (#50).
     *
     * A form or client creates the key once and sends it again when it repeats the same request,
     * for example after a lost response or a double click. The other parameters are part of the
     * identity, so a new action from the same page is a new request.
     *
     * @param string $action Action identifier.
     * @param array $payload Request payload, optionally with 'requestkey'.
     * @param int[] $cmids Requested course modules.
     * @return string|null Hash, or null without key.
     * @throws \moodle_exception invalid_payload for a malformed key.
     */
    private static function request_hash(string $action, array $payload, array $cmids): ?string {
        if (!array_key_exists('requestkey', $payload)) {
            return null;
        }
        $key = $payload['requestkey'];
        if (!is_string($key) || !preg_match('/\A[A-Za-z0-9]{16,64}\z/', $key)) {
            throw new \moodle_exception('invalid_payload', 'local_coursectrl');
        }
        return hash('sha256', json_encode([$key, $action, $payload, array_values($cmids)]));
    }

    /**
     * Batch that already carried out this request; called under the course lock.
     *
     * A batch that failed as a whole wrote nothing and has no items: it may be tried again.
     *
     * @param int $courseid Course id.
     * @param int $userid Acting user.
     * @param string $action Action identifier.
     * @return int|null Batch id.
     */
    private function find_replayed_batch(int $courseid, int $userid, string $action): ?int {
        global $DB;
        if ($this->requesthash === null) {
            return null;
        }
        $batches = $DB->get_recordset_select(
            'local_coursectrl_batch',
            'courseid = :courseid AND userid = :userid AND action = :action AND timecreated > :since',
            ['courseid' => $courseid, 'userid' => $userid, 'action' => $action, 'since' => time() - self::REPLAY_WINDOW],
            'id DESC',
            'id, payloadjson'
        );
        $found = null;
        foreach ($batches as $batch) {
            $stored = json_decode((string) $batch->payloadjson, true);
            if (
                ($stored['requesthash'] ?? null) === $this->requesthash
                && $DB->record_exists('local_coursectrl_batch_item', ['batchid' => $batch->id])
            ) {
                $found = (int) $batch->id;
                break;
            }
        }
        $batches->close();
        return $found;
    }

    /**
     * Make hidden course modules visible as an audited, undoable batch (checks page fix, #50).
     *
     * Same course binding, lock, batch row, events, snapshots and after-states as a date shift;
     * the undo restores the previous visibility unless it was changed in between.
     *
     * @param int $courseid Course id.
     * @param int[] $cmids Course modules to show.
     * @param int $userid Acting user.
     * @return int Batch id.
     * @throws \moodle_exception invalidcmid for a module of another course, error_nothing_executable when empty.
     */
    private function execute_unhide_locked(int $courseid, array $cmids, int $userid): int {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $requested = array_values(array_unique(array_filter(array_map('intval', $cmids))));
        if (empty($requested)) {
            throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', 'no_target');
        }
        $owned = $this->filter_cmids_to_course($courseid, $requested);
        if (count($owned) !== count($requested)) {
            throw new \moodle_exception('invalidcmid', 'local_coursectrl');
        }
        if (edit_rights::denied_cms($courseid, $owned, $userid, edit_rights::VISIBILITY)) {
            throw new \moodle_exception('error_no_permission', 'local_coursectrl');
        }
        $batch = $this->create_batch_row($courseid, $userid, self::ACTION_UNHIDE, ['cmids' => $owned]);
        $batchid = (int) $batch->get('id');
        batch_created::create(['context' => \context_course::instance($courseid), 'objectid' => $batchid,
            'userid' => $userid, 'courseid' => $courseid, 'other' => ['action' => self::ACTION_UNHIDE]])->trigger();
        $summary = ['total' => count($owned), 'success' => 0, 'noop' => 0, 'skipped' => 0, 'error' => 0];
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($owned as $cmid) {
                $visible = (int) $DB->get_field('course_modules', 'visible', ['id' => $cmid], MUST_EXIST);
                if ($visible === 1) {
                    $this->persist_executed_item($batchid, $cmid, entity_state::CM_VISIBILITY, 'noop', ['changed' => []]);
                    $summary['noop']++;
                    continue;
                }
                $this->persist_snapshot($batchid, $cmid, entity_state::CM_VISIBILITY, ['visible' => $visible]);
                set_coursemodule_visible($cmid, 1);
                $this->persist_executed_item($batchid, $cmid, entity_state::CM_VISIBILITY, 'ok', ['changed' => ['visible']]);
                $summary['success']++;
            }
            $this->record_after_states($batchid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rethrown) {
                unset($rethrown);
            }
            $batch->set('status', batch::STATUS_FAILED);
            $batch->update();
            throw $e;
        }
        return $this->finalize_batch($batch, false, [], $batchid, $userid, $courseid, self::ACTION_UNHIDE, $summary);
    }

    /**
     * Validate the preview's values: cmid => field => timestamp.
     *
     * @param mixed $raw Payload 'expected'.
     * @return array<int, array<string, int>>
     * @throws \moodle_exception invalid_expected for a malformed map (nothing is written).
     */
    private static function parse_expected($raw): array {
        if (!is_array($raw)) {
            throw new \moodle_exception('invalid_expected', 'local_coursectrl');
        }
        $expected = [];
        foreach ($raw as $cmid => $values) {
            if (!is_array($values) || !ctype_digit((string) $cmid)) {
                throw new \moodle_exception('invalid_expected', 'local_coursectrl');
            }
            foreach ($values as $field => $value) {
                if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                    throw new \moodle_exception('invalid_expected', 'local_coursectrl');
                }
                $expected[(int) $cmid][(string) $field] = (int) $value;
            }
        }
        return $expected;
    }

    /**
     * Execute a batch while holding the course lock (see execute()).
     *
     * @param int    $courseid target course id.
     * @param string $action   canonical action identifier.
     * @param array  $payload  action-specific parameters.
     * @param int[]  $cmids    target course module ids; empty means "all".
     * @param int    $userid   acting user id.
     * @return int batch id.
     */
    private function execute_locked(
        int $courseid,
        string $action,
        array $payload,
        array $cmids,
        int $userid
    ): int {
        global $DB;

        if ($action === 'shift_dates') {
            return $this->execute_shift_locked($courseid, $payload, $cmids, $userid);
        }

        if (empty($cmids)) {
            $cmids = $this->collect_supported_cmids_for_course($courseid);
        } else {
            $requested = array_values(array_unique(array_map('intval', $cmids)));
            $cmids = $this->filter_cmids_to_course($courseid, $requested);
            if (count($cmids) !== count($requested)) {
                throw new \moodle_exception('invalidcmid', 'local_coursectrl');
            }
        }

        // Everything is validated before the batch row and its event exist (#43): a fully
        // invalid action leaves no trace in the database.
        $denied = edit_rights::denied_cms($courseid, $cmids, $userid);
        $grouping = $this->registry->group_cmids_by_component($courseid, array_values(array_diff($cmids, $denied)), $action);
        if ($denied && !$grouping['routed']) {
            throw new \moodle_exception('error_no_permission', 'local_coursectrl');
        }
        foreach ($denied as $cmid) {
            $grouping['skipped'][] = ['cmid' => $cmid, 'reason' => edit_rights::CODE];
        }
        $this->assert_executable($action, $payload, $grouping);

        $batch = $this->create_batch_row($courseid, $userid, $action, $payload);
        $batchid = (int) $batch->get('id');

        $createdevent = batch_created::create([
            'context'  => \context_course::instance($courseid),
            'objectid' => $batchid,
            'userid'   => $userid,
            'courseid' => $courseid,
            'other'    => ['action' => $action],
        ]);
        $createdevent->trigger();
        $hasanyfailure = false;
        $successfulbyadapter = [];
        $summary = [
            'total'   => count($cmids),
            'success' => 0,
            'noop'    => 0,
            'skipped' => 0,
            'error'   => 0,
        ];

        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($grouping['skipped'] as $skip) {
                $this->persist_skipped_item($batchid, (int) $skip['cmid'], $skip);
                $summary['skipped']++;
            }
            foreach ($grouping['routed'] as $component => $entry) {
                /** @var activity_adapter $adapter */
                $adapter = $entry['adapter'];
                $adaptercmids = $entry['cmids'];
                $result = $adapter->execute_action($action, $payload, $adaptercmids, $userid);
                if (!empty($result['errors'])) {
                    $hasanyfailure = true;
                }
                $successfulcmids = $this->persist_adapter_results(
                    $batchid,
                    $component,
                    $result['items'] ?? [],
                    $summary,
                    $hasanyfailure
                );
                if (!empty($successfulcmids)) {
                    $successfulbyadapter[$component] = [
                        'adapter' => $adapter,
                        'cmids'   => $successfulcmids,
                    ];
                }
            }
            $this->record_after_states($batchid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rethrown) {
                // The rollback re-throws the cause; mark the batch failed before passing it on.
                unset($rethrown);
            }
            $batch->set('status', batch::STATUS_FAILED);
            $batch->update();
            throw $e;
        }
        return $this->finalize_batch(
            $batch,
            $hasanyfailure,
            $successfulbyadapter,
            $batchid,
            $userid,
            $courseid,
            $action,
            $summary
        );
    }

    /**
     * Execute a shift_dates request while holding the course lock.
     *
     * The complete write-set is resolved and validated first (change_plan, the same plan the
     * preview shows). A refused request leaves no batch, item, snapshot, event or changed date
     * (#42, #43). Activities whose resulting dates would be invalid stay completely unchanged and
     * are reported as error items next to the shifted ones.
     *
     * @param int $courseid Course id.
     * @param array $payload Request payload.
     * @param int[] $cmids Course modules; empty means every supported one of the course.
     * @param int $userid Acting user.
     * @return int Batch id.
     * @throws \moodle_exception When the request is refused.
     */
    private function execute_shift_locked(int $courseid, array $payload, array $cmids, int $userid): int {
        global $DB;
        // Delta, mode and time zone are fixed here and stored with the batch (#43, #44).
        $shift = shift_plan::for_request($payload);
        $payload = $shift->pin_payload($payload);
        $expected = array_key_exists('expected', $payload) ? self::parse_expected($payload['expected']) : null;
        // Targets that are present but empty or malformed are refused, never read as "everything".
        $targets = array_key_exists('targets', $payload) ? shift_target::parse_list($payload['targets']) : null;
        if ($targets !== null) {
            $cmids = array_map(fn (shift_target $t) => $t->get_cmid(), $targets);
        } else if (empty($cmids)) {
            $cmids = $this->collect_supported_cmids_for_course($courseid);
        }
        $requested = array_values(array_unique(array_map('intval', $cmids)));
        if (count($this->filter_cmids_to_course($courseid, $requested)) !== count($requested)) {
            throw new \moodle_exception('invalidcmid', 'local_coursectrl');
        }
        $plan = change_plan::build(
            $this->registry,
            $shift,
            $payload,
            $targets,
            $requested,
            $expected,
            $courseid,
            $userid
        );
        $this->assert_plan_executable($plan);

        unset($payload['targets'], $payload['followdeps']);
        $batch = $this->create_batch_row($courseid, $userid, 'shift_dates', $payload);
        $batchid = (int) $batch->get('id');
        batch_created::create(['context' => \context_course::instance($courseid), 'objectid' => $batchid,
            'userid' => $userid, 'courseid' => $courseid, 'other' => ['action' => 'shift_dates']])->trigger();

        $hasanyfailure = false;
        $successful = [];
        $summary = ['total' => count($requested), 'success' => 0, 'noop' => 0, 'skipped' => 0, 'error' => 0];
        $transaction = $DB->start_delegated_transaction();
        try {
            $this->persist_plan_problems($batchid, $plan, $summary, $hasanyfailure);
            $failed = $this->execute_adapter_groups($batchid, $plan, $payload, $userid, $summary, $hasanyfailure, $successful);
            foreach ($plan->get_cm_level_fields() as $cmid => $fields) {
                // An activity whose module dates could not be written keeps its other dates as well.
                if (!isset($failed[$cmid])) {
                    $this->write_cm_level_dates($batchid, $cmid, $fields, $shift->get_delta(), $summary, $hasanyfailure);
                }
            }
            $this->record_after_states($batchid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            try {
                $transaction->rollback($e);
            } catch (\Throwable $rethrown) {
                // The rollback re-throws the cause; mark the batch failed before passing it on.
                unset($rethrown);
            }
            $batch->set('status', batch::STATUS_FAILED);
            $batch->update();
            throw $e;
        }
        return $this->finalize_batch($batch, $hasanyfailure, $successful, $batchid, $userid, $courseid, 'shift_dates', $summary);
    }

    /**
     * Refuse a plan that must not or cannot be executed, before any row or event exists.
     *
     * @param change_plan $plan Resolved plan.
     * @return void
     * @throws \moodle_exception stale_preview or error_nothing_executable with the collected codes.
     */
    private function assert_plan_executable(change_plan $plan): void {
        $problems = $plan->get_refusals() ?: ($plan->has_only_errors() ? $plan->get_errors() : []);
        $codes = array_values(array_unique(array_column($problems, 'code')));
        if (in_array('stale_preview', $codes, true)) {
            throw new \moodle_exception('stale_preview', 'local_coursectrl');
        }
        if ($codes === [edit_rights::CODE]) {
            throw new \moodle_exception('error_no_permission', 'local_coursectrl');
        }
        if ($codes) {
            throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', implode(', ', $codes));
        }
        if (!$plan->get_cmids()) {
            throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', 'no_target');
        }
    }

    /**
     * Record the activities the plan leaves out: errors and modules without any date.
     *
     * @param int $batchid Batch id.
     * @param change_plan $plan Resolved plan.
     * @param array $summary Summary counters (by reference).
     * @param bool $hasanyfailure Failure flag (by reference).
     * @return void
     */
    private function persist_plan_problems(int $batchid, change_plan $plan, array &$summary, bool &$hasanyfailure): void {
        foreach ($plan->get_errors() as $error) {
            $this->persist_executed_item($batchid, $error['cmid'], $error['component'], 'failed', [
                'cmid' => $error['cmid'], 'code' => $error['code'], 'message' => $error['message'], 'changed' => []]);
            $summary['error']++;
            $hasanyfailure = true;
        }
        foreach ($plan->get_skipped() as $skip) {
            $this->persist_skipped_item($batchid, $skip['cmid'], $skip);
            $summary['skipped']++;
        }
    }

    /**
     * Let the adapters write the module dates of the plan.
     *
     * The adapters get the planned current values as 'expected', so a value that another process
     * changed between planning and writing is not overwritten.
     *
     * @param int $batchid Batch id.
     * @param change_plan $plan Resolved plan.
     * @param array $payload Pinned payload.
     * @param int $userid Acting user.
     * @param array $summary Summary counters (by reference).
     * @param bool $hasanyfailure Failure flag (by reference).
     * @param array $successful Component => adapter and cmids to refresh (by reference).
     * @return array<int, int> Course modules whose module dates were not written.
     */
    private function execute_adapter_groups(
        int $batchid,
        change_plan $plan,
        array $payload,
        int $userid,
        array &$summary,
        bool &$hasanyfailure,
        array &$successful
    ): array {
        $failed = [];
        // The plan contains completionexpected explicitly; the adapter must not shift it as well.
        $payload = ['expected' => $plan->get_expected_values(), 'skip_cm_completion' => true] + $payload;
        foreach ($plan->get_adapter_groups() as $group) {
            $grouppayload = $payload;
            if ($group['fields'] !== null) {
                $grouppayload['fields'] = $group['fields'];
            }
            $result = $group['adapter']->execute_action('shift_dates', $grouppayload, $group['cmids'], $userid);
            $items = $result['items'] ?? [];
            $hasanyfailure = $hasanyfailure || !empty($result['errors']);
            $cmids = $this->persist_adapter_results($batchid, $group['component'], $items, $summary, $hasanyfailure);
            foreach ($items as $item) {
                if (!in_array($item['status'] ?? 'failed', ['ok', 'noop'], true)) {
                    $failed[(int) $item['cmid']] = (int) $item['cmid'];
                }
            }
            if ($cmids) {
                // One adapter can have several groups with different fields: keep all of them (#53).
                $known = $successful[$group['component']]['cmids'] ?? [];
                $successful[$group['component']] = ['adapter' => $group['adapter'],
                    'cmids' => array_values(array_unique(array_merge($known, $cmids)))];
            }
        }
        return $failed;
    }

    /**
     * Write the planned course-module level dates of one course module.
     *
     * @param int $batchid Batch id.
     * @param int $cmid Course module id.
     * @param array $fields Planned fields with old, new and shifted.
     * @param int $delta Delta in seconds, for the record.
     * @param array $summary Summary counters (by reference).
     * @param bool $hasanyfailure Failure flag (by reference).
     * @return void
     * @throws \moodle_exception stale_preview when another process changed a planned date; rolls the batch back.
     */
    private function write_cm_level_dates(
        int $batchid,
        int $cmid,
        array $fields,
        int $delta,
        array &$summary,
        bool &$hasanyfailure
    ): void {
        global $DB;
        $fields = array_filter($fields, fn ($fd) => $fd['shifted']);
        if (!$fields) {
            return;
        }
        $cm = $DB->get_record('course_modules', ['id' => $cmid], 'id, completionexpected, availability', MUST_EXIST);
        $current = ['completionexpected' => (int) $cm->completionexpected] + availability_dates::list($cm->availability);
        foreach ($fields as $field => $fd) {
            if (($current[$field] ?? null) !== $fd['old']) {
                throw new \moodle_exception('stale_preview', 'local_coursectrl');
            }
        }
        $update = (object) ['id' => $cmid];
        $changed = [];
        if (isset($fields['completionexpected'])) {
            $update->completionexpected = $fields['completionexpected']['new'];
            $changed[] = 'completionexpected';
            unset($fields['completionexpected']);
        }
        if ($fields) {
            $update->availability = availability_dates::replace(
                (string) $cm->availability,
                array_map(fn ($fd) => $fd['new'], $fields)
            );
            $changed = array_merge($changed, array_keys($fields));
        }
        try {
            $DB->update_record('course_modules', $update);
        } catch (\dml_exception $e) {
            // Reported as an error item, not only as developer debugging (#42 B1.4).
            $this->persist_executed_item($batchid, $cmid, 'core_coursemodule', 'failed', [
                'code' => 'write_failed', 'message' => $e->getMessage(), 'changed' => []]);
            $summary['error']++;
            $hasanyfailure = true;
            return;
        }
        $this->persist_snapshot($batchid, $cmid, 'core_coursemodule', [
            'completionexpected' => (int) $cm->completionexpected,
            'availability'       => (string) ($cm->availability ?? ''),
        ]);
        $this->persist_executed_item($batchid, $cmid, 'core_coursemodule', 'ok', ['changed' => $changed, 'delta' => $delta]);
        $summary['success']++;
    }

    /**
     * Persist snapshot and batch_item rows for the items returned by one adapter.
     *
     * @param int     $batchid       Parent batch id.
     * @param string  $component     Frankenstyle component name.
     * @param array[] $items         Items from adapter::execute_action().
     * @param array   $summary       Summary counters (by reference).
     * @param bool    $hasanyfailure Failure flag (by reference).
     * @return int[] Cmids reported as 'ok' (for calendar refresh).
     */
    private function persist_adapter_results(
        int $batchid,
        string $component,
        array $items,
        array &$summary,
        bool &$hasanyfailure
    ): array {
        $successfulcmids = [];
        foreach ($items as $item) {
            $cmid = (int) $item['cmid'];
            $status = (string) ($item['status'] ?? 'failed');
            if (in_array($status, ['ok', 'noop'], true) && !empty($item['snapshot'])) {
                $this->persist_snapshot($batchid, $cmid, $component, $item['snapshot']);
            }
            $this->persist_executed_item($batchid, $cmid, $component, $status, $item);
            if ($status === 'ok') {
                $summary['success']++;
                $successfulcmids[] = $cmid;
            } else if ($status === 'noop') {
                $summary['noop']++;
            } else {
                $summary['error']++;
                $hasanyfailure = true;
            }
        }
        return $successfulcmids;
    }

    /**
     * Commit the transaction, set final batch status, fire batch_executed event.
     *
     * Shared by every action.
     *
     * @param batch  $batch         Batch persistent.
     * @param bool                $hasanyfailure     Whether any item failed.
     * @param array               $successfulbyadapter Adapter results for calendar refresh.
     * @param int                 $batchid           Batch row id.
     * @param int                 $userid            Acting user id.
     * @param int                 $courseid          Course id.
     * @param string              $action            Action identifier.
     * @param array               $summary           Summary counters.
     * @return int Batch id.
     */
    private function finalize_batch(
        batch $batch,
        bool $hasanyfailure,
        array $successfulbyadapter,
        int $batchid,
        int $userid,
        int $courseid,
        string $action,
        array $summary
    ): int {
        global $DB;
        $batch->set('status', $hasanyfailure ? batch::STATUS_FAILED : batch::STATUS_EXECUTED);
        $batch->update();
        // Module events per adapter, and the completion events of course-module level writes
        // (completionexpected bypasses core). Failures are recorded and retried, never hidden (#53).
        calendar_refresh::run($successfulbyadapter, $DB->get_fieldset_select(
            'local_coursectrl_snapshot',
            'entityid',
            'batchid = :batchid AND component = :component',
            ['batchid' => $batchid, 'component' => 'core_coursemodule']
        ), $batchid, 'execute');
        // Every entry point gets the same follow-up (#50): course modules were written directly,
        // so the course cache is rebuilt, and cached text hits are stale after any change.
        rebuild_course_cache($courseid, true);
        (new textreview_manager())->purge_hits($courseid);
        $this->impact?->finish($batchid, impact_recorder::EXECUTE);
        $this->impact = null;
        $event = batch_executed::create([
            'context'  => \context_course::instance($courseid),
            'objectid' => $batchid,
            'userid'   => $userid,
            'courseid' => $courseid,
            'other'    => [
                'action'  => $action,
                'summary' => $summary,
            ],
        ]);
        $event->trigger();
        return $batchid;
    }

    /**
     * Refuse an action that cannot write anything before any row or event exists (#43).
     *
     * An action is executable when at least one routed adapter accepts it. Partially invalid
     * batches still run and report their errors per item. Date shifts are checked more strictly
     * by assert_plan_executable().
     *
     * @param string $action Action identifier.
     * @param array $payload Validated payload.
     * @param array $grouping Result of registry::group_cmids_by_component().
     * @throws \moodle_exception error_nothing_executable with the collected error codes.
     */
    private function assert_executable(string $action, array $payload, array $grouping): void {
        $codes = [];
        foreach ($grouping['routed'] as $entry) {
            $validation = validation_result::from_adapter_array(
                $entry['adapter']->validate_action($action, $payload, $entry['cmids'])
            );
            if ($validation->is_valid()) {
                return;
            }
            foreach ($validation->get_errors() as $error) {
                $codes[] = (string) ($error['code'] ?? 'invalid_payload');
            }
        }
        $codes = array_values(array_unique($codes));
        $detail = $codes ? implode(', ', $codes) : 'no_target';
        throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', $detail);
    }

    /**
     * Persist the head batch row in pending status.
     *
     * @param int $courseid target course id.
     * @param int $userid acting user id.
     * @param string $action canonical action identifier.
     * @param array $payload action-specific parameters.
     * @return batch
     */
    private function create_batch_row(int $courseid, int $userid, string $action, array $payload): batch {
        // Every action creates its row after the validation and before the first write (#57).
        $this->impact = new impact_recorder($courseid);
        if ($this->requesthash !== null && $action !== self::ACTION_UNHIDE) {
            $payload['requesthash'] = $this->requesthash;
        }
        $data = (object) [
            'courseid'    => $courseid,
            'userid'      => $userid,
            'action'      => $action,
            'payloadjson' => json_encode($payload),
        ];
        $batch = new batch(0, $data);
        $batch->create();
        return $batch;
    }

    /**
     * Persist a skipped batch_item row.
     *
     * @param int   $batchid Parent batch id.
     * @param int   $cmid    Course module id.
     * @param array $skip    Skip descriptor with 'reason' and optional 'component'.
     * @return void
     */
    private function persist_skipped_item(int $batchid, int $cmid, array $skip): void {
        $this->persist_row(batch_item::class, (object) [
            'batchid'    => $batchid,
            'entitytype' => 'cm',
            'entityid'   => $cmid,
            'component'  => $skip['component'] ?? null,
            'status'     => batch_item::STATUS_SKIPPED,
            'resultjson' => json_encode(['reason' => $skip['reason'] ?? 'unknown']),
        ]);
    }

    /**
     * Persist a snapshot row for one cmid.
     *
     * @param int    $batchid   Parent batch id.
     * @param int    $cmid      Course module id.
     * @param string $component Frankenstyle component name.
     * @param array  $state     Snapshot payload.
     * @return void
     */
    private function persist_snapshot(int $batchid, int $cmid, string $component, array $state): void {
        $this->persist_row(snapshot::class, (object) [
            'batchid'    => $batchid,
            'entitytype' => 'cm',
            'entityid'   => $cmid,
            'component'  => $component,
            'statejson'  => json_encode($state),
        ]);
    }

    /**
     * Record, next to each snapshot of the batch, the state the batch left behind.
     *
     * The rollback compares it with the state at restore time and refuses when someone
     * changed the entity in between (Local #41). Runs inside the batch transaction.
     *
     * @param int $batchid Batch id.
     * @return void
     */
    private function record_after_states(int $batchid): void {
        global $DB;
        $snapshots = $DB->get_records(
            'local_coursectrl_snapshot',
            ['batchid' => $batchid],
            'id ASC',
            'id, entityid, component, statejson'
        );
        foreach ($snapshots as $snap) {
            $state = json_decode((string) $snap->statejson, true);
            if (!is_array($state)) {
                continue;
            }
            $after = entity_state::read((string) $snap->component, (int) $snap->entityid, $this->registry);
            if ($after === null) {
                continue;
            }
            $state[entity_state::AFTER_KEY] = $after;
            $DB->set_field('local_coursectrl_snapshot', 'statejson', json_encode($state), ['id' => $snap->id]);
        }
    }

    /**
     * Persist an executed batch_item row.
     *
     * @param int $batchid Parent batch id.
     * @param int $cmid Course module id.
     * @param string $component Frankenstyle component name.
     * @param string $status One of 'ok', 'noop', 'failed'.
     * @param array $item Raw adapter item result.
     * @return void
     */
    private function persist_executed_item(
        int $batchid,
        int $cmid,
        string $component,
        string $status,
        array $item
    ): void {
        $itemstatus = ($status === 'ok' || $status === 'noop')
            ? batch_item::STATUS_SUCCESS
            : batch_item::STATUS_ERROR;
        $this->persist_row(batch_item::class, (object) [
            'batchid'    => $batchid,
            'entitytype' => 'cm',
            'entityid'   => $cmid,
            'component'  => $component,
            'status'     => $itemstatus,
            'resultjson' => json_encode($item),
        ]);
    }

    /**
     * Create and persist a persistent row.
     *
     * Single helper for all persistent instantiations in this manager so the
     * (new class(0, $data))->create() pattern is written only once.
     *
     * @param string $class Persistent subclass name.
     * @param \stdClass $data Row data.
     * @return persistent The created instance.
     */
    private function persist_row(string $class, \stdClass $data): persistent {
        return (new $class(0, $data))->create();
    }

    /**
     * Return only course module ids that belong to the given course.
     *
     * Prevents cross-course injection by rejecting cmids that are not
     * owned by the requested course. deletioninprogress rows are also
     * excluded so callers never act on modules being removed.
     *
     * @param int   $courseid Course id to filter against.
     * @param int[] $cmids    Caller-supplied course module ids.
     * @return int[] Subset of $cmids that belong to $courseid.
     */
    private function filter_cmids_to_course(int $courseid, array $cmids): array {
        global $DB;
        $cmids = array_values(array_unique(array_map('intval', $cmids)));
        if (empty($cmids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        $validids = $DB->get_fieldset_select(
            'course_modules',
            'id',
            "course = :courseid AND deletioninprogress = 0 AND id {$insql}",
            $params
        );
        return array_values(array_map('intval', $validids));
    }

    /**
     * Collect every cmid in the course whose component has a registered adapter.
     *
     * Used as the default target set when execute() is called with an empty cmids list.
     *
     * @param int $courseid Target course id.
     * @return int[]
     */
    private function collect_supported_cmids_for_course(int $courseid): array {
        $result = [];
        foreach ($this->registry->get_all() as $adapter) {
            $instances = $adapter->get_instances_for_course($courseid);
            foreach ($instances as $entry) {
                $result[] = (int) $entry['cmid'];
            }
        }
        sort($result, SORT_NUMERIC);
        return $result;
    }
}
