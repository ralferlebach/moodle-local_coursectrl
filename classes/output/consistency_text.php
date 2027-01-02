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

namespace local_coursectrl\output;

use local_coursectrl\local\field_label_resolver;

/**
 * Words for the findings of the consistency check, the same on every page (#80).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class consistency_text {
    /**
     * Describe a finding.
     *
     * @param array $issue Finding of consistency_runner::get_findings().
     * @param object $course Course record.
     * @param object|null $cm Course module the finding belongs to.
     * @return array{headline: string, detail: string, consequence: string, action: string}
     */
    public static function describe(array $issue, object $course, ?object $cm): array {
        $type = $issue['type'] ?? 'unknown';
        $headline = '';
        $detail = '';
        $consequence = '';
        $action = '';

        $dateformat = get_string('strftimerecent', 'langconfig');

        if ($type === 'temporal_conflict') {
            $fearly = $issue['field_early'] ?? '';
            $flate = $issue['field_late'] ?? '';
            $tsearly = (int)($issue['ts_early'] ?? 0);
            $tslate = (int)($issue['ts_late'] ?? 0);
            $learly = self::field_label($fearly, $cm);
            $llate = self::field_label($flate, $cm);
            $headline = get_string('consistency_headline_temporal_conflict', 'local_coursectrl');
            $detail = get_string(
                'consistency_detail_temporal_conflict',
                'local_coursectrl',
                (object)[
                    'field_early'  => $learly,
                    'date_early'   => $tsearly > 0 ? userdate($tsearly, $dateformat) : '–',
                    'field_late'   => $llate,
                    'date_late'    => $tslate > 0 ? userdate($tslate, $dateformat) : '–',
                ]
            );
            $consequence = get_string('consistency_consequence_temporal_conflict', 'local_coursectrl');
            $action = get_string('consistency_action_temporal_conflict', 'local_coursectrl');
        } else if ($type === 'r0_after_course_end') {
            $courseend = (int)($course->enddate ?? 0);
            $fieldname = $issue['field'] ?? '';
            $tsfieldval = (int)($issue['ts_field'] ?? 0);
            $fieldlabel = self::field_label($fieldname, $cm);
            $headline = get_string('consistency_headline_r0_after_end', 'local_coursectrl');
            $detail = get_string(
                'consistency_detail_r0_after_end_field',
                'local_coursectrl',
                (object)[
                    'fieldlabel' => $fieldlabel,
                    'fielddate'  => $tsfieldval > 0 ? userdate($tsfieldval, $dateformat) : '–',
                    'courseend'  => $courseend > 0 ? userdate($courseend, $dateformat) : '–',
                ]
            );
            $consequence = get_string('consistency_consequence_r0_after_end', 'local_coursectrl');
            $action = get_string('consistency_action_r0_after_end', 'local_coursectrl');
        } else if ($type === 'r0_before_course_start') {
            $coursestart = (int)($course->startdate ?? 0);
            $fieldname = $issue['field'] ?? '';
            $tsfieldval = (int)($issue['ts_field'] ?? 0);
            $fieldlabel = self::field_label($fieldname, $cm);
            $headline = get_string('consistency_headline_r0_before_start', 'local_coursectrl');
            $detail = get_string(
                'consistency_detail_r0_before_start_field',
                'local_coursectrl',
                (object)[
                    'fieldlabel'  => $fieldlabel,
                    'fielddate'   => $tsfieldval > 0 ? userdate($tsfieldval, $dateformat) : '–',
                    'coursestart' => $coursestart > 0 ? userdate($coursestart, $dateformat) : '–',
                ]
            );
            $consequence = get_string('consistency_consequence_r0_before_start', 'local_coursectrl');
            $action = get_string('consistency_action_r0_before_start', 'local_coursectrl');
        } else if ($type === 'r0_deadline_in_past') {
            $fieldname = $issue['field'] ?? '';
            $tsfieldval = (int)($issue['ts_field'] ?? 0);
            $fieldlabel = self::field_label($fieldname, $cm);
            $headline = get_string('consistency_headline_r0_deadline_past', 'local_coursectrl');
            $detail = get_string(
                'consistency_detail_r0_deadline_past_field',
                'local_coursectrl',
                (object)[
                    'fieldlabel' => $fieldlabel,
                    'fielddate'  => $tsfieldval > 0 ? userdate($tsfieldval, $dateformat) : '–',
                ]
            );
            $consequence = get_string('consistency_consequence_r0_deadline_past', 'local_coursectrl');
            $action = get_string('consistency_action_r0_deadline_past', 'local_coursectrl');
        } else if ($type === 'dangling_dep') {
            $depcmid = (int)($issue['depcmid'] ?? 0);
            $headline = get_string('consistency_headline_dangling_dep', 'local_coursectrl');
            $detail = get_string(
                'consistency_detail_dangling_dep',
                'local_coursectrl',
                (object)['cmid' => $depcmid]
            );
            $consequence = get_string('consistency_consequence_dangling_dep', 'local_coursectrl');
            $action = get_string('consistency_action_dangling_dep', 'local_coursectrl');
        } else if ($type === 'impossible_dep') {
            $depname = $issue['depname'] ?? '';
            $headline = get_string('consistency_headline_impossible_dep', 'local_coursectrl');
            $detail = get_string(
                'consistency_detail_impossible_dep',
                'local_coursectrl',
                (object)['name' => $depname]
            );
            $consequence = get_string('consistency_consequence_impossible_dep', 'local_coursectrl');
            $action = get_string(
                'consistency_action_impossible_dep',
                'local_coursectrl',
                (object)['name' => $depname]
            );
        } else if ($type === 'dangling_group' || $type === 'dangling_grouping') {
            $headline = get_string('consistency_headline_dangling_group', 'local_coursectrl');
            $detail = get_string('consistency_detail_dangling_group', 'local_coursectrl');
            $consequence = get_string('consistency_consequence_dangling_group', 'local_coursectrl');
            $action = get_string('consistency_action_dangling_group', 'local_coursectrl');
        } else if ($type === 'r1_hidden') {
            $headline     = get_string('consistency_headline_r1_hidden', 'local_coursectrl');
            $detail       = get_string('consistency_detail_r1_hidden', 'local_coursectrl');
            $consequence  = get_string('consistency_consequence_r1_hidden', 'local_coursectrl');
            $action       = get_string('consistency_action_r1_hidden', 'local_coursectrl');
        } else if ($type === 'r1_not_accessible') {
            $headline     = get_string('consistency_headline_r1_not_accessible', 'local_coursectrl');
            $detail       = get_string('consistency_detail_r1_not_accessible', 'local_coursectrl');
            $consequence  = get_string('consistency_consequence_r1_not_accessible', 'local_coursectrl');
            $action       = get_string('consistency_action_r1_not_accessible', 'local_coursectrl');
        } else if (
            $type === 'completionexpected_window'
            || $type === 'completionexpected_after_deadline'
            || $type === 'completionexpected_gap_exceeds_threshold'
        ) {
            $tsexp      = (int)($issue['ts_completionexpected'] ?? 0);
            $tsdeadline = (int)($issue['ts_deadline'] ?? 0);
            $fielddeadline = $issue['field_deadline'] ?? '';
            $dlabel = $fielddeadline !== '' ? self::field_label($fielddeadline, $cm) : '—';
            // Strftimerecent uses %d (zero-padded day) in all Moodle locales.
            $fmtrecent = get_string('strftimerecent', 'langconfig');
            $headline = get_string('consistency_headline_completionexpected_window', 'local_coursectrl');
            $detail   = get_string(
                'consistency_detail_completionexpected_window',
                'local_coursectrl',
                (object)[
                    'date_expected' => $tsexp > 0 ? userdate($tsexp, $fmtrecent) : '—',
                    'field_deadline' => $dlabel,
                    'date_deadline'  => $tsdeadline > 0 ? userdate($tsdeadline, $fmtrecent) : '—',
                ]
            );
            $consequence = get_string(
                'consistency_consequence_completionexpected_window',
                'local_coursectrl'
            );
            $action = get_string(
                'consistency_action_completionexpected_window',
                'local_coursectrl'
            );
        } else if ($type === 'circular' || $type === 'warning_circular_dep') {
            $headline    = get_string('consistency_headline_circular_dep', 'local_coursectrl');
            $detail      = get_string('consistency_detail_circular_dep', 'local_coursectrl');
            $consequence = get_string('consistency_consequence_circular_dep', 'local_coursectrl');
            $action      = get_string('consistency_action_circular_dep', 'local_coursectrl');
        } else {
            // Adapter-specific or unknown type — use the message if provided.
            $headline = $issue['message'] ?? $type;
            $detail = '';
            $consequence = '';
            $action = '';
        }

        return ['headline' => (string) $headline, 'detail' => $detail, 'consequence' => $consequence, 'action' => $action];
    }

    /**
     * One line for a list: the problem and, when there is one, its explanation.
     *
     * @param array $issue Finding.
     * @param object $course Course record.
     * @param object|null $cm Course module the finding belongs to.
     * @return string Never empty: a finding without words shows its type.
     */
    public static function summary(array $issue, object $course, ?object $cm): string {
        $text = self::describe($issue, $course, $cm);
        return $text['headline'] . ($text['detail'] !== '' ? ': ' . $text['detail'] : '');
    }

    /**
     * Return a human-readable label for a date field name.
     *
     * Tries the subplugin lang file first (field_{name}), falls back to
     * the field name itself.
     *
     * @param string $field Field identifier (e.g. 'duedate').
     * @param mixed $cm CM item (used to find the subplugin component).
     * @return string
     */
    public static function field_label(string $field, $cm): string {
        // Extract the Moodle module name (e.g. 'assign') for resolution.
        $modname = '';
        if ($cm !== null && method_exists($cm, 'get_component')) {
            $modname = str_replace('mod_', '', $cm->get_component());
        } else if ($cm !== null && isset($cm->modname)) {
            $modname = (string) $cm->modname;
        }
        return field_label_resolver::resolve($field, $modname, 'cm');
    }
}
