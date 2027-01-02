<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The complete, validated write-set of one shift_dates request.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

use local_coursectrl\local\access\edit_rights;
use local_coursectrl\local\contract\activity_adapter;
use local_coursectrl\local\dto\shift_target;
use local_coursectrl\local\dto\validation_result;
use local_coursectrl\manager\registry;

/**
 * Resolves a request into the exact (course module, field, old, new) values it would write.
 *
 * Preview and execution both build this plan from the same payload, so the preview shows what the
 * execution writes, including course-module level dates (#42). The execution builds it while it
 * holds the course lock and before a batch row or event exists. Two kinds of problems:
 *
 *  - Refusals concern the request as a whole: unknown source or field, a date that does not exist,
 *    values that differ from the confirmed preview. Nothing at all is executed.
 *  - Activity errors concern one activity whose resulting dates would be invalid (range, order).
 *    That activity stays completely unchanged, also its course-module level dates; the others are
 *    shifted. When no activity is left, the request is refused.
 */
final class change_plan {
    /** @var shift_plan Validated delta, mode and time zone. */
    private shift_plan $shift;

    /** @var registry Adapter registry. */
    private registry $registry;

    /** @var int[] Requested course modules. */
    private array $cmids = [];

    /** @var array[] Adapter calls: component, adapter, fields (null = all), cmids. */
    private array $groups = [];

    /** @var array<int, array{component: string, name: string, fields: array}> Adapter previews by cmid. */
    private array $adapterfields = [];

    /** @var array<int, array<string, array>> Course-module level fields by cmid. */
    private array $cmfields = [];

    /** @var array[] Problems that refuse the whole request: cmid, component, code, field. */
    private array $refusals = [];

    /** @var array[] Problems of single activities: cmid, component, code, message. */
    private array $errors = [];

    /** @var array[] Course modules this action does not cover: cmid, reason, component. */
    private array $skipped = [];

    /** @var array<int, \stdClass> Course-module rows by id. */
    private array $cms = [];

    /**
     * Constructor; use build().
     *
     * @param registry $registry Adapter registry.
     * @param shift_plan $shift Validated shift.
     */
    private function __construct(registry $registry, shift_plan $shift) {
        $this->registry = $registry;
        $this->shift = $shift;
    }

    /**
     * Resolve a request.
     *
     * @param registry $registry Adapter registry.
     * @param shift_plan $shift Validated delta, mode and time zone.
     * @param array $payload Request payload ('targets' or 'fields', optional 'expected').
     * @param shift_target[]|null $targets Parsed targets, or null for a request by course module.
     * @param int[] $cmids Course modules of the course (checked by the caller).
     * @param array|null $expected Values the preview showed, null without preview.
     * @param int $courseid Course of all course modules.
     * @param int $userid User who asks for the change.
     * @return self
     */
    public static function build(
        registry $registry,
        shift_plan $shift,
        array $payload,
        ?array $targets,
        array $cmids,
        ?array $expected,
        int $courseid,
        int $userid
    ): self {
        $plan = new self($registry, $shift);
        $plan->cmids = array_values(array_unique(array_map('intval', $cmids)));
        $plan->load_course_modules();
        unset($payload['targets'], $payload['followdeps'], $payload['expected']);
        $denied = $plan->leave_out_denied($courseid, $userid);
        if ($targets !== null) {
            $targets = array_filter($targets, fn (shift_target $target) => !isset($denied[$target->get_cmid()]));
            $plan->resolve_targets($payload, $targets);
        } else {
            $plan->resolve_course_modules($payload);
        }
        $plan->drop_failed_activities();
        if ($expected !== null) {
            $plan->compare_with_preview($expected);
        }
        return $plan;
    }

    /**
     * Problems that refuse the whole request.
     *
     * @return array[]
     */
    public function get_refusals(): array {
        return $this->refusals;
    }

    /**
     * Problems of single activities, which stay unchanged.
     *
     * @return array[]
     */
    public function get_errors(): array {
        return $this->errors;
    }

    /**
     * Course modules the action does not cover.
     *
     * @return array[]
     */
    public function get_skipped(): array {
        return $this->skipped;
    }

    /**
     * Requested course modules.
     *
     * @return int[]
     */
    public function get_cmids(): array {
        return $this->cmids;
    }

    /**
     * Adapter calls that carry out the plan.
     *
     * @return array[] List of component, adapter, fields (null = all) and cmids.
     */
    public function get_adapter_groups(): array {
        return $this->groups;
    }

    /**
     * Previews of the adapters by cmid.
     *
     * @return array<int, array{component: string, name: string, fields: array}>
     */
    public function get_adapter_fields(): array {
        return $this->adapterfields;
    }

    /**
     * Course-module level fields by cmid, each with old, new and shifted.
     *
     * @return array<int, array<string, array>>
     */
    public function get_cm_level_fields(): array {
        return $this->cmfields;
    }

    /**
     * Whether nothing can be executed because every requested activity has an error.
     *
     * @return bool
     */
    public function has_only_errors(): bool {
        return $this->errors && !$this->groups && !$this->cmfields;
    }

    /**
     * Current values of everything the plan writes: the adapters compare them right before writing.
     *
     * @return array<int, array<string, int>>
     */
    public function get_expected_values(): array {
        $values = [];
        foreach ($this->written_fields() as [$cmid, $field, $old]) {
            $values[$cmid][$field] = $old;
        }
        return $values;
    }

    /**
     * Take the activities out that the user may not edit in Moodle; the others can still be shifted.
     *
     * @param int $courseid Course.
     * @param int $userid User who asks for the change.
     * @return array<int, int> Course modules without permission, as keys.
     */
    private function leave_out_denied(int $courseid, int $userid): array {
        $denied = edit_rights::denied_cms($courseid, $this->cmids, $userid);
        foreach ($denied as $cmid) {
            $this->errors[] = ['cmid' => $cmid, 'component' => 'core_coursemodule', 'code' => edit_rights::CODE,
                'message' => get_string('shift_error_no_permission', 'local_coursectrl')];
        }
        $this->cmids = array_values(array_diff($this->cmids, $denied));
        return array_flip($denied);
    }

    /**
     * Load the course-module rows once.
     *
     * @return void
     */
    private function load_course_modules(): void {
        global $DB;
        if ($this->cmids) {
            $this->cms = $DB->get_records_list(
                'course_modules',
                'id',
                $this->cmids,
                '',
                'id, completionexpected, availability'
            );
        }
    }

    /**
     * Current course-module level dates of one course module.
     *
     * @param int $cmid Course module id.
     * @return array<string, int>
     */
    private function current_cm_dates(int $cmid): array {
        $cm = $this->cms[$cmid] ?? null;
        if (!$cm) {
            return [];
        }
        $dates = availability_dates::list($cm->availability);
        if ((int) $cm->completionexpected > 0) {
            $dates = ['completionexpected' => (int) $cm->completionexpected] + $dates;
        }
        return $dates;
    }

    /**
     * Request with explicit targets: exactly the named dates.
     *
     * @param array $payload Payload without targets.
     * @param shift_target[] $targets Parsed targets.
     * @return void
     */
    private function resolve_targets(array $payload, array $targets): void {
        $adapterfields = [];
        foreach ($targets as $target) {
            $cmid = $target->get_cmid();
            $field = $target->get_field();
            if ($target->get_source() === shift_target::SOURCE_ADAPTER) {
                $adapterfields[$cmid][$field] = $field;
            } else if (!isset($this->current_cm_dates($cmid)[$field])) {
                $this->refuse($cmid, 'core_coursemodule', 'unknown_field', $field);
            } else {
                $this->plan_cm_field($cmid, $field);
            }
        }
        $groups = [];
        foreach ($adapterfields as $cmid => $fields) {
            $adapter = $this->registry->get_for_cmid($cmid);
            if ($adapter === null) {
                $this->refuse($cmid, 'core_coursemodule', 'no_adapter', (string) reset($fields));
                continue;
            }
            sort($fields);
            $key = $adapter::component() . '|' . implode(',', $fields);
            $groups[$key] ??= ['component' => $adapter::component(), 'adapter' => $adapter, 'fields' => $fields,
                'cmids' => []];
            $groups[$key]['cmids'][] = $cmid;
        }
        foreach ($groups as $group) {
            $this->plan_group($payload, $group);
        }
        foreach ($adapterfields as $cmid => $fields) {
            foreach ($fields as $field) {
                $planned = $this->adapterfields[$cmid]['fields'] ?? null;
                if ($planned !== null && empty($planned[$field]['old'])) {
                    // The page listed a date that has been removed since.
                    $this->refuse($cmid, $this->adapterfields[$cmid]['component'], 'stale_preview', $field);
                }
            }
        }
    }

    /**
     * Request by course module: all dates, or the fields of the payload.
     *
     * Modules without adapter have only course-module level dates (completionexpected and
     * availability dates). With an adapter, completionexpected follows the module's main deadline.
     *
     * @param array $payload Payload, optionally with 'fields'.
     * @return void
     */
    private function resolve_course_modules(array $payload): void {
        $fields = $payload['fields'] ?? null;
        $groups = [];
        foreach ($this->cmids as $cmid) {
            $adapter = $this->registry->get_for_cmid($cmid);
            if ($adapter === null) {
                $this->plan_without_adapter($cmid, $payload);
                continue;
            }
            $component = $adapter::component();
            if (!in_array('shift_dates', $adapter->get_supported_actions(), true)) {
                $this->skipped[] = ['cmid' => $cmid, 'component' => $component, 'reason' => 'unsupported_action'];
                continue;
            }
            $groups[$component] ??= ['component' => $component, 'adapter' => $adapter, 'fields' => $fields, 'cmids' => []];
            $groups[$component]['cmids'][] = $cmid;
        }
        foreach ($groups as $group) {
            $this->plan_group($payload, $group);
            $anchor = method_exists($group['adapter'], 'get_completion_anchor_field')
                ? $group['adapter']->get_completion_anchor_field() : null;
            foreach ($group['cmids'] as $cmid) {
                $shifted = array_keys(array_filter(
                    $this->adapterfields[$cmid]['fields'] ?? [],
                    fn ($fd) => !empty($fd['shifted'])
                ));
                $follows = $shifted && ($anchor === null || in_array($anchor, $shifted, true));
                if ($follows && isset($this->current_cm_dates($cmid)['completionexpected'])) {
                    $this->plan_cm_field($cmid, 'completionexpected');
                }
            }
        }
    }

    /**
     * Plan the course-module level dates of a module without adapter.
     *
     * @param int $cmid Course module id.
     * @param array $payload Payload, optionally with 'fields'.
     * @return void
     */
    private function plan_without_adapter(int $cmid, array $payload): void {
        $current = $this->current_cm_dates($cmid);
        $fields = array_keys($current);
        if (array_key_exists('fields', $payload)) {
            // A field list never widens to "all dates": every name must be a date of this module.
            $fields = is_array($payload['fields']) ? array_values($payload['fields']) : [];
            if (!$fields) {
                $this->refuse($cmid, 'core_coursemodule', 'invalid_fields', '');
            }
            foreach ($fields as $field) {
                if (!is_string($field) || !isset($current[$field])) {
                    $this->refuse($cmid, 'core_coursemodule', 'unknown_field', is_scalar($field) ? (string) $field : '');
                    return;
                }
            }
        }
        if (!$fields) {
            $this->skipped[] = ['cmid' => $cmid, 'reason' => 'no_adapter'];
        }
        foreach ($fields as $field) {
            $this->plan_cm_field($cmid, $field);
        }
    }

    /**
     * Validate one adapter call and record what it would write.
     *
     * @param array $payload Payload without targets.
     * @param array $group Component, adapter, fields and cmids.
     * @return void
     */
    private function plan_group(array $payload, array $group): void {
        /** @var activity_adapter $adapter */
        $adapter = $group['adapter'];
        if ($group['fields'] !== null) {
            $payload['fields'] = $group['fields'];
        }
        $validation = validation_result::from_adapter_array(
            $adapter->validate_action('shift_dates', $payload, $group['cmids'])
        );
        if (!$validation->is_valid()) {
            foreach ($group['cmids'] as $cmid) {
                foreach ($validation->get_errors() as $error) {
                    $this->refuse(
                        $cmid,
                        $group['component'],
                        (string) ($error['code'] ?? 'invalid_payload'),
                        (string) ($error['field'] ?? '')
                    );
                }
            }
            return;
        }
        try {
            $preview = $adapter->preview_action('shift_dates', $payload, $group['cmids']);
        } catch (\Throwable $e) {
            foreach ($group['cmids'] as $cmid) {
                $this->errors[] = ['cmid' => $cmid, 'component' => $group['component'], 'code' => 'preview_failed',
                    'message' => $e->getMessage()];
            }
            return;
        }
        foreach ($preview['items'] ?? [] as $item) {
            $fields = $item['fields'] ?? [];
            if (is_array($group['fields'])) {
                $fields = array_intersect_key($fields, array_flip($group['fields']));
            }
            $this->adapterfields[(int) $item['cmid']] = ['component' => $group['component'],
                'name' => (string) ($item['name'] ?? ''), 'fields' => $fields];
        }
        foreach ($preview['errors'] ?? [] as $error) {
            $this->errors[] = ['cmid' => (int) ($error['cmid'] ?? 0), 'component' => $group['component'],
                'code' => (string) ($error['code'] ?? 'preview_failed'), 'message' => (string) ($error['message'] ?? '')];
        }
        $this->groups[] = $group;
    }

    /**
     * Plan one existing course-module level date.
     *
     * @param int $cmid Course module id.
     * @param string $field completionexpected or availability_*.
     * @return void
     */
    private function plan_cm_field(int $cmid, string $field): void {
        $old = $this->current_cm_dates($cmid)[$field];
        $new = $this->shift->shift($old);
        if (!shift_plan::in_range($new)) {
            $this->errors[] = ['cmid' => $cmid, 'component' => 'core_coursemodule', 'code' => 'date_out_of_range',
                'message' => ''];
        }
        $descriptor = ['field' => $field, 'old' => $old, 'new' => $new, 'shifted' => $new !== $old];
        if ($this->shift->hits_dst_gap($old)) {
            $descriptor['dstgap'] = true;
        }
        $this->cmfields[$cmid][$field] = $descriptor;
    }

    /**
     * Take activities with an error out of the plan entirely: no half-shifted activity.
     *
     * @return void
     */
    private function drop_failed_activities(): void {
        $failed = array_column($this->errors, 'cmid', 'cmid');
        $this->adapterfields = array_diff_key($this->adapterfields, $failed);
        $this->cmfields = array_diff_key($this->cmfields, $failed);
        foreach ($this->groups as $i => $group) {
            $this->groups[$i]['cmids'] = array_values(array_diff($group['cmids'], $failed));
        }
        $this->groups = array_values(array_filter($this->groups, fn ($group) => (bool) $group['cmids']));
    }

    /**
     * Refuse when the values to write are not exactly the ones the preview showed.
     *
     * Checked in both directions: a date changed or added since the preview was never confirmed,
     * and a confirmed date that is gone or no longer part of the plan makes the preview outdated.
     *
     * @param array $expected Values of the preview: cmid => field => timestamp.
     * @return void
     */
    private function compare_with_preview(array $expected): void {
        foreach ($this->written_fields() as [$cmid, $field, $old, $component]) {
            if (($expected[$cmid][$field] ?? null) !== $old) {
                $this->refuse($cmid, $component, 'stale_preview', $field);
            }
            unset($expected[$cmid][$field]);
        }
        foreach ($expected as $cmid => $fields) {
            foreach ($fields as $field => $value) {
                $current = $this->adapterfields[$cmid]['fields'][$field]['old'] ?? null;
                if ($current === null || (int) $current !== $value) {
                    $this->refuse((int) $cmid, 'core_coursemodule', 'stale_preview', (string) $field);
                }
            }
        }
    }

    /**
     * Every value the plan changes.
     *
     * @return array[] List of [cmid, field, old, component].
     */
    private function written_fields(): array {
        $written = [];
        foreach ($this->adapterfields as $cmid => $entry) {
            foreach ($entry['fields'] as $field => $fd) {
                if (!empty($fd['shifted'])) {
                    $written[] = [$cmid, (string) $field, (int) $fd['old'], $entry['component']];
                }
            }
        }
        foreach ($this->cmfields as $cmid => $fields) {
            foreach ($fields as $field => $fd) {
                if ($fd['shifted']) {
                    $written[] = [$cmid, (string) $field, (int) $fd['old'], 'core_coursemodule'];
                }
            }
        }
        return $written;
    }

    /**
     * Record a problem that refuses the whole request.
     *
     * @param int $cmid Course module id.
     * @param string $component Component of the field.
     * @param string $code Error code.
     * @param string $field Field name.
     * @return void
     */
    private function refuse(int $cmid, string $component, string $code, string $field): void {
        $this->refusals[] = ['cmid' => $cmid, 'component' => $component, 'code' => $code, 'field' => $field, 'message' => ''];
    }
}
