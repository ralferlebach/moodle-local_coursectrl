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

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\inventory\inventory_snapshot;
use local_coursectrl\local\simulation\course_meta;

/**
 * Immutable structure snapshot of one course for the evidence graph (issue #70).
 *
 * Holds everything the rules need that does not depend on a learner: activities in course
 * order, sections (with their subsection owner), activity groupings, grade items, pass grades,
 * grouping-to-group derivation and the course completion criteria. It is built once per
 * request with batched queries and shared by every learner context.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_structure {
    /** @var int Course id. */
    public readonly int $courseid;

    /** @var array<int, array> cmid => activity record, in course order. */
    public readonly array $cms;

    /** @var array<int, array> section id => section record. */
    public readonly array $sections;

    /** @var course_meta Grade items and state meta. */
    public readonly course_meta $meta;

    /** @var array<int, int[]> grouping id => group ids. */
    public readonly array $groupinggroups;

    /** @var int[] cmids that are course completion criteria. */
    public readonly array $criteriacmids;

    /** @var completion_model|null Full completion criteria and aggregation (#46); null in hand-built fixtures. */
    public readonly ?completion_model $completion;

    /** @var string Structure revision. */
    public readonly string $revision;

    /**
     * Constructor.
     *
     * @param int $courseid Course id.
     * @param array $cms Activity records (keys: id, name, modname, instance, sectionid, visible,
     *                   availability, completion, completionexpected, groupingid, previouscmid).
     * @param array $sections Section records (keys: id, sectionnum, name, visible, availability, parentcmid).
     * @param course_meta $meta Grade/state meta.
     * @param array $groupinggroups Grouping id => group ids.
     * @param int[] $criteriacmids Course completion criteria cmids.
     * @param string $revision Structure revision.
     * @param completion_model|null $completion Completion criteria and aggregation.
     */
    public function __construct(
        int $courseid,
        array $cms,
        array $sections,
        course_meta $meta,
        array $groupinggroups,
        array $criteriacmids,
        string $revision,
        ?completion_model $completion = null
    ) {
        $this->completion = $completion;
        $this->courseid = $courseid;
        $this->cms = $cms;
        $this->sections = $sections;
        $this->meta = $meta;
        $this->groupinggroups = $groupinggroups;
        $this->criteriacmids = array_values(array_map('intval', $criteriacmids));
        $this->revision = $revision;
    }

    /**
     * Load the structure of a course from Moodle core data.
     *
     * @param int $courseid Course id.
     * @return self
     */
    public static function load(int $courseid): self {
        global $DB;
        $modinfo = get_fast_modinfo($courseid);
        $cms = [];
        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress)) {
                continue;
            }
            $cms[(int) $cm->id] = [
                'id' => (int) $cm->id,
                'name' => (string) $cm->name,
                'modname' => (string) $cm->modname,
                'instance' => (int) $cm->instance,
                'sectionid' => (int) $cm->sectionid,
                'visible' => (bool) $cm->visible,
                'availability' => $cm->availability ?: null,
                'completion' => (int) $cm->completion,
                'completionexpected' => (int) $cm->completionexpected,
                'groupingid' => (int) $cm->groupingid,
            ];
        }
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            $sections[(int) $section->id] = [
                'id' => (int) $section->id,
                'sectionnum' => (int) $section->sectionnum,
                'name' => (string) ($section->name ?? ''),
                'visible' => (bool) $section->visible,
                'availability' => $section->availability ?: null,
                'component' => (string) ($section->component ?? ''),
                'itemid' => (int) ($section->itemid ?? 0),
            ];
        }
        return self::assemble($courseid, $cms, $sections);
    }

    /**
     * Build the structure from an inventory snapshot (used by pages that already hold one).
     *
     * @param inventory_snapshot $snapshot Snapshot.
     * @return self
     */
    public static function from_snapshot(inventory_snapshot $snapshot): self {
        global $DB;
        $courseid = (int) $snapshot->course->id;
        $groupingids = [];
        if (!empty($snapshot->cms)) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($snapshot->cms));
            $groupingids = $DB->get_records_select_menu('course_modules', "id $insql", $params, '', 'id, groupingid');
        }
        $cms = [];
        foreach ($snapshot->cms as $cm) {
            $cms[(int) $cm->id] = [
                'id' => (int) $cm->id,
                'name' => (string) $cm->name,
                'modname' => (string) $cm->modname,
                'instance' => (int) $cm->instance,
                'sectionid' => (int) $cm->sectionid,
                'visible' => (bool) $cm->visible,
                'availability' => $cm->availability ?: null,
                'completion' => (int) $cm->completion,
                'completionexpected' => (int) $cm->completionexpected,
                'groupingid' => (int) ($groupingids[$cm->id] ?? 0),
            ];
        }
        $sections = [];
        $components = [];
        if (!empty($snapshot->sections)) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($snapshot->sections));
            $components = $DB->get_records_select_menu('course_sections', "id $insql", $params, '', 'id, component');
        }
        foreach ($snapshot->sections as $section) {
            $sections[(int) $section->id] = [
                'id' => (int) $section->id,
                'sectionnum' => (int) $section->sectionnum,
                'name' => (string) ($section->name ?? ''),
                'visible' => (bool) $section->visible,
                'availability' => $section->availability ?: null,
                'component' => (string) ($components[$section->id] ?? ''),
                'itemid' => (int) $section->itemid,
            ];
        }
        return self::assemble($courseid, $cms, $sections);
    }

    /**
     * Shared tail of load() and from_snapshot(): derived fields and batched lookups.
     *
     * @param int $courseid Course id.
     * @param array $cms Activity records.
     * @param array $sections Section records.
     * @return self
     */
    private static function assemble(int $courseid, array $cms, array $sections): self {
        global $DB;
        // Core OP_PREVIOUS: the previous activity with completion tracking in course order.
        $previous = null;
        foreach ($cms as $cmid => $cm) {
            $cms[$cmid]['previouscmid'] = $previous;
            if ($cm['completion'] > 0) {
                $previous = $cmid;
            }
        }
        // Delegated (subsection) sections are gated by their subsection activity.
        $subsectioncms = [];
        foreach ($cms as $cm) {
            if ($cm['modname'] === 'subsection') {
                $subsectioncms[$cm['instance']] = $cm['id'];
            }
        }
        foreach ($sections as $id => $section) {
            $sections[$id]['parentcmid'] = $section['component'] === 'mod_subsection'
                ? ($subsectioncms[$section['itemid']] ?? null) : null;
        }
        $groupinggroups = [];
        $rows = $DB->get_records_sql(
            "SELECT gg.id, gg.groupingid, gg.groupid
               FROM {groupings_groups} gg
               JOIN {groupings} g ON g.id = gg.groupingid
              WHERE g.courseid = :courseid",
            ['courseid' => $courseid]
        );
        foreach ($rows as $row) {
            $groupinggroups[(int) $row->groupingid][] = (int) $row->groupid;
        }
        // All criteria types and their aggregation through core's completion API (#46).
        $completion = completion_model::load($courseid);
        $meta = course_meta::load($courseid);
        return new self(
            $courseid,
            $cms,
            $sections,
            $meta,
            $groupinggroups,
            $completion->activity_cmids(),
            $meta->revision,
            $completion
        );
    }

    /**
     * Groupings a set of groups belongs to (groupings derive from groups, issue #63/#66).
     *
     * @param int[] $groupids Group ids.
     * @return int[]
     */
    public function derive_groupings(array $groupids): array {
        $set = array_flip(array_map('intval', $groupids));
        $out = [];
        foreach ($this->groupinggroups as $groupingid => $members) {
            foreach ($members as $groupid) {
                if (isset($set[$groupid])) {
                    $out[] = (int) $groupingid;
                    break;
                }
            }
        }
        sort($out);
        return $out;
    }

    /**
     * Evaluation context of an activity for the condition evaluator.
     *
     * @param int $cmid Course module id.
     * @return array
     */
    public function context_for(int $cmid): array {
        $cm = $this->cms[$cmid] ?? null;
        return [
            'groupingid' => $cm ? (int) $cm['groupingid'] : 0,
            'previouscmid' => $cm ? $cm['previouscmid'] : null,
        ];
    }

    /**
     * Section context: core resolves "previous activity" for sections from the section start.
     *
     * @param int $sectionid Section id.
     * @return array
     */
    public function context_for_section(int $sectionid): array {
        $previous = null;
        $target = $this->sections[$sectionid]['sectionnum'] ?? PHP_INT_MAX;
        foreach ($this->cms as $cm) {
            if (($this->sections[$cm['sectionid']]['sectionnum'] ?? -1) >= $target) {
                break;
            }
            if ($cm['completion'] > 0) {
                $previous = $cm['id'];
            }
        }
        return ['groupingid' => 0, 'previouscmid' => $previous];
    }
}
