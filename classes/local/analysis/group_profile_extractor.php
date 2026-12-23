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
 * Group profile extractor for the Course Control Hub simulation engine.
 *
 * Analyses the availability conditions of all course modules and the
 * grouping structure of the course to derive the set of meaningful learner
 * group profiles that should be simulated.
 *
 * Profiles are the possible group memberships of a learner, as far as the
 * availability conditions can tell them apart:
 *
 *  1. Collect the groups referenced by group conditions, the groupings referenced
 *     by grouping conditions and activity groupings, and "any group" conditions.
 *  2. Load every (group, grouping) membership of those groups and groupings. A
 *     group may belong to several groupings; every pair is kept (#65).
 *  3. Fold interchangeable groups: groups that are not referenced by id and belong
 *     to the same set of referenced groupings evaluate identically, so one
 *     representative per class suffices.
 *  4. Enumerate memberships as subsets of the representatives, smallest first:
 *     no group, every single group, then two groups (also two of one grouping),
 *     and so on. Learners in several groups are covered, not only one group per
 *     grouping.
 *  5. When the subsets exceed the cap, the set is truncated and flagged; callers
 *     must then not claim that something is impossible for everybody.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

use local_coursectrl\local\entity\cm_item;

/**
 * Derives the set of meaningful learner group profiles for a course.
 */
class group_profile_extractor {
    /** @var string Label code of the profile without groups; shown through a language string. */
    public const NO_GROUPS = 'nogroups';

    /** @var int Maximum number of profiles to return as a safety cap. */
    private int $maxprofiles;

    /** @var bool Whether the last extract() hit the cap (coverage incomplete, issue #71). */
    private bool $truncated = false;

    /**
     * Whether the last extract() returned fewer profiles than exist.
     *
     * A capped profile set must never support a hard "unreachable for everybody" claim.
     *
     * @return bool
     */
    public function is_truncated(): bool {
        return $this->truncated;
    }

    /**
     * Constructor.
     *
     * @param int $maxprofiles Maximum profiles to return (default 64).
     */
    public function __construct(int $maxprofiles = 64) {
        $this->maxprofiles = max(1, $maxprofiles);
    }

    /**
     * Extract valid learner group profiles for a course.
     *
     * Each profile is an array with keys:
     *   groupids    — int[] group ids the learner belongs to.
     *   groupingids — int[] grouping ids derived from those groups.
     *   label       — string human-readable label for the profile.
     *
     * The first profile is always the no-group profile (groupids=[]).
     *
     * @param int       $courseid    Course id.
     * @param cm_item[] $cms         Course modules keyed by cmid.
     * @param string[] $sectiontrees Availability JSON of the sections: they gate their activities.
     * @return array[] List of profile arrays.
     */
    public function extract(int $courseid, array $cms, array $sectiontrees = []): array {
        global $DB;
        $this->truncated = false;
        $trees = [];
        foreach (array_merge(array_map(fn ($cm) => $cm->availability, array_values($cms)), $sectiontrees) as $json) {
            $tree = empty($json) ? null : json_decode($json, true);
            if (is_array($tree)) {
                $trees[] = $tree;
            }
        }

        // Step 1: collect all group ids referenced in any availability tree, including the
        // groups behind grouping conditions and one group for "any group" conditions (#65).
        $referencedgroups = $this->collect_referenced_groups($trees);
        [$groupingids, $anygroup] = $this->collect_grouping_refs($trees, $cms);
        if (!empty($groupingids)) {
            [$gsql, $gparams] = $DB->get_in_or_equal($groupingids, SQL_PARAMS_NAMED);
            $referencedgroups = array_merge($referencedgroups, array_map(
                'intval',
                $DB->get_fieldset_select('groupings_groups', 'groupid', "groupingid $gsql", $gparams)
            ));
        }
        if ($anygroup && empty($referencedgroups)) {
            $first = $DB->get_field_sql('SELECT MIN(id) FROM {groups} WHERE courseid = ?', [$courseid]);
            if ($first) {
                $referencedgroups[] = (int) $first;
            }
        }
        $referencedgroups = array_values(array_unique($referencedgroups));

        if (empty($referencedgroups)) {
            // No group conditions in this course — only the no-group profile.
            return [['groupids' => [], 'groupingids' => [], 'label' => self::NO_GROUPS]];
        }

        // Step 2: every (group, grouping) membership of the referenced groups and groupings.
        // A recordset keeps every pair: one group may belong to several groupings (#65).
        $directgroups = array_values(array_unique($this->collect_referenced_groups($trees)));
        $groupingof = [];
        $where = [];
        $params = ['courseid' => $courseid];
        [$dsql, $dparams] = $DB->get_in_or_equal($referencedgroups, SQL_PARAMS_NAMED, 'dg');
        $where[] = "gg.groupid $dsql";
        $params += $dparams;
        if (!empty($groupingids)) {
            [$gsql, $gparams] = $DB->get_in_or_equal($groupingids, SQL_PARAMS_NAMED, 'rg');
            $where[] = "gg.groupingid $gsql";
            $params += $gparams;
        }
        $rs = $DB->get_recordset_sql(
            "SELECT gg.id, gg.groupid, gg.groupingid
               FROM {groupings_groups} gg
               JOIN {groups} g ON g.id = gg.groupid
              WHERE g.courseid = :courseid
                AND (" . implode(' OR ', $where) . ")
           ORDER BY gg.groupid, gg.groupingid",
            $params
        );
        foreach ($rs as $row) {
            $groupingof[(int) $row->groupid][(int) $row->groupingid] = (int) $row->groupingid;
        }
        $rs->close();

        // Step 3: candidate groups and their equivalence classes.
        $candidates = $referencedgroups;
        foreach ($groupingof as $gid => $giids) {
            if (array_intersect($giids, $groupingids)) {
                $candidates[] = (int) $gid;
            }
        }
        $candidates = array_values(array_unique($candidates));
        sort($candidates);
        $classes = [];
        foreach ($candidates as $gid) {
            $refgroupings = array_values(array_intersect($groupingof[$gid] ?? [], $groupingids));
            sort($refgroupings);
            $key = in_array($gid, $directgroups, true) ? 'g' . $gid : 's' . implode(',', $refgroupings);
            if (!isset($classes[$key])) {
                $classes[$key] = $gid;
            }
        }
        $reps = array_values($classes);
        sort($reps);

        // Step 4/5: subsets of the representatives, smallest first, capped.
        $profiles = [['groupids' => [], 'groupingids' => [], 'label' => self::NO_GROUPS]];
        $resolver = new group_resolver($courseid);
        $total = count($reps) >= 31 ? PHP_INT_MAX : (1 << count($reps));
        foreach ($this->subsets_by_size($reps, $this->maxprofiles - 1) as $groupids) {
            $profiles[] = [
                'groupids'    => $groupids,
                'groupingids' => $resolver->derive_grouping_ids($groupids),
                'label'       => implode('+', $groupids),
            ];
        }
        $this->truncated = count($profiles) < $total;

        return $profiles;
    }

    /**
     * Non-empty subsets of a list, by increasing size, at most $limit of them.
     *
     * @param int[] $items Items.
     * @param int   $limit Maximum number of subsets.
     * @return int[][]
     */
    private function subsets_by_size(array $items, int $limit): array {
        $result = [];
        $n = count($items);
        for ($size = 1; $size <= $n && count($result) < $limit; $size++) {
            $indices = range(0, $size - 1);
            while (true) {
                $result[] = array_map(fn ($i) => $items[$i], $indices);
                if (count($result) >= $limit) {
                    break;
                }
                // Next combination of $size indices out of $n.
                $pos = $size - 1;
                while ($pos >= 0 && $indices[$pos] === $n - $size + $pos) {
                    $pos--;
                }
                if ($pos < 0) {
                    break;
                }
                $indices[$pos]++;
                for ($j = $pos + 1; $j < $size; $j++) {
                    $indices[$j] = $indices[$j - 1] + 1;
                }
            }
        }
        return $result;
    }

    /**
     * Collect all group ids referenced in any availability tree.
     *
     * @param array[] $trees Decoded availability trees.
     * @return int[] Unique group ids found in availability conditions.
     */
    private function collect_referenced_groups(array $trees): array {
        $groupids = [];
        foreach ($trees as $tree) {
            $this->collect_groups_from_node($tree, $groupids);
        }
        return array_values(array_unique($groupids));
    }

    /**
     * Grouping ids of grouping conditions and whether any "any group" condition exists.
     *
     * @param array[] $trees Decoded availability trees.
     * @param cm_item[] $cms Course modules, for their own groupings.
     * @return array
     */
    private function collect_grouping_refs(array $trees, array $cms): array {
        $groupingids = [];
        $any = false;
        $walk = function (array $node) use (&$walk, &$groupingids, &$any): void {
            $type = $node['type'] ?? null;
            if ($type === 'grouping' && (int) ($node['id'] ?? 0) > 0) {
                $groupingids[] = (int) $node['id'];
            } else if ($type === 'group' && (int) ($node['id'] ?? 0) === 0) {
                $any = true;
            }
            foreach ($node['c'] ?? [] as $child) {
                if (is_array($child)) {
                    $walk($child);
                }
            }
        };
        array_walk($trees, fn (array $tree) => $walk($tree));
        foreach ($cms as $cm) {
            if (!empty($cm->groupingid)) {
                $groupingids[] = (int) $cm->groupingid;
            }
        }
        return [array_values(array_unique($groupingids)), $any];
    }

    /**
     * Recursively extract group ids from an availability condition node.
     *
     * @param array $node     Decoded availability node.
     * @param int[] $groupids Accumulator (modified in place).
     * @return void
     */
    private function collect_groups_from_node(array $node, array &$groupids): void {
        if (isset($node['type']) && $node['type'] === 'group') {
            $gid = (int) ($node['id'] ?? 0);
            if ($gid > 0) {
                $groupids[] = $gid;
            }
            return;
        }
        foreach ($node['c'] ?? [] as $child) {
            $this->collect_groups_from_node($child, $groupids);
        }
    }
}
