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

    /** @var array<int, array> grade item id => ['cmid', 'grademax', 'gradepass', 'completionpassgrade']. */
    public readonly array $gradeitemmap;

    /** @var array<int, array> cmid => ['gradeitemid', 'grademax', 'gradepass', 'completionpassgrade']. */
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
     * Load the metadata of a course (three queries plus cached group lookups).
     *
     * @param int $courseid Course id.
     * @return self
     */
    public static function load(int $courseid): self {
        global $DB;
        $cms = $DB->get_records('course_modules', ['course' => $courseid], '', 'id, completion, completionpassgrade');
        $rows = $DB->get_records_sql(
            "SELECT gi.id, gi.grademax, gi.gradepass, gi.itemnumber, cm.id AS cmid
               FROM {grade_items} gi
               JOIN {modules} m ON m.name = gi.itemmodule
               JOIN {course_modules} cm ON cm.module = m.id
                                       AND cm.instance = gi.iteminstance
                                       AND cm.course = gi.courseid
              WHERE gi.courseid = :courseid AND gi.itemtype = 'mod'",
            ['courseid' => $courseid]
        );
        $gradeitemmap = [];
        $gradeinfobycmid = [];
        foreach ($rows as $row) {
            $cmid = (int) $row->cmid;
            $info = [
                'gradeitemid' => (int) $row->id,
                'cmid' => $cmid,
                'grademax' => (float) ($row->grademax ?? 100.0),
                'gradepass' => (float) ($row->gradepass ?? 0.0),
                'completionpassgrade' => !empty($cms[$cmid]->completionpassgrade),
            ];
            if ((int) $row->itemnumber !== 0) {
                // Secondary grade items (e.g. workshop assessment) are not simulated per activity:
                // a condition on them evaluates to unknown instead of borrowing the main grade.
                $gradeitemmap[(int) $row->id] = ['cmid' => null] + $info;
                continue;
            }
            $gradeitemmap[(int) $row->id] = $info;
            $gradeinfobycmid[$cmid] = $info;
        }
        // Every grade item of the course, including course, category and secondary module items,
        // and each activity's items in item-number order (#47). The maps above stay the per-activity
        // main item for the simulation.
        $gradeitems = [];
        $gradeitemsbycmid = [];
        $courseitemid = 0;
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
        $cmmeta = [];
        foreach ($cms as $cm) {
            $cmmeta[(int) $cm->id] = self::meta_for(
                (int) $cm->completion,
                $gradeinfobycmid[(int) $cm->id] ?? null
            );
        }
        $groupids = array_map('intval', array_keys(groups_get_all_groups($courseid)));
        $groupingids = array_map('intval', array_keys(groups_get_all_groupings($courseid)));
        $revision = (string) $DB->get_field('course', 'cacherev', ['id' => $courseid]);
        $groupinggroups = [];
        foreach ($groupingids as $groupingid) {
            $members = groups_get_all_groups($courseid, 0, $groupingid, 'g.id');
            $groupinggroups[$groupingid] = array_map('intval', array_keys($members));
        }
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
     * Build the state meta of one activity.
     *
     * @param int $completion course_modules.completion.
     * @param array|null $gradeinfo Grade info or null without grade item.
     * @return array
     */
    public static function meta_for(int $completion, ?array $gradeinfo): array {
        $grademax = $gradeinfo ? (float) $gradeinfo['grademax'] : 0.0;
        $gradepass = $gradeinfo ? (float) $gradeinfo['gradepass'] : 0.0;
        $gradeenabled = $gradeinfo !== null && $grademax > 0.0;
        $haspass = $gradeenabled && $gradepass > 0.0;
        return simulation_state_model::meta([
            'completion_enabled' => $completion > 0,
            'grade_enabled' => $gradeenabled,
            'has_pass_grade' => $haspass,
            'gradepass_pct' => $haspass ? round($gradepass / $grademax * 100.0, 1) : 0.0,
            'requires_pass' => $haspass && $completion > 0 && !empty($gradeinfo['completionpassgrade']),
        ]);
    }
}
