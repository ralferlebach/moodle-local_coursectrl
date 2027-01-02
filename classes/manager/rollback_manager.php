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
 * Rollback manager for the Course Control Hub.
 *
 * Provides two public capabilities:
 *
 *   get_course_batches(courseid)
 *     Returns all batch head records for a course, newest first, enriched
 *     with a flag indicating whether rollback snapshots exist for the batch.
 *
 *   rollback_batch(courseid, batchid, userid)
 *     Restores every snapshot of the batch inside one DB transaction,
 *     all-or-nothing, and verifies each write. Marks the batch 'rolled_back'
 *     and triggers the event only after every snapshot is verified; any
 *     failure leaves the course and the batch unchanged (retryable).
 *     Returns a structured result with per-entity outcomes.
 *
 * Only batches in status 'executed' can be rolled back; other statuses are
 * rejected with an error result so that the caller does not need to guard.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\event\batch_rolled_back;
use local_coursectrl\local\access\edit_rights;
use local_coursectrl\local\calendar\calendar_refresh;
use local_coursectrl\local\impact\impact_recorder;
use local_coursectrl\local\contract\restore_result;
use local_coursectrl\local\persistent\batch;
use local_coursectrl\local\persistent\batch_item;
use local_coursectrl\local\persistent\snapshot;
use local_coursectrl\local\shift\course_change_lock;
use local_coursectrl\local\shift\entity_state;

/**
 * Manages batch history retrieval and adapter-level state restoration.
 */
class rollback_manager {
    /** @var registry */
    private registry $registry;

    /**
     * Constructor.
     *
     * @param registry|null $registry Optional custom registry for DI.
     */
    public function __construct(?registry $registry = null) {
        $this->registry = $registry ?? new registry();
    }

    /**
     * Return all batch records for a course, newest first.
     *
     * Each record is a plain array enriched with:
     *   - has_snapshots (bool): whether this batch has any snapshot rows.
     *   - can_rollback (bool): batch is in status 'executed' AND has_snapshots.
     *   - itemcount (int): number of batch_item rows.
     *   - timecreated_formatted (string): localised creation time.
     *   - status_label (string): localised status string key.
     *
     * @param int $courseid Target course id.
     * @return array[] Batch records, newest first.
     */
    public function get_course_batches(int $courseid): array {
        global $DB;

        $batchrecords = $DB->get_records(
            'local_coursectrl_batch',
            ['courseid' => $courseid],
            'timecreated DESC'
        );

        if (empty($batchrecords)) {
            return [];
        }

        $batchids = array_keys($batchrecords);
        [$insql, $inparams] = $DB->get_in_or_equal($batchids, SQL_PARAMS_NAMED);

        // Count items per batch.
        $itemcounts = $DB->get_records_sql(
            "SELECT batchid, COUNT(id) AS cnt
               FROM {local_coursectrl_batch_item}
              WHERE batchid $insql
           GROUP BY batchid",
            $inparams
        );

        // Find batches that have at least one snapshot.
        $snapshotbatchids = $DB->get_fieldset_sql(
            "SELECT DISTINCT batchid
               FROM {local_coursectrl_snapshot}
              WHERE batchid $insql",
            $inparams
        );
        $hassnapshots = array_fill_keys($snapshotbatchids, true);

        $dateformat = get_string('strftimedaydatetime', 'core_langconfig');
        $result = [];
        foreach ($batchrecords as $rec) {
            $batchid = (int) $rec->id;
            $status = (string) $rec->status;
            $snaps = isset($hassnapshots[$batchid]);
            $result[] = [
                'id' => $batchid,
                'courseid' => (int) $rec->courseid,
                'userid' => (int) $rec->userid,
                'action' => (string) $rec->action,
                'status' => $status,
                'timecreated' => (int) $rec->timecreated,
                'timecreated_formatted' => userdate((int) $rec->timecreated, $dateformat),
                'itemcount' => (int) ($itemcounts[$batchid]->cnt ?? 0),
                'has_snapshots' => $snaps,
                'can_rollback' => $snaps && $status === batch::STATUS_EXECUTED,
            ];
        }
        return $result;
    }

    /**
     * Roll back all adapter-level changes recorded for a batch.
     *
     * All-or-nothing: every snapshot is bound to the course (course module in
     * this course, module type matching the component, snapshot cmid/instance
     * matching the course module), restored, and read back. Only when every
     * snapshot is verified as restored (or already matching) is the transaction
     * committed, the batch marked rolled back and the event triggered. A single
     * failure rolls the whole transaction back: nothing is changed, the batch
     * stays 'executed' and can be retried. Unknown or missing adapter results
     * count as failures ({@see restore_result}).
     *
     * @param int $courseid Course id the batch belongs to.
     * @param int $batchid  Batch id to roll back.
     * @param int $userid   User performing the rollback (for audit).
     * @return array{
     *     success: bool,
     *     error: string,
     *     restored: int,
     *     failed: int,
     *     calendarpending?: int,
     *     items: array
     * }
     *     calendarpending: course modules whose calendar refresh failed and is retried (#53).
     */
    public function rollback_batch(int $courseid, int $batchid, int $userid): array {
        // Concurrent rollbacks or a batch running on the same course must not interleave with
        // the conflict check below (Local #41, AK3/DoD3).
        $lock = course_change_lock::acquire($courseid);
        if ($lock === null) {
            return $this->error_result('course_change_running');
        }
        try {
            return $this->rollback_locked($courseid, $batchid, $userid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Roll back a batch while holding the course lock.
     *
     * @param int $courseid Course id.
     * @param int $batchid Batch id.
     * @param int $userid Acting user.
     * @return array See rollback_batch().
     */
    private function rollback_locked(int $courseid, int $batchid, int $userid): array {
        global $DB;

        // Load and validate the batch.
        $batchrecord = $DB->get_record(
            'local_coursectrl_batch',
            ['id' => $batchid, 'courseid' => $courseid]
        );
        if (!$batchrecord) {
            return $this->error_result('batch_not_found');
        }
        if ($batchrecord->status !== batch::STATUS_EXECUTED) {
            return $this->error_result('batch_not_rollbackable');
        }

        $snapshots = $DB->get_records(
            'local_coursectrl_snapshot',
            ['batchid' => $batchid],
            'id ASC'
        );
        if (empty($snapshots)) {
            return $this->error_result('no_snapshots');
        }
        $cms = $this->load_course_modules($courseid, array_map(fn ($s) => (int) $s->entityid, $snapshots));

        // What Moodle does not let this user edit is not undone either, and nothing else of the batch.
        $visibility = [];
        $settings = [];
        foreach ($snapshots as $snap) {
            if (isset($cms[(int) $snap->entityid])) {
                if ($snap->component === entity_state::CM_VISIBILITY) {
                    $visibility[] = (int) $snap->entityid;
                } else {
                    $settings[] = (int) $snap->entityid;
                }
            }
        }
        if (
            edit_rights::denied_cms($courseid, $settings, $userid)
            || edit_rights::denied_cms($courseid, $visibility, $userid, edit_rights::VISIBILITY)
        ) {
            return $this->error_result(edit_rights::CODE);
        }

        // Fail closed when anything the batch wrote was changed afterwards: restoring the
        // snapshot would silently overwrite that later change (Local #41). Checked for all
        // snapshots before the first write, so nothing is touched on a conflict.
        $conflicts = $this->find_conflicts($snapshots, $cms);
        if (!empty($conflicts)) {
            $changed = array_filter($conflicts, fn ($c) => $c['message'] === 'changed_since_batch');
            return [
                'success'  => false,
                'error'    => $changed ? 'changed_since_batch' : 'snapshot_unverifiable',
                'restored' => 0,
                'failed'   => count($conflicts),
                'items'    => $conflicts,
            ];
        }

        $items = [];
        $restored = 0;
        $failed = 0;
        $calendar = [];
        $transaction = null;
        $impact = new impact_recorder($courseid);
        try {
            $transaction = $DB->start_delegated_transaction();
            foreach ($snapshots as $snap) {
                $outcome = $this->restore_snapshot($courseid, $snap, $cms);
                $items[] = $outcome['item'];
                if ($outcome['item']['status'] === restore_result::FAILED) {
                    $failed++;
                    continue;
                }
                if ($outcome['item']['status'] === restore_result::RESTORED) {
                    $restored++;
                }
                if ($outcome['adapter'] !== null) {
                    $calendar[(string) $snap->component]['adapter'] = $outcome['adapter'];
                    $calendar[(string) $snap->component]['cmids'][] = (int) $snap->entityid;
                }
            }

            if ($failed > 0) {
                throw new rollback_incomplete_exception();
            }

            $DB->update_record('local_coursectrl_batch', (object) [
                'id'           => $batchid,
                'status'       => batch::STATUS_ROLLED_BACK,
                'timemodified' => time(),
            ]);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            if ($transaction !== null && !$transaction->is_disposed()) {
                try {
                    $transaction->rollback($e);
                } catch (\Throwable $rethrown) {
                    // Rollback re-throws the cause; it is reported below.
                    unset($rethrown);
                }
            }
            if (!$e instanceof rollback_incomplete_exception) {
                return $this->error_result($e->getMessage());
            }
            // Nothing was written: report what would have failed, restore nothing.
            foreach ($items as &$item) {
                if ($item['status'] !== restore_result::FAILED) {
                    $item['status'] = 'not_applied';
                }
            }
            unset($item);
            return [
                'success'  => false,
                'error'    => 'rollback_incomplete',
                'restored' => 0,
                'failed'   => $failed,
                'items'    => $items,
            ];
        }

        // Caches and calendar events follow the committed state.
        rebuild_course_cache($courseid, true);
        // Failures are recorded on the batch and retried, never hidden (#53).
        $calendarfailures = calendar_refresh::run($calendar, array_keys($cms), $batchid, 'rollback');
        $impact->finish($batchid, impact_recorder::ROLLBACK);

        $rolledbackevent = batch_rolled_back::create([
            'context'  => \context_course::instance((int) $batchrecord->courseid),
            'objectid' => $batchid,
            'userid'   => $userid,
            'courseid' => (int) $batchrecord->courseid,
            'other'    => ['restored' => $restored, 'failed' => 0],
        ]);
        $rolledbackevent->trigger();

        return [
            'success'  => true,
            'error'    => '',
            'restored' => $restored,
            'failed'   => 0,
            'calendarpending' => count(array_merge(...array_column($calendarfailures, 'cmids'))),
            'items'    => $items,
        ];
    }

    /**
     * Snapshots whose entity changed after the batch.
     *
     * Compares the post-batch state recorded with each snapshot with the current state.
     * Snapshots without a recorded post-batch state cannot be checked and count as a
     * conflict ("snapshot_unverifiable"): restoring them could overwrite a later change.
     *
     * @param \stdClass[] $snapshots Snapshot rows of the batch.
     * @param \stdClass[] $cms       Course modules of the course by cmid.
     * @return array[] One item per conflicting snapshot (entityid, component, status, message, fields).
     */
    private function find_conflicts(array $snapshots, array $cms): array {
        $conflicts = [];
        foreach ($snapshots as $snap) {
            $state = json_decode((string) $snap->statejson, true);
            $after = is_array($state) ? ($state[entity_state::AFTER_KEY] ?? null) : null;
            $component = (string) $snap->component;
            if (
                !is_array($state) || !isset($cms[(int) $snap->entityid])
                || (!in_array($component, ['core_coursemodule', entity_state::CM_VISIBILITY], true)
                    && $this->registry->get_for_component($component) === null)
            ) {
                // Unreadable or foreign snapshots and missing adapters fail later with their own reason.
                continue;
            }
            if (!is_array($after)) {
                // No recorded post-batch state (batches before 1.4.1, or an entity that could not
                // be read after the batch): a later change cannot be ruled out, so the snapshot is
                // not restored blindly (fail closed).
                $conflicts[] = [
                    'entityid'  => (int) $snap->entityid,
                    'component' => (string) $snap->component,
                    'status'    => restore_result::FAILED,
                    'message'   => 'snapshot_unverifiable',
                    'fields'    => [],
                ];
                continue;
            }
            $current = entity_state::read((string) $snap->component, (int) $snap->entityid, $this->registry);
            $changed = $current === null ? array_keys($after) : entity_state::changed_fields($after, $current);
            if (!empty($changed)) {
                $conflicts[] = [
                    'entityid'  => (int) $snap->entityid,
                    'component' => (string) $snap->component,
                    'status'    => restore_result::FAILED,
                    'message'   => 'changed_since_batch',
                    'fields'    => array_values(array_map('strval', $changed)),
                ];
            }
        }
        return $conflicts;
    }

    /**
     * Load the course modules referenced by snapshots, restricted to the course.
     *
     * @param int   $courseid Course id.
     * @param int[] $cmids    Snapshot entity ids.
     * @return array<int, \stdClass> Rows (id, course, instance, modname, completionexpected, availability) by cmid.
     */
    private function load_course_modules(int $courseid, array $cmids): array {
        global $DB;
        $cmids = array_values(array_unique(array_filter($cmids)));
        if (empty($cmids)) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $params['courseid'] = $courseid;
        return $DB->get_records_sql(
            "SELECT cm.id, cm.course, cm.instance, m.name AS modname, cm.completionexpected, cm.availability
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module
              WHERE cm.id $insql
                AND cm.course = :courseid",
            $params
        );
    }

    /**
     * Restore and verify one snapshot inside the running transaction.
     *
     * @param int                    $courseid Course id.
     * @param \stdClass              $snap     Snapshot row.
     * @param \stdClass[]  $cms      Course modules of the course by cmid.
     * @return array{item: array, adapter: ?\local_coursectrl\local\contract\activity_adapter}
     */
    private function restore_snapshot(int $courseid, \stdClass $snap, array $cms): array {
        global $CFG;
        $component = (string) $snap->component;
        $entityid = (int) $snap->entityid;
        $item = ['entityid' => $entityid, 'component' => $component, 'status' => restore_result::FAILED, 'message' => ''];
        $fail = function (string $code) use ($item): array {
            $item['message'] = $code;
            return ['item' => $item, 'adapter' => null];
        };

        $state = json_decode((string) $snap->statejson, true);
        if (!is_array($state)) {
            return $fail('invalid_snapshot_json');
        }
        $cm = $cms[$entityid] ?? null;
        if ($cm === null) {
            return $fail('cm_not_in_course');
        }

        if ($component === entity_state::CM_VISIBILITY) {
            // Undo of the checks page's "show" fix (#50): the previous visibility comes back.
            if (!array_key_exists('visible', $state) || !in_array((int) $state['visible'], [0, 1], true)) {
                return $fail('invalid_snapshot');
            }
            require_once($CFG->dirroot . '/course/lib.php');
            set_coursemodule_visible((int) $cm->id, (int) $state['visible']);
            $item['status'] = restore_result::RESTORED;
            $item['message'] = entity_state::CM_VISIBILITY;
            return ['item' => $item, 'adapter' => null];
        }
        if ($component === 'core_coursemodule') {
            $result = $this->restore_core_coursemodule($cm, $state);
            $item['status'] = $result['status'];
            $item['message'] = $result['code'] !== '' ? $result['code'] : 'core_coursemodule';
            return ['item' => $item, 'adapter' => null];
        }

        if ($component !== 'mod_' . $cm->modname) {
            return $fail('component_mismatch');
        }
        if (isset($state['cmid']) && (int) $state['cmid'] !== $entityid) {
            return $fail('cmid_mismatch');
        }
        if (!empty($state['instanceid']) && (int) $state['instanceid'] !== (int) $cm->instance) {
            return $fail('instance_mismatch');
        }
        $adapter = $this->registry->get_for_component($component);
        if ($adapter === null) {
            return $fail('no_adapter');
        }
        try {
            $result = restore_result::normalise($adapter->restore_state($state));
        } catch (\Throwable $e) {
            $result = restore_result::failed('restore_exception', $e->getMessage());
        }
        if ($result['status'] === restore_result::RESTORED && !$this->verify_adapter_restore($adapter, $entityid, $result)) {
            $result = restore_result::failed('verify_mismatch');
        }
        $item['status'] = $result['status'];
        $item['message'] = $result['code'] !== '' ? $result['code'] : $result['message'];
        return ['item' => $item, 'adapter' => $result['status'] === restore_result::RESTORED ? $adapter : null];
    }

    /**
     * Restore completionexpected/availability of a course module and verify the write.
     *
     * @param \stdClass $cm    Course module row of this course.
     * @param array     $state Snapshot state.
     * @return array Normalised restore result.
     */
    private function restore_core_coursemodule(\stdClass $cm, array $state): array {
        global $DB;
        $update = new \stdClass();
        $update->id = (int) $cm->id;
        $expected = [];
        if (array_key_exists('completionexpected', $state)) {
            if (!is_int($state['completionexpected']) && !ctype_digit((string) $state['completionexpected'])) {
                return restore_result::failed('invalid_snapshot');
            }
            $expected['completionexpected'] = (int) $state['completionexpected'];
        }
        if (array_key_exists('availability', $state)) {
            $availability = $state['availability'];
            if ($availability === null || $availability === '') {
                $expected['availability'] = null;
            } else if (is_string($availability) && is_array(json_decode($availability, true))) {
                $expected['availability'] = $availability;
            } else {
                return restore_result::failed('invalid_snapshot');
            }
        }
        if (empty($expected)) {
            return restore_result::failed('no_restorable_fields');
        }
        $current = [
            'completionexpected' => (int) $cm->completionexpected,
            'availability'       => ($cm->availability === null || $cm->availability === '') ? null : (string) $cm->availability,
        ];
        if (array_intersect_key($current, $expected) === $expected) {
            return ['status' => restore_result::NOOP, 'code' => 'already_restored', 'message' => '', 'restored' => []];
        }
        foreach ($expected as $field => $value) {
            $update->$field = $value;
        }
        try {
            $DB->update_record('course_modules', $update);
        } catch (\Throwable $e) {
            return restore_result::failed('db_write_failed', $e->getMessage());
        }
        $after = $DB->get_record('course_modules', ['id' => $cm->id], 'id, completionexpected, availability', MUST_EXIST);
        foreach ($expected as $field => $value) {
            $stored = $after->$field;
            if ($field === 'completionexpected') {
                $stored = (int) $stored;
            } else if ($stored === '') {
                $stored = null;
            }
            if ($stored !== $value) {
                return restore_result::failed('verify_mismatch');
            }
        }
        return ['status' => restore_result::RESTORED, 'code' => '', 'message' => '', 'restored' => $expected];
    }

    /**
     * Read the instance back and compare the restored fields.
     *
     * Adapters that cannot describe their instances are trusted on their result.
     *
     * @param \local_coursectrl\local\contract\activity_adapter $adapter Adapter.
     * @param int   $cmid   Course module id.
     * @param array $result Normalised restore result.
     * @return bool
     */
    private function verify_adapter_restore($adapter, int $cmid, array $result): bool {
        if (empty($result['restored']) || !method_exists($adapter, 'describe_instances')) {
            return true;
        }
        $described = $adapter->describe_instances([$cmid]);
        $dates = $described[$cmid]['dates'] ?? null;
        if (!is_array($dates)) {
            return false;
        }
        foreach ($result['restored'] as $field => $value) {
            if (!array_key_exists($field, $dates) || (int) $dates[$field] !== (int) $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Build a standardised error result.
     *
     * @param string $message Error message or key.
     * @return array
     */
    private function error_result(string $message): array {
        return [
            'success' => false,
            'error' => $message,
            'restored' => 0,
            'failed' => 0,
            'items' => [],
        ];
    }
}
