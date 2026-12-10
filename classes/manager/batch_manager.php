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
use local_coursectrl\local\calendar\calendar_refresh;
use local_coursectrl\local\contract\activity_adapter;
use local_coursectrl\local\persistent\batch;
use local_coursectrl\local\persistent\batch_item;
use local_coursectrl\local\persistent\snapshot;
use local_coursectrl\local\shift\availability_dates;
use local_coursectrl\local\shift\course_change_lock;
use local_coursectrl\local\shift\entity_state;
use local_coursectrl\local\shift\shift_plan;

/**
 * Orchestrates course-wide bulk execute calls and rollback persistence.
 */
class batch_manager {
    /** @var string System action of the checks page: make hidden course modules visible (#50). */
    public const ACTION_UNHIDE = 'unhide_cms';

    /** @var shift_plan|null Validated plan of the running shift_dates batch. */
    private ?shift_plan $plan = null;

    /** @var array<int, array<string, int>> Values the preview showed, by cmid and field (#42). */
    private array $expected = [];

    /** @var bool Set when a course-module level date would leave the accepted range. */
    private bool $rangeviolation = false;

    /** @var registry Adapter registry used to look up activity adapters. */
    private registry $registry;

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
            return $this->execute_locked($courseid, $action, $payload, $cmids, $userid);
        } finally {
            $lock->release();
        }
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
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw new \moodle_exception('invalid_expected', 'local_coursectrl');
        }
        $expected = [];
        foreach ($raw as $cmid => $values) {
            if (!is_array($values) || (int) $cmid <= 0) {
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
     * Course-module level fields whose current value differs from what the preview showed.
     *
     * @param int $cmid Course module id.
     * @param int $completionexpected Current completionexpected.
     * @param string $availability Current availability JSON.
     * @return string|null First stale field, or null.
     */
    private function stale_cm_level_field(int $cmid, int $completionexpected, string $availability): ?string {
        $current = availability_dates::list($availability);
        if ($completionexpected > 0) {
            $current['completionexpected'] = $completionexpected;
        }
        foreach ($this->expected[$cmid] ?? [] as $field => $value) {
            $iscmlevel = $field === 'completionexpected' || strpos($field, 'availability_') === 0;
            if ($iscmlevel && ($current[$field] ?? null) !== $value) {
                return $field;
            }
        }
        return null;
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

        // Strict delta validation before anything is written (#43).
        $this->plan = null;
        $this->expected = [];
        if ($action === 'shift_dates') {
            // Delta, mode and time zone are fixed here and stored with the batch (#43, #44).
            $this->plan = shift_plan::for_request($payload);
            $payload = $this->plan->pin_payload($payload);
            // Values the preview showed, also for course-module level dates (#42).
            $this->expected = self::parse_expected($payload['expected'] ?? null);
        }

        // Targets-based path: delegate when payload carries structured targets.
        if (!empty($payload['targets'])) {
            $targets = [];
            foreach ($payload['targets'] as $t) {
                $targets[] = shift_target::from_array($t);
            }
            return $this->execute_from_targets(
                $courseid,
                $action,
                $payload,
                $targets,
                $userid
            );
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
        $grouping = $this->registry->group_cmids_by_component($courseid, $cmids, $action);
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
            $this->process_skipped_cmids(
                $grouping['skipped'],
                $action,
                $payload,
                $batchid,
                $summary,
                $hasanyfailure
            );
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
                // Persist core_coursemodule snapshots for completionexpected
                // Captured by the executor before shifting. This enables
                // The rollback_manager to restore these CM-level fields
                // Alongside the adapter's own field snapshots.
                foreach ($result['cm_snapshots'] ?? [] as $cmid => $state) {
                    $this->persist_snapshot(
                        $batchid,
                        (int) $cmid,
                        'core_coursemodule',
                        $state
                    );
                }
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
     * Process cmids for which no adapter is responsible.
     *
     * On shift_dates, the CM-level fields (completionexpected, availability
     * date conditions) are shifted directly. Everything else is persisted
     * as a skipped batch_item.
     *
     * @param array[] $skipped        Skip descriptors from registry.
     * @param string  $action         Canonical action identifier.
     * @param array   $payload        Action payload.
     * @param int     $batchid        Parent batch id.
     * @param array   $summary        Summary counters (by reference).
     * @param bool    $hasanyfailure  Failure flag (by reference).
     * @return void
     */
    private function process_skipped_cmids(
        array $skipped,
        string $action,
        array $payload,
        int $batchid,
        array &$summary,
        bool &$hasanyfailure
    ): void {
        foreach ($skipped as $skip) {
            $reason = $skip['reason'] ?? 'no_adapter';
            $cmid = (int) $skip['cmid'];
            if ($reason === 'no_adapter' && $action === 'shift_dates') {
                $delta = (int) ($payload['delta'] ?? 0);
                if ($delta !== 0) {
                    $this->shift_cm_level_dates($cmid, $delta, $batchid, $summary, $hasanyfailure);
                    continue;
                }
            }
            $this->persist_skipped_item($batchid, $cmid, $skip);
            $summary['skipped']++;
        }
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
     * Trigger calendar refresh for every adapter that produced successes.
     *
     * Failures are swallowed with a debug message so a broken calendar
     * handler cannot abort an otherwise successful batch.
     *
     * @param array $successfulbyadapter Map of component -> {adapter, cmids}.
     * @param int $batchid Parent batch id (for debug output).
     * @return void
     */

    /**
     * Commit the transaction, set final batch status, fire batch_executed event.
     *
     * Shared by execute() and execute_from_targets() to avoid duplication.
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
     * An action is executable when at least one routed adapter accepts it, or when shift_dates
     * targets modules without adapter (course-module level dates). Partially invalid batches
     * still run and report their errors per item.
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
        if ($action === 'shift_dates') {
            foreach ($grouping['skipped'] as $skip) {
                if (($skip['reason'] ?? 'no_adapter') === 'no_adapter') {
                    return;
                }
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
     * Execute a shift_dates action from a structured target list.
     *
     * Routes each target to the correct execution path based on its source:
     *   SOURCE_ADAPTER  — groups targets by (component, field-set) and calls the adapter.
     *   SOURCE_CM       — shifts completionexpected directly in course_modules.
     *   SOURCE_AVAILABILITY — shifts date conditions in the availability JSON.
     *
     * @param int            $courseid Course id.
     * @param string         $action   Canonical action identifier.
     * @param array          $payload  Must contain 'delta'; 'targets' key is ignored here.
     * @param shift_target[] $targets  Structured target list.
     * @param int            $userid   Acting user id.
     * @return int Batch id of the persisted batch row.
     */
    private function execute_from_targets(
        int $courseid,
        string $action,
        array $payload,
        array $targets,
        int $userid
    ): int {
        global $DB;

        $delta = (int) ($payload['delta'] ?? 0);

        // Validate target cmids belong to this course.
        $allcmids = array_values(
            array_unique(array_map(function (shift_target $t) {
                return $t->get_cmid();
            }, $targets))
        );
        $validcmids = $this->filter_cmids_to_course($courseid, $allcmids);
        if (count($validcmids) !== count($allcmids)) {
            throw new \moodle_exception('invalidcmid', 'local_coursectrl');
        }

        // Strip internal routing hints from payload before persisting.
        // Set skip_cm_completion so the adapter executor does not auto-shift
        // completionexpected; batch_manager controls it via shift_cm_level_dates.
        $storedpayload = $payload;
        unset($storedpayload['targets']);
        unset($storedpayload['followdeps']);
        $storedpayload['skip_cm_completion'] = true;

        // Separate by source.
        $adaptertargets = [];
        $cmtargets      = [];
        $availtargets   = [];
        foreach ($targets as $target) {
            $cmid = $target->get_cmid();
            if ($target->get_source() === shift_target::SOURCE_ADAPTER) {
                $adaptertargets[$cmid][] = $target->get_field();
            } else if ($target->get_source() === shift_target::SOURCE_CM) {
                $cmtargets[$cmid][] = $target->get_field();
            } else if ($target->get_source() === shift_target::SOURCE_AVAILABILITY) {
                $availtargets[$cmid][] = $target->get_field();
            }
        }

        // Group adapter targets by (component, sorted field-set).
        $adaptergroups = [];
        foreach ($adaptertargets as $cmid => $fields) {
            $adapter = $this->registry->get_for_cmid($cmid);
            if ($adapter === null) {
                // An adapter target without an adapter is invalid, not silently ignored (#43).
                throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', 'no_adapter');
            }
            $component = $adapter::component();
            sort($fields);
            $groupkey = $component . '|' . implode(',', $fields);
            if (!isset($adaptergroups[$groupkey])) {
                $adaptergroups[$groupkey] = [
                    'adapter'   => $adapter,
                    'component' => $component,
                    'fields'    => $fields,
                    'cmids'     => [],
                ];
            }
            $adaptergroups[$groupkey]['cmids'][] = $cmid;
        }

        // Validate every adapter group before the batch row and its event exist (#43).
        foreach ($adaptergroups as $group) {
            $grouppayload = $storedpayload;
            if (!empty($group['fields'])) {
                $grouppayload['fields'] = $group['fields'];
            }
            $validation = validation_result::from_adapter_array(
                $group['adapter']->validate_action($action, $grouppayload, $group['cmids'])
            );
            if (!$validation->is_valid()) {
                $codes = array_unique(array_map(fn ($e) => (string) ($e['code'] ?? 'invalid_payload'), $validation->get_errors()));
                throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', implode(', ', $codes));
            }
        }
        if (empty($adaptergroups) && empty($cmtargets) && empty($availtargets)) {
            throw new \moodle_exception('error_nothing_executable', 'local_coursectrl', '', 'no_target');
        }

        $batch = $this->create_batch_row($courseid, $userid, $action, $storedpayload);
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
            'total'   => count($allcmids),
            'success' => 0,
            'noop'    => 0,
            'skipped' => 0,
            'error'   => 0,
        ];

        // Pre-snapshot cm-level values for CMIDs that have both adapter
        // And cm-level targets, so we can detect if the adapter already
        // Shifted a cm-level field and avoid double-shifting it below.
        $prelevel = [];
        foreach (array_keys($adaptertargets) as $acmid) {
            $acmid = (int) $acmid;
            if (isset($cmtargets[$acmid]) || isset($availtargets[$acmid])) {
                $snap = $DB->get_record(
                    'course_modules',
                    ['id' => $acmid],
                    'id, completionexpected, availability',
                    IGNORE_MISSING
                );
                if ($snap) {
                    $prelevel[$acmid] = [
                        'completionexpected' => (int) $snap->completionexpected,
                        'availability'       => (string) ($snap->availability ?? ''),
                    ];
                }
            }
        }

        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($adaptergroups as $group) {
                $adapterpayload = $storedpayload;
                if (!empty($group['fields'])) {
                    $adapterpayload['fields'] = $group['fields'];
                }
                $result = $group['adapter']->execute_action(
                    $action,
                    $adapterpayload,
                    $group['cmids'],
                    $userid
                );
                if (!empty($result['errors'])) {
                    $hasanyfailure = true;
                }
                $successfulcmids = $this->persist_adapter_results(
                    $batchid,
                    $group['component'],
                    $result['items'] ?? [],
                    $summary,
                    $hasanyfailure
                );
                foreach ($result['cm_snapshots'] ?? [] as $cmid => $state) {
                    $this->persist_snapshot($batchid, (int) $cmid, 'core_coursemodule', $state);
                }
                if (!empty($successfulcmids)) {
                    $successfulbyadapter[$group['component']] = [
                        'adapter' => $group['adapter'],
                        'cmids'   => $successfulcmids,
                    ];
                }
            }

            // Shift CM-level fields for cm and availability targets.
            // Skip any field the adapter already shifted (pre-snapshot check).
            $cmlevelcmids = array_unique(
                array_merge(array_keys($cmtargets), array_keys($availtargets))
            );
            foreach ($cmlevelcmids as $cmid) {
                $cmid = (int) $cmid;
                $cfields = $cmtargets[$cmid] ?? [];
                $afields = $availtargets[$cmid] ?? [];
                // If the adapter shifted completionexpected for this CMID,
                // Remove it from the explicit cm-level shift to prevent
                // Double-shifting (adapter may ignore payload.fields for cm-level).
                if (!empty($prelevel[$cmid]) && in_array('completionexpected', $cfields, true)) {
                    $postce = (int) $DB->get_field(
                        'course_modules',
                        'completionexpected',
                        ['id' => $cmid]
                    );
                    if ($postce !== $prelevel[$cmid]['completionexpected']) {
                        $cfields = array_values(array_diff($cfields, ['completionexpected']));
                    }
                }
                if (empty($cfields) && empty($afields)) {
                    continue;
                }
                $this->shift_cm_level_dates(
                    $cmid,
                    $delta,
                    $batchid,
                    $summary,
                    $hasanyfailure,
                    array_merge($cfields, $afields)
                );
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
     * Shift CM-level date fields for a single course module without an adapter.
     *
     * Handles the two system-level date fields that apply to ALL activity types:
     *   - completionexpected  in {course_modules}
     *   - availability date conditions in {course_modules}.availability (JSON)
     *
     * Persists a batch_item and snapshot so the shift can be rolled back.
     *
     * @param int   $cmid          Course module id.
     * @param int   $delta         Seconds to shift (positive = forward).
     * @param int   $batchid       Parent batch id.
     * @param array $summary       Reference to summary counters.
     * @param bool    $hasanyfailure Failure flag (by reference).
     * @param string[] $shiftfields   Field names to restrict the shift; empty means all.
     * @return void
     */
    private function shift_cm_level_dates(
        int $cmid,
        int $delta,
        int $batchid,
        array &$summary,
        bool &$hasanyfailure,
        array $shiftfields = []
    ): void {
        global $DB;

        $cm = $DB->get_record(
            'course_modules',
            ['id' => $cmid],
            'id, completionexpected, availability',
            IGNORE_MISSING
        );
        if (!$cm) {
            return;
        }

        $this->rangeviolation = false;
        $snapshotstate = [
            'completionexpected' => (int) $cm->completionexpected,
            'availability'       => (string) ($cm->availability ?? ''),
        ];

        $update = new \stdClass();
        $update->id = $cmid;
        $changed = [];

        // When $shiftfields is empty (legacy non-target path) shift everything.
        // When set, only shift fields that were explicitly targeted.
        $wantcompletion = empty($shiftfields)
            || in_array('completionexpected', $shiftfields, true);
        $wantavailability = empty($shiftfields)
            || !empty(array_filter($shiftfields, function ($f) {
                return strpos($f, 'availability_') === 0;
            }));

        if ($wantcompletion && (int) $cm->completionexpected > 0) {
            $update->completionexpected = $this->shifted((int) $cm->completionexpected, $delta);
            $changed[] = 'completionexpected';
            if (!shift_plan::in_range($update->completionexpected)) {
                $this->rangeviolation = true;
            }
        }
        if ($wantavailability && !empty($cm->availability)) {
            // Pass only the targeted availability field keys so walk_availability_node
            // Shifts only the conditions that were explicitly selected.
            $availtargetkeys = array_values(
                array_filter(
                    $shiftfields,
                    function ($f) {
                        return strpos($f, 'availability_') === 0;
                    }
                )
            );
            $newavail = $this->shift_availability_dates(
                (string) $cm->availability,
                $delta,
                $availtargetkeys
            );
            if ($newavail !== (string) $cm->availability) {
                $update->availability = $newavail;
                $changed[] = 'availability';
            }
        }

        if (empty($changed)) {
            return;
        }
        // Changed since the preview (#42): refuse instead of writing over someone else's date.
        $stale = $this->stale_cm_level_field($cmid, (int) $cm->completionexpected, (string) ($cm->availability ?? ''));
        if ($stale !== null) {
            $this->rangeviolation = false;
            $this->persist_row(batch_item::class, (object) [
                'batchid'    => $batchid,
                'entitytype' => 'cm',
                'entityid'   => $cmid,
                'component'  => 'core_coursemodule',
                'status'     => batch_item::STATUS_ERROR,
                'resultjson' => json_encode(['code' => 'stale_preview', 'field' => $stale, 'changed' => []]),
            ]);
            $summary['error']++;
            $hasanyfailure = true;
            return;
        }
        if ($this->rangeviolation) {
            // A resulting date outside the accepted range: no write for this course module.
            $this->rangeviolation = false;
            $this->persist_row(batch_item::class, (object) [
                'batchid'    => $batchid,
                'entitytype' => 'cm',
                'entityid'   => $cmid,
                'component'  => 'core_coursemodule',
                'status'     => batch_item::STATUS_ERROR,
                'resultjson' => json_encode(['code' => 'date_out_of_range', 'changed' => $changed]),
            ]);
            $summary['error']++;
            $hasanyfailure = true;
            return;
        }

        try {
            $DB->update_record('course_modules', $update);
        } catch (\dml_exception $e) {
            // Reported as an error item, not only as developer debugging (#42 B1.4).
            $this->persist_row(batch_item::class, (object) [
                'batchid'    => $batchid,
                'entitytype' => 'cm',
                'entityid'   => $cmid,
                'component'  => 'core_coursemodule',
                'status'     => batch_item::STATUS_ERROR,
                'resultjson' => json_encode(['code' => 'write_failed', 'message' => $e->getMessage(), 'changed' => []]),
            ]);
            $summary['error']++;
            $hasanyfailure = true;
            return;
        }

        $this->persist_snapshot($batchid, $cmid, 'core_coursemodule', $snapshotstate);
        $this->persist_row(batch_item::class, (object) [
            'batchid'    => $batchid,
            'entitytype' => 'cm',
            'entityid'   => $cmid,
            'component'  => 'core_coursemodule',
            'status'     => batch_item::STATUS_SUCCESS,
            'resultjson' => json_encode(['changed' => $changed, 'delta' => $delta]),
        ]);
        $summary['success']++;
    }

    /**
     * Shift one course-module level timestamp with the batch's plan.
     *
     * @param int $old   Current timestamp.
     * @param int $delta Delta in seconds (used only without a plan).
     * @return int
     */
    private function shifted(int $old, int $delta): int {
        return $this->plan !== null ? $this->plan->shift($old) : $old + $delta;
    }

    /**
     * Shift all date timestamps within a Moodle availability JSON string.
     *
     * Walks the condition tree and adds $delta to every node with
     * type === 'date' and a 't' (timestamp) value greater than zero. No new
     * nodes are inserted; only existing timestamp values are rewritten.
     *
     * @param string   $json       Raw availability JSON from {course_modules}.availability.
     * @param int      $delta      Seconds to shift.
     * @param string[] $targetkeys Availability field keys to shift; empty = shift all.
     * @return string Modified JSON string, or the original on parse failure.
     */
    private function shift_availability_dates(
        string $json,
        int $delta,
        array $targetkeys = []
    ): string {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $json;
        }
        $idx = 0;
        $data = $this->walk_availability_node($data, $delta, $targetkeys, $idx);
        $encoded = json_encode($data);
        return ($encoded !== false) ? $encoded : $json;
    }

    /**
     * Recursively walk an availability condition node and shift date timestamps.
     *
     * Optionally restricts the shift to specific field keys (availability_from_0,
     * availability_until_1, etc.). The index $idx must be passed by reference so
     * the same sequential numbering is used as in collect_availability_dates().
     *
     * @param array    $node       Decoded availability node.
     * @param int      $delta      Seconds to shift.
     * @param string[] $targetkeys Field keys to shift; empty shifts all.
     * @param int      $idx        Running date-node counter (pass by reference).
     * @return array Modified node.
     */
    private function walk_availability_node(
        array $node,
        int $delta,
        array $targetkeys,
        int &$idx
    ): array {
        if (($node['type'] ?? '') === 'date' && isset($node['t']) && (int) $node['t'] > 0) {
            // Generate the field key using the same logic as collect_availability_dates.
            $d   = $node['d'] ?? '>=';
            $dir = ($d === '>=') ? 'from' : 'until';
            $fieldkey = 'availability_' . $dir . '_' . $idx;
            $idx++;
            // Only shift if either no restriction or this key is targeted.
            if (empty($targetkeys) || in_array($fieldkey, $targetkeys, true)) {
                $node['t'] = $this->shifted((int) $node['t'], $delta);
                if (!shift_plan::in_range($node['t'])) {
                    $this->rangeviolation = true;
                }
            }
            return $node;
        }
        if (isset($node['c']) && is_array($node['c'])) {
            foreach ($node['c'] as $i => $child) {
                if (is_array($child)) {
                    $node['c'][$i] = $this->walk_availability_node($child, $delta, $targetkeys, $idx);
                }
            }
        }
        return $node;
    }

    /**
     * Collect every cmid in the course whose component has a registered adapter.
     *
     * @param int $courseid target course id.
     * @return int[]
     */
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
