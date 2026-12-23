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
 * Page: what a change did to the course (issue #57).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\output;

use local_coursectrl\local\analysis\group_resolver;
use local_coursectrl\local\field_label_resolver;
use local_coursectrl\local\impact\impact_recorder;
use local_coursectrl\local\impact\impact_report;
use local_coursectrl\local\navigation\activity_links;
use renderable;
use renderer_base;
use templatable;

/**
 * Shows the stored comparisons of a batch and of its undo.
 */
class impact_page implements renderable, templatable {
    /** @var string Format name of the export. */
    public const EXPORT_FORMAT = 'local_coursectrl/impact';

    /** @var \stdClass Batch record. */
    private \stdClass $batch;

    /**
     * Constructor.
     *
     * @param \stdClass $batch Batch record.
     */
    public function __construct(\stdClass $batch) {
        $this->batch = $batch;
    }

    /**
     * Machine-readable comparison: ids, dates and codes, no names.
     *
     * @return array
     */
    public function export_data(): array {
        return [
            'format' => self::EXPORT_FORMAT,
            'version' => impact_report::VERSION,
            'courseid' => (int) $this->batch->courseid,
            'batchid' => (int) $this->batch->id,
            'action' => (string) $this->batch->action,
            'comparisons' => json_decode((string) $this->batch->impactjson, true) ?: new \stdClass(),
        ];
    }

    /**
     * Template context.
     *
     * @param renderer_base $output Renderer.
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $courseid = (int) $this->batch->courseid;
        $stored = json_decode((string) $this->batch->impactjson, true) ?: [];
        $parts = [];
        foreach ([impact_recorder::EXECUTE, impact_recorder::ROLLBACK] as $kind) {
            if (isset($stored[$kind])) {
                $parts[] = ['title' => get_string('impact_' . $kind, 'local_coursectrl')] + $this->part($stored[$kind], $courseid);
            }
        }
        return [
            'parts' => $parts,
            'hasparts' => (bool) $parts,
            'exporturl' => (new \moodle_url('/local/coursectrl/impact.php', ['courseid' => $courseid,
                'batchid' => (int) $this->batch->id, 'export' => 'json']))->out(false),
        ];
    }

    /**
     * One comparison.
     *
     * @param array $report Stored report.
     * @param int $courseid Course.
     * @return array
     */
    private function part(array $report, int $courseid): array {
        if (isset($report['error']) || !isset($report['items'])) {
            return ['evaluated' => false, 'reason' => get_string(
                ($report['error'] ?? '') === 'disabled' ? 'impact_disabled' : 'impact_failed',
                'local_coursectrl'
            )];
        }
        $groups = [];
        foreach ($report['items'] as $item) {
            $groups[$item['effect']][] = $this->item($item, $courseid);
        }
        $sections = [];
        foreach (impact_report::EFFECTS as $effect) {
            $sections[] = [
                'effect' => $effect,
                'title' => get_string('impact_effect_' . $effect, 'local_coursectrl'),
                'count' => (int) $report['counts'][$effect],
                'items' => $groups[$effect] ?? [],
                'hasitems' => isset($groups[$effect]),
            ];
        }
        $notes = [];
        if ($report['truncated']) {
            $notes[] = get_string('impact_note_truncated', 'local_coursectrl');
        }
        if (in_array('open', array_column($report['items'], 'cause'), true)) {
            $notes[] = get_string('impact_note_open', 'local_coursectrl');
        }
        if ($report['cut'] > 0) {
            $notes[] = get_string('impact_note_cut', 'local_coursectrl', $report['cut']);
        }
        $notes[] = get_string('impact_note_scope', 'local_coursectrl', (object) ['profiles' => $report['profiles'],
            'time' => userdate($report['now'], get_string('strftimedatetime', 'core_langconfig'))]);
        return [
            'evaluated' => true,
            'sections' => $sections,
            'unchangedtext' => get_string('impact_unchanged', 'local_coursectrl', array_sum($report['unchanged'])),
            'same' => $report['before'] === $report['after'],
            'notes' => $notes,
        ];
    }

    /**
     * One difference in words.
     *
     * @param array $item Item.
     * @param int $courseid Course.
     * @return array
     */
    private function item(array $item, int $courseid): array {
        $modinfo = get_fast_modinfo($courseid);
        $cm = $modinfo->cms[$item['cmid']] ?? null;
        $name = $item['cmid'] === 0 ? get_string('course') : get_string('impact_deleted', 'local_coursectrl', $item['cmid']);
        return [
            'cmname' => $cm !== null ? format_string($cm->name, true, ['context' => $cm->context]) : $name,
            'cmurl' => $cm !== null ? activity_links::for_cm($cm)['position'] : '',
            'what' => $this->label($item, $cm !== null ? $cm->modname : '', $courseid),
            'before' => $this->value($item['facet'], $item['field'], $item['before']),
            'after' => $this->value($item['facet'], $item['field'], $item['after']),
            'cause' => get_string('impact_cause_' . $item['cause'], 'local_coursectrl'),
        ] + activity_links::actions($courseid, $item['cmid']);
    }

    /**
     * What an item is about.
     *
     * @param array $item Item.
     * @param string $modname Module type.
     * @param int $courseid Course.
     * @return string
     */
    private function label(array $item, string $modname, int $courseid): string {
        $field = $item['field'];
        if (in_array($item['facet'], ['reach', 'criterion'], true)) {
            $resolver = new group_resolver($courseid);
            $profile = $field === '-' ? get_string('risk_profile_nogroups', 'local_coursectrl') : implode(' + ', array_map(
                fn ($id) => format_string($resolver->get_group_name((int) $id) ?? $id),
                explode('+', $field)
            ));
            return get_string('impact_facet_' . $item['facet'], 'local_coursectrl', $profile);
        }
        if ($item['facet'] === 'finding') {
            $type = explode('/', $field)[0];
            $manager = get_string_manager();
            $name = $manager->string_exists('risk_type_' . $type, 'local_coursectrl')
                ? get_string('risk_type_' . $type, 'local_coursectrl') : $type;
            return get_string('impact_facet_finding', 'local_coursectrl', $name);
        }
        if ($item['facet'] === 'event') {
            return get_string('impact_facet_event', 'local_coursectrl');
        }
        if (in_array($field, ['visible', 'completion', 'restriction', 'gradepass', 'criteria'], true)) {
            return get_string('impact_field_' . $field, 'local_coursectrl');
        }
        $label = preg_match('/^(availability_[a-z]+)_\d+$/', $field, $match)
            ? field_label_resolver::resolve($match[1], '', 'cm') : field_label_resolver::resolve($field, $modname);
        return $item['facet'] === 'deadline' ? get_string('impact_facet_deadline', 'local_coursectrl', $label) : $label;
    }

    /**
     * A value in words.
     *
     * @param string $facet Facet.
     * @param string $field Field.
     * @param mixed $value Value.
     * @return string
     */
    private function value(string $facet, string $field, $value): string {
        if ($value === null || $value === '') {
            return get_string($facet === 'finding' ? 'impact_value_nofinding' : 'impact_value_none', 'local_coursectrl');
        }
        if ($facet === 'reach' || $facet === 'criterion') {
            return get_string('risk_value_' . $value, 'local_coursectrl');
        }
        if ($facet === 'deadline') {
            return get_string('impact_value_' . $value, 'local_coursectrl');
        }
        if ($facet === 'finding') {
            return get_string('impact_value_finding', 'local_coursectrl');
        }
        if ($field === 'visible') {
            return get_string($value ? 'yes' : 'no');
        }
        if ($field === 'restriction' || $field === 'criteria') {
            return get_string('impact_value_' . $field, 'local_coursectrl');
        }
        if ($field === 'gradepass') {
            return format_float((float) $value, 1) . ' %';
        }
        return $field === 'completion' || (int) $value === 0 ? (string) $value
            : userdate((int) $value, get_string('strftimedatetime', 'core_langconfig'));
    }
}
