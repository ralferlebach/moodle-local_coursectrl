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
 * Manager for the text-datetime review workflow.
 *
 * Orchestrates two operations:
 *   1. Scan: runs the text_change_builder pipeline on all text_items
 *      from the course inventory and persists the hits.
 *   2. Apply: takes a set of confirmed text_hit ids and a delta, loads
 *      the original texts, applies the rewriter, and writes back.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\event\batch_created;
use local_coursectrl\event\batch_executed;
use local_coursectrl\local\access\edit_rights;
use local_coursectrl\local\inventory\inventory_service;
use local_coursectrl\local\persistent\batch;
use local_coursectrl\local\persistent\batch_item;
use local_coursectrl\local\persistent\text_hit;
use local_coursectrl\local\shift\course_change_lock;
use local_coursectrl\local\text\text_change_builder;
use local_coursectrl\local\text\text_datetime_rewriter;

/**
 * Orchestrator for the text-datetime review workflow.
 */
class textreview_manager {
    /** @var text_change_builder */
    private text_change_builder $builder;

    /** @var text_datetime_rewriter */
    private text_datetime_rewriter $rewriter;

    /** @var inventory_service */
    private inventory_service $inventoryservice;

    /** @var string[] Allowed text fields on the course table. */
    private const COURSE_TEXT_FIELDS = ['summary', 'fullname', 'shortname'];

    /** @var string[] Allowed text fields on the course_sections table. */
    private const SECTION_TEXT_FIELDS = ['summary', 'name'];

    /** @var string[] Allowed text fields on activity module tables. */
    private const CM_TEXT_FIELDS = [
        'intro',
        'content',
        'name',
        'activity', // Assign: activity description.
        'page_after_submit', // Feedback: completion page text.
        'instructauthors', // Workshop: author instructions.
        'instructreviewers', // Workshop: reviewer instructions.
        'conclusion', // Workshop: conclusion text.
    ];

    /**
     * Construct the textreview_manager.
     *
     * @param text_change_builder|null $builder Change-builder dependency.
     * @param text_datetime_rewriter|null $rewriter Text rewriter; null defaults to new instance.
     * @param inventory_service|null $inventoryservice Inventory service; null defaults to new instance.
     */
    public function __construct(
        ?text_change_builder $builder = null,
        ?text_datetime_rewriter $rewriter = null,
        ?inventory_service $inventoryservice = null
    ) {
        $this->builder = $builder ?? new text_change_builder();
        $this->rewriter = $rewriter ?? new text_datetime_rewriter();
        $this->inventoryservice = $inventoryservice ?? new inventory_service();
    }

    /** @var string Never scanned (or the marker was lost and no hits exist). */
    public const STATE_UNSCANNED = 'unscanned';

    /** @var string Scanned, no dates found. */
    public const STATE_EMPTY = 'empty';

    /** @var string Scanned, dates found. */
    public const STATE_HITS = 'hits';

    /** @var string Scanned, but the course changed since. */
    public const STATE_STALE = 'stale';

    /** @var string The last scan failed. */
    public const STATE_FAILED = 'failed';

    /** @var int Seconds before a failed scan is retried automatically (no retry loop). */
    public const RETRY_AFTER = 600;

    /**
     * Scan a course for text-datetime hits and persist them.
     *
     * Only one scan per course runs at a time; a request that finds a scan running does not
     * start another and gets null (Local #74, AK3). A failing scan keeps the previous hits
     * (transaction) and is remembered as failed.
     *
     * @param int $courseid Course id.
     * @return array|null Summary (total, safe, ambiguous, informational), or null when another
     *     scan of this course is running.
     */
    public function scan_course(int $courseid): ?array {
        global $DB;
        $lock = \core\lock\lock_config::get_lock_factory('local_coursectrl_textscan')
            ->get_lock('course_' . $courseid, 0);
        if (!$lock) {
            return null;
        }
        try {
            $revision = self::course_revision($courseid);
            try {
                $snapshot = $this->inventoryservice->build_for_course($courseid);
                $transaction = $DB->start_delegated_transaction();
                try {
                    $summary = $this->builder->scan_and_persist($courseid, $snapshot->texts);
                    $transaction->allow_commit();
                } catch (\Throwable $e) {
                    // Rolls back and rethrows; the explicit throw keeps static analysis informed.
                    $transaction->rollback($e);
                    throw $e;
                }
            } catch (\Throwable $e) {
                self::scan_cache()->set($courseid, ['state' => self::STATE_FAILED, 'time' => time(), 'revision' => $revision]);
                throw $e;
            }
            // A scan with zero hits is a result too: remember it with the course revision, so
            // the dashboard neither rescans on every visit nor misses later changes.
            self::scan_cache()->set($courseid, ['state' => 'done', 'time' => time(), 'revision' => $revision,
                'total' => (int) $summary['total']]);
            return $summary;
        } finally {
            $lock->release();
        }
    }

    /**
     * Scan state of a course (Local #74, AK1).
     *
     * @param int $courseid Course id.
     * @return string One of the STATE_* constants.
     */
    public function get_scan_state(int $courseid): string {
        global $DB;
        $marker = self::scan_cache()->get($courseid);
        if (!is_array($marker)) {
            // Marker lost (cache purged, upgraded site): persisted hits still prove a scan.
            return $DB->record_exists('local_coursectrl_text_hit', ['courseid' => $courseid])
                ? self::STATE_HITS : self::STATE_UNSCANNED;
        }
        if (($marker['state'] ?? '') === self::STATE_FAILED) {
            return self::STATE_FAILED;
        }
        if (($marker['revision'] ?? '') !== self::course_revision($courseid)) {
            return self::STATE_STALE;
        }
        return (int) ($marker['total'] ?? 0) > 0 ? self::STATE_HITS : self::STATE_EMPTY;
    }

    /**
     * Whether a page may start a background scan now (Local #74, AK2).
     *
     * Only an unscanned or changed course is scanned automatically; a failed scan is retried
     * after RETRY_AFTER seconds at the earliest. The explicit rescan is not affected.
     *
     * @param int $courseid Course id.
     * @return bool
     */
    public function needs_autoscan(int $courseid): bool {
        $state = $this->get_scan_state($courseid);
        if ($state === self::STATE_FAILED) {
            $marker = self::scan_cache()->get($courseid);
            return time() - (int) ($marker['time'] ?? 0) >= self::RETRY_AFTER;
        }
        return in_array($state, [self::STATE_UNSCANNED, self::STATE_STALE], true);
    }

    /**
     * Whether the course has a usable scan result (empty, with hits, or stale).
     *
     * @param int $courseid Course id.
     * @return bool
     */
    public function has_been_scanned(int $courseid): bool {
        return in_array($this->get_scan_state($courseid), [self::STATE_EMPTY, self::STATE_HITS, self::STATE_STALE], true);
    }

    /**
     * Fingerprint of a course's content: changes when modules, sections or the course change.
     *
     * @param int $courseid Course id.
     * @return string
     */
    private static function course_revision(int $courseid): string {
        global $DB;
        $course = $DB->get_record('course', ['id' => $courseid], 'id, cacherev, timemodified');
        return $course ? $course->cacherev . '-' . $course->timemodified : '';
    }

    /**
     * Count hits per confidence, in the same shape scan_course() returns.
     *
     * @param text_hit[] $hits Persisted hits.
     * @return array Summary: total, safe, ambiguous, informational.
     */
    public static function summarise(array $hits): array {
        $summary = ['total' => count($hits), 'safe' => 0, 'ambiguous' => 0, 'informational' => 0];
        foreach ($hits as $hit) {
            $confidence = (string) $hit->get('confidence');
            if (isset($summary[$confidence]) && $confidence !== 'total') {
                $summary[$confidence]++;
            }
        }
        return $summary;
    }

    /**
     * Cache holding the per-course scan marker.
     *
     * @return \cache
     */
    private static function scan_cache(): \cache {
        return \cache::make('local_coursectrl', 'textscan');
    }

    /**
     * Load persisted hits for a course, optionally filtered by confidence.
     *
     * @param int         $courseid   Course id.
     * @param string|null $confidence Optional confidence filter.
     * @return text_hit[]
     */
    public function get_hits(int $courseid, ?string $confidence = null): array {
        $conditions = ['courseid' => $courseid];
        if ($confidence !== null) {
            $conditions['confidence'] = $confidence;
        }
        return text_hit::get_records($conditions, 'entitytype, entityid, fieldname');
    }

    /**
     * Apply a delta shift to confirmed text hits.
     *
     * Loads the original text for each unique (entitytype, entityid,
     * fieldname) triple, applies the rewriter, and writes back to the
     * database. Only hits whose id is in $hitids are applied.
     *
     * Every call is an audited batch (action apply_text_changes, #50): one item per text field
     * with the text before and after, a batch_created and a batch_executed event, under the
     * course lock. Text batches are not undone automatically; the stored texts allow a manual
     * restore.
     *
     * @param int   $courseid Course id (for validation).
     * @param int[] $hitids   IDs of confirmed text_hit rows.
     * @param int   $delta    Seconds to shift.
     * @param int   $userid   Acting user (0 = current user).
     * @return array{applied: int, skipped: int, errors: array, batchid: int}
     */
    public function apply_changes(int $courseid, array $hitids, int $delta, int $userid = 0): array {
        global $USER;
        $userid = $userid > 0 ? $userid : (int) $USER->id;
        $lock = course_change_lock::acquire($courseid);
        if ($lock === null) {
            throw new \moodle_exception('course_change_running', 'local_coursectrl');
        }
        try {
            return $this->apply_changes_locked($courseid, $hitids, $delta, $userid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Apply text changes while holding the course lock (see apply_changes()).
     *
     * @param int   $courseid Course id.
     * @param int[] $hitids   Confirmed hit ids.
     * @param int   $delta    Seconds to shift.
     * @param int   $userid   Acting user.
     * @return array{applied: int, skipped: int, errors: array, batchid: int}
     */
    private function apply_changes_locked(int $courseid, array $hitids, int $delta, int $userid): array {

        // Load and validate hits.
        $hits = [];
        foreach ($hitids as $id) {
            $hit = new text_hit((int) $id);
            if ((int) $hit->get('courseid') !== $courseid) {
                throw new \moodle_exception('accessdenied', 'error');
            }
            $key = $hit->get('entitytype') . ':' . $hit->get('entityid') . ':' . $hit->get('fieldname');
            $hits[$key][] = $hit;
        }

        $totalapplied = 0;
        $totalskipped = 0;
        $errors = [];

        // Validated before the batch exists: a foreign hit leaves no trace (see above).
        $batch = new batch(0, (object) ['courseid' => $courseid, 'userid' => $userid, 'action' => 'apply_text_changes',
            'payloadjson' => json_encode(['delta' => $delta, 'hitids' => array_values(array_map('intval', $hitids))])]);
        $batch->create();
        $batchid = (int) $batch->get('id');
        batch_created::create(['context' => \context_course::instance($courseid), 'objectid' => $batchid,
            'userid' => $userid, 'courseid' => $courseid, 'other' => ['action' => 'apply_text_changes']])->trigger();
        $summary = ['total' => count($hits), 'success' => 0, 'noop' => 0, 'skipped' => 0, 'error' => 0];
        $audit = function (string $entitytype, int $entityid, string $status, array $result) use ($batchid): void {
            (new batch_item(0, (object) ['batchid' => $batchid, 'entitytype' => $entitytype, 'entityid' => $entityid,
                'component' => 'core_text', 'status' => $status, 'resultjson' => json_encode($result)]))->create();
        };

        foreach ($hits as $key => $groupedhits) {
            $first = $groupedhits[0];
            $entitytype = $first->get('entitytype');
            $entityid = (int) $first->get('entityid');
            $fieldname = $first->get('fieldname');

            // Validate fieldname against whitelist before any DB access.
            // coding_exception propagates intentionally — a non-whitelisted
            // field indicates a programming error, not a recoverable runtime
            // condition, and must not be silently swallowed.
            $this->require_allowed_field($entitytype, $fieldname);
            if (!edit_rights::may_change_text($courseid, $entitytype, $entityid, $fieldname, $userid)) {
                $errors[] = ['key' => $key, 'code' => edit_rights::CODE,
                    'message' => get_string('error_no_permission', 'local_coursectrl')];
                $audit($entitytype, $entityid, batch_item::STATUS_ERROR, ['field' => $fieldname, 'code' => edit_rights::CODE]);
                $summary['error']++;
                continue;
            }

            // Load original text.
            try {
                $text = $this->load_text($entitytype, $entityid, $fieldname, $courseid);
            } catch (\moodle_exception $e) {
                $errors[] = [
                    'key' => $key,
                    'code' => 'load_failed',
                    'message' => $e->getMessage(),
                ];
                $audit($entitytype, $entityid, batch_item::STATUS_ERROR, ['field' => $fieldname, 'code' => 'load_failed']);
                $summary['error']++;
                continue;
            }

            // Build hit record arrays for the rewriter.
            $hitrecords = [];
            foreach ($groupedhits as $hit) {
                $hitrecords[] = [
                    'matchedtext' => $hit->get('matchedtext'),
                    'normalizedvalue' => $hit->get('normalizedvalue'),
                    'contextjson' => $hit->get('contextjson'),
                ];
            }

            $result = $this->rewriter->rewrite($text, $hitrecords, $delta);

            if (!empty($result['applied'])) {
                try {
                    $this->save_text($entitytype, $entityid, $fieldname, $result['text'], $courseid);
                    $totalapplied += count($result['applied']);
                    $audit($entitytype, $entityid, batch_item::STATUS_SUCCESS, ['field' => $fieldname,
                        'changed' => [$fieldname], 'applied' => count($result['applied']),
                        'skipped' => count($result['skipped']), 'before' => $text, 'after' => $result['text']]);
                    $summary['success']++;
                } catch (\moodle_exception $e) {
                    $errors[] = [
                        'key' => $key,
                        'code' => 'save_failed',
                        'message' => $e->getMessage(),
                    ];
                    $audit($entitytype, $entityid, batch_item::STATUS_ERROR, ['field' => $fieldname, 'code' => 'save_failed']);
                    $summary['error']++;
                }
            } else {
                $audit($entitytype, $entityid, batch_item::STATUS_SKIPPED, ['field' => $fieldname, 'changed' => [],
                    'skipped' => count($result['skipped'])]);
                $summary['skipped']++;
            }
            $totalskipped += count($result['skipped']);
        }

        $batch->set('status', $summary['error'] > 0 ? batch::STATUS_FAILED : batch::STATUS_EXECUTED);
        $batch->update();
        batch_executed::create(['context' => \context_course::instance($courseid), 'objectid' => $batchid,
            'userid' => $userid, 'courseid' => $courseid, 'other' => ['action' => 'apply_text_changes',
                'summary' => $summary]])->trigger();

        // Purge cached hits so the next scan starts from a clean state.
        $this->purge_hits($courseid);

        return [
            'applied' => $totalapplied,
            'skipped' => $totalskipped,
            'errors' => $errors,
            'batchid' => $batchid,
        ];
    }

    /**
     * Delete all cached text_hit rows for a course.
     *
     * Called after any change that modifies activity text fields so the next
     * call to get_text_hits (rescan=true) starts from a clean slate.
     *
     * @param int $courseid Course id.
     */
    public function purge_hits(int $courseid): void {
        global $DB;
        $DB->delete_records('local_coursectrl_text_hit', ['courseid' => $courseid]);
        self::scan_cache()->delete($courseid);
    }

    /**
     * Load a text field from the database.
     *
     * @param string $entitytype Entity type (course, section, cm).
     * @param int    $entityid   Entity id.
     * @param string $fieldname  Field name.
     * @return string Text content.
     * @throws \coding_exception When the entity type or field is unknown.
     */
    /**
     * Throw a coding_exception if $fieldname is not on the whitelist for $entitytype.
     *
     * Prevents $fieldname — which originates from persisted data — from being used
     * as a raw column name in DB operations without validation.
     *
     * @param string $entitytype Entity type: course, section, or cm.
     * @param string $fieldname  Field name to validate.
     * @throws \coding_exception When the field is not in the whitelist.
     */
    private function require_allowed_field(string $entitytype, string $fieldname): void {
        $allowed = match ($entitytype) {
            'course'  => self::COURSE_TEXT_FIELDS,
            'section' => self::SECTION_TEXT_FIELDS,
            'cm'      => self::CM_TEXT_FIELDS,
            default   => throw new \coding_exception('Unknown entity type: ' . $entitytype),
        };
        if (!in_array($fieldname, $allowed, true)) {
            throw new \coding_exception('Invalid text field for ' . $entitytype . ': ' . $fieldname);
        }
    }

    /**
     * Load a text field from the database, optionally scoped to a course.
     *
     * @param string $entitytype Entity type: course, section, or cm.
     * @param int $entityid Moodle id of the owning entity.
     * @param string $fieldname Name of the text field being saved.
     * @param int $courseid When >0, adds a course-binding WHERE clause.
     * @return string Text content.
     * @throws \coding_exception When the entity type or field is unknown.
     */
    private function load_text(
        string $entitytype,
        int $entityid,
        string $fieldname,
        int $courseid = 0
    ): string {
        global $DB;
        $this->require_allowed_field($entitytype, $fieldname);
        switch ($entitytype) {
            case 'course':
                $record = $DB->get_record('course', ['id' => $entityid], $fieldname, MUST_EXIST);
                return (string) ($record->$fieldname ?? '');
            case 'section':
                $where = ['id' => $entityid];
                if ($courseid > 0) {
                    $where['course'] = $courseid;
                }
                $record = $DB->get_record('course_sections', $where, $fieldname, MUST_EXIST);
                return (string) ($record->$fieldname ?? '');
            case 'cm':
                $cmwhere = ['id' => $entityid];
                if ($courseid > 0) {
                    $cmwhere['course'] = $courseid;
                }
                $cm = $DB->get_record('course_modules', $cmwhere, 'module, instance', MUST_EXIST);
                $modulename = $DB->get_field('modules', 'name', ['id' => $cm->module]);
                $record = $DB->get_record($modulename, ['id' => $cm->instance], $fieldname, MUST_EXIST);
                return (string) ($record->$fieldname ?? '');
            default:
                throw new \coding_exception('Unknown entity type: ' . $entitytype);
        }
    }

    /**
     * Write a text field back to the database.
     *
     * @param string $entitytype Entity type (course, section, cm).
     * @param int    $entityid   Entity id.
     * @param string $fieldname  Field name.
     * @param string $text       New text content.
     * @param int $courseid  Course id (used for module lookups; 0 for course/section).
     * @throws \coding_exception When the entity type is unknown.
     */
    private function save_text(
        string $entitytype,
        int $entityid,
        string $fieldname,
        string $text,
        int $courseid = 0
    ): void {
        global $DB;
        $this->require_allowed_field($entitytype, $fieldname);
        switch ($entitytype) {
            case 'course':
                $DB->set_field('course', $fieldname, $text, ['id' => $entityid]);
                break;
            case 'section':
                $where = ['id' => $entityid];
                if ($courseid > 0) {
                    $where['course'] = $courseid;
                }
                $DB->set_field('course_sections', $fieldname, $text, $where);
                break;
            case 'cm':
                $cmwhere = ['id' => $entityid];
                if ($courseid > 0) {
                    $cmwhere['course'] = $courseid;
                }
                $cm = $DB->get_record('course_modules', $cmwhere, 'module, instance', MUST_EXIST);
                $modulename = $DB->get_field('modules', 'name', ['id' => $cm->module]);
                $DB->set_field($modulename, $fieldname, $text, ['id' => $cm->instance]);
                break;
            default:
                throw new \coding_exception('Unknown entity type: ' . $entitytype);
        }
    }
}
