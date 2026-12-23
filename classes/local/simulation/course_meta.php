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

namespace local_coursectrl\local\simulation;

use local_coursectrl\local\analysis\group_resolver;

/**
 * Course-wide simulation metadata, loaded once per request with batch queries.
 *
 * One source for the per-activity state meta (completion, grade, pass grade, completion
 * requiring a pass), the grade item map of the rule engine and the course revision. It
 * replaces the separate, slightly different queries in checks.php and simulation_page.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class course_meta {
    /** @var int Course id. */
    public readonly int $courseid;

    /** @var array<int, array> cmid => state meta for simulation_state_model. */
    public readonly array $cmmeta;

    /** @var array<int, array> grade item id => the same, cmid null for other items. */
    public readonly array $gradeitemmap;

    /** @var array<int, array> cmid => main item: gradeitemid, grademin, grademax, gradepass, completionpassgrade. */
    public readonly array $gradeinfobycmid;

    /** @var int[] Group ids of the course. */
    public readonly array $groupids;

    /** @var int[] Grouping ids of the course. */
    public readonly array $groupingids;

    /** @var string Structure revision (course cacherev). */
    public readonly string $revision;

    /** @var array<int, int[]> Grouping id => group ids (groupings derive from groups). */
    public readonly array $groupinggroups;

    /** @var array<int, array> Every grade item of the course by id (course, category and module items, #47). */
    public readonly array $gradeitems;

    /** @var array<int, int[]> Grade item ids per cmid in item-number order. */
    public readonly array $gradeitemsbycmid;

    /** @var int Course total grade item id (0 when the course has none yet). */
    public readonly int $courseitemid;

    /**
     * Constructor.
     *
     * @param int $courseid Course id.
     * @param array $cmmeta State meta per cmid.
     * @param array $gradeitemmap Grade item map.
     * @param array $gradeinfobycmid Grade info per cmid.
     * @param int[] $groupids Group ids.
     * @param int[] $groupingids Grouping ids.
     * @param string $revision Structure revision.
     * @param array $groupinggroups Grouping id => group ids.
     * @param array $gradeitems Every grade item by id.
     * @param array $gradeitemsbycmid Grade item ids per cmid.
     * @param int $courseitemid Course total item id.
     */
    public function __construct(
        int $courseid,
        array $cmmeta,
        array $gradeitemmap,
        array $gradeinfobycmid,
        array $groupids,
        array $groupingids,
        string $revision,
        array $groupinggroups = [],
        array $gradeitems = [],
        array $gradeitemsbycmid = [],
        int $courseitemid = 0
    ) {
        $this->gradeitems = $gradeitems;
        $this->gradeitemsbycmid = $gradeitemsbycmid;
        $this->courseitemid = $courseitemid;
        $this->courseid = $courseid;
        $this->cmmeta = $cmmeta;
        $this->gradeitemmap = $gradeitemmap;
        $this->gradeinfobycmid = $gradeinfobycmid;
        $this->groupids = $groupids;
        $this->groupingids = $groupingids;
        $this->revision = $revision;
        $this->groupinggroups = $groupinggroups;
    }

    /**
     * Load the metadata of a course (two queries plus cached group lookups).
     *
     * @param int $courseid Course id.
     * @return self
     */
    public static function load(int $courseid): self {
        global $DB;
        $cms = $DB->get_records(
            'course_modules',
            ['course' => $courseid],
            '',
            'id, completion, completionpassgrade, completiongradeitemnumber'
        );
        // One model for every grade item of the course: course, category and all module items (#47).
        $allitems = $DB->get_records_sql(
            "SELECT gi.id, gi.itemtype, gi.itemmodule, gi.iteminstance, gi.itemnumber, gi.gradetype, gi.scaleid,
                    gi.grademin, gi.grademax, gi.gradepass, gi.hidden, gi.locked, cm.id AS cmid
               FROM {grade_items} gi
          LEFT JOIN {modules} m ON m.name = gi.itemmodule AND gi.itemtype = 'mod'
          LEFT JOIN {course_modules} cm ON cm.module = m.id AND cm.instance = gi.iteminstance AND cm.course = gi.courseid
              WHERE gi.courseid = :courseid
           ORDER BY gi.itemnumber, gi.id",
            ['courseid' => $courseid]
        );
        $gradeitems = [];
        $gradeitemsbycmid = [];
        $courseitemid = 0;
        foreach ($allitems as $item) {
            $itemcmid = $item->cmid !== null ? (int) $item->cmid : null;
            $gradeitems[(int) $item->id] = [
                'gradeitemid' => (int) $item->id,
                'itemtype' => (string) $item->itemtype,
                'cmid' => $itemcmid,
                'itemnumber' => (int) $item->itemnumber,
                'gradetype' => (int) $item->gradetype,
                'scaleid' => (int) $item->scaleid,
                'grademin' => (float) $item->grademin,
                'grademax' => (float) $item->grademax,
                'gradepass' => (float) $item->gradepass,
                'hidden' => (int) $item->hidden,
                'locked' => (int) $item->locked,
            ];
            if ($itemcmid !== null) {
                $gradeitemsbycmid[$itemcmid][] = (int) $item->id;
            }
            if ($item->itemtype === 'course') {
                $courseitemid = (int) $item->id;
            }
        }
        // Views on that model for the simulation, which assumes one grade per activity.
        $gradeitemmap = [];
        $gradeinfobycmid = [];
        foreach ($gradeitemsbycmid as $cmid => $itemids) {
            $mainid = self::main_item($itemids, $gradeitems, $cms[$cmid]->completiongradeitemnumber ?? null);
            foreach ($itemids as $itemid) {
                $item = $gradeitems[$itemid];
                $info = [
                    'gradeitemid' => $itemid,
                    'cmid' => $cmid,
                    'grademin' => $item['grademin'],
                    'grademax' => $item['grademax'],
                    'gradepass' => $item['gradepass'],
                    'completionpassgrade' => !empty($cms[$cmid]->completionpassgrade),
                ];
                if ($itemid === $mainid) {
                    $gradeitemmap[$itemid] = $info;
                    $gradeinfobycmid[$cmid] = $info;
                } else {
                    // Other items (e.g. workshop assessment) are not simulated per activity: a
                    // condition on them is unknown instead of borrowing the main grade.
                    $gradeitemmap[$itemid] = ['cmid' => null] + $info;
                }
            }
        }
        $cmmeta = [];
        foreach ($cms as $cm) {
            $cmmeta[(int) $cm->id] = self::meta_for(
                (int) $cm->completion,
                $gradeinfobycmid[(int) $cm->id] ?? null
            );
        }
        $resolver = new group_resolver($courseid);
        $groupids = $resolver->get_group_ids();
        $groupingids = $resolver->get_grouping_ids();
        $groupinggroups = $resolver->get_grouping_groups();
        $revision = (string) $DB->get_field('course', 'cacherev', ['id' => $courseid]);
        return new self(
            $courseid,
            $cmmeta,
            $gradeitemmap,
            $gradeinfobycmid,
            $groupids,
            $groupingids,
            $revision,
            $groupinggroups,
            $gradeitems,
            $gradeitemsbycmid,
            $courseitemid
        );
    }

    /**
     * The grade item an activity is judged by.
     *
     * The item its completion setting names, otherwise the first one. Items without a value or
     * scale (grading switched off, feedback only) do not grade the activity.
     *
     * @param int[] $itemids Items of the activity in item-number order.
     * @param array[] $gradeitems All items by id.
     * @param int|string|null $itemnumber course_modules.completiongradeitemnumber.
     * @return int|null Item id.
     */
    private static function main_item(array $itemids, array $gradeitems, $itemnumber): ?int {
        global $CFG;
        require_once($CFG->libdir . '/grade/constants.php');
        $graded = array_values(array_filter(
            $itemids,
            fn ($id) => in_array($gradeitems[$id]['gradetype'], [GRADE_TYPE_VALUE, GRADE_TYPE_SCALE], true)
        ));
        foreach ($graded as $id) {
            if ($itemnumber !== null && $gradeitems[$id]['itemnumber'] === (int) $itemnumber) {
                return $id;
            }
        }
        return $graded[0] ?? null;
    }

    /**
     * Build the state meta of one activity.
     *
     * @param int $completion course_modules.completion.
     * @param array|null $gradeinfo Grade info or null without grade item.
     * @return array
     */
    public static function meta_for(int $completion, ?array $gradeinfo): array {
        $grademax = $gradeinfo ? (float) $gradeinfo['grademax'] : 0.0;
        $gradepass = $gradeinfo ? (float) $gradeinfo['gradepass'] : 0.0;
        $grademin = $gradeinfo ? (float) ($gradeinfo['grademin'] ?? 0.0) : 0.0;
        $gradeenabled = $gradeinfo !== null && $grademax > $grademin;
        $haspass = $gradeenabled && $gradepass > 0.0;
        return simulation_state_model::meta([
            'completion_enabled' => $completion > 0,
            'grade_enabled' => $gradeenabled,
            'has_pass_grade' => $haspass,
            'gradepass_pct' => $haspass ? round(($gradepass - $grademin) / ($grademax - $grademin) * 100.0, 1) : 0.0,
            'requires_pass' => $haspass && $completion > 0 && !empty($gradeinfo['completionpassgrade']),
        ]);
    }
}
