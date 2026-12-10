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

use local_coursectrl\local\contract\batch_attempts_provider;
use local_coursectrl\local\simulation\learner_state;

/**
 * Real data of one learner, read only through Moodle core APIs (issue #70).
 *
 * Access comes from core (cm_info::uservisible / available), completion from completion_info,
 * grades from the gradebook, groups from groups_get_user_groups(). Activities the learner
 * cannot see on the course page are excluded, and grades hidden from the learner are never
 * exposed (they are used internally only where core itself uses them for availability).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class real_learner_context implements learner_context {
    /** @var int User id. */
    private int $userid;

    /** @var learner_state State built from core data. */
    private learner_state $state;

    /** @var array<int, array> cmid => core access. */
    private array $access = [];

    /** @var array<int, bool> cmid => grade hidden from the learner. */
    private array $hiddengrades = [];

    /** @var array<int, int|null> Attempts used, filled lazily by recovery providers. */
    private array $attempts = [];

    /** @var array<int, string> cmid => module name, for batched attempt reads. */
    private array $modnames = [];

    /** @var array<string, bool> Module names whose attempts were read in one batch. */
    private array $prefetched = [];

    /**
     * Constructor: loads everything once (stable time base, batched reads).
     *
     * @param course_structure $structure Course structure.
     * @param int $userid Learner.
     * @param int|null $now Time base (default: now).
     */
    public function __construct(course_structure $structure, int $userid, ?int $now = null) {
        global $DB;
        $this->userid = $userid;
        $courseid = $structure->courseid;
        foreach ($structure->cms as $cmid => $cm) {
            $this->modnames[(int) $cmid] = (string) $cm['modname'];
        }
        $course = get_course($courseid);
        $modinfo = get_fast_modinfo($course, $userid);
        $completion = new \completion_info($course);
        $completions = [];
        foreach ($modinfo->get_cms() as $cm) {
            $cmid = (int) $cm->id;
            if (!isset($structure->cms[$cmid])) {
                continue;
            }
            $this->access[$cmid] = [
                'accessible' => (bool) $cm->uservisible,
                'visible_on_page' => (bool) $cm->is_visible_on_course_page(),
            ];
            if ($completion->is_enabled($cm) != COMPLETION_TRACKING_NONE) {
                $data = $completion->get_data($cm, true, $userid);
                $completions[$cmid] = (int) $data->completionstate;
            }
        }

        $grades = [];
        $context = \context_course::instance($courseid);
        $canviewhidden = has_capability('moodle/grade:viewhidden', $context, $userid);
        $map = [];
        foreach ($structure->meta->gradeinfobycmid as $cmid => $info) {
            $map[(int) $info['gradeitemid']] = (int) $cmid;
        }
        if (!empty($map)) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($map), SQL_PARAMS_NAMED);
            $params['userid'] = $userid;
            $rows = $DB->get_records_sql(
                "SELECT gi.id, gi.grademin, gi.grademax, gi.hidden AS itemhidden, gg.finalgrade, gg.hidden AS gradehidden
                   FROM {grade_items} gi
                   JOIN {grade_grades} gg ON gg.itemid = gi.id AND gg.userid = :userid
                  WHERE gi.id $insql",
                $params
            );
            $now = $now ?? time();
            foreach ($rows as $row) {
                $cmid = $map[(int) $row->id];
                $hidden = self::is_hidden((int) $row->itemhidden, $now) || self::is_hidden((int) $row->gradehidden, $now);
                $this->hiddengrades[$cmid] = $hidden && !$canviewhidden;
                if ($row->finalgrade === null) {
                    continue;
                }
                $range = (float) $row->grademax - (float) $row->grademin;
                if ($range > 0) {
                    $grades[$cmid] = round(((float) $row->finalgrade - (float) $row->grademin) / $range * 100.0, 5);
                }
            }
        }

        // Every grade item of the learner, as core's grade condition computes it: the grade's own
        // raw minimum and maximum, the final grade (overrides included), no grade = not set (#47).
        $itemgrades = [];
        if (!empty($structure->meta->gradeitems)) {
            [$insql, $params] = $DB->get_in_or_equal(array_keys($structure->meta->gradeitems), SQL_PARAMS_NAMED);
            $params['userid'] = $userid;
            $rows = $DB->get_records_sql(
                "SELECT itemid, finalgrade, rawgrademin, rawgrademax
                   FROM {grade_grades}
                  WHERE userid = :userid AND itemid $insql",
                $params
            );
            foreach ($rows as $row) {
                if ($row->finalgrade !== null && (float) $row->rawgrademax !== (float) $row->rawgrademin) {
                    $itemgrades[(int) $row->itemid] = ((float) $row->finalgrade - (float) $row->rawgrademin) * 100
                        / ((float) $row->rawgrademax - (float) $row->rawgrademin);
                }
            }
        }

        $usergroups = groups_get_user_groups($courseid, $userid);
        $groupids = array_map('intval', $usergroups[0] ?? []);
        $groupingids = array_values(array_filter(array_map('intval', array_keys($usergroups)), fn($id) => $id > 0));
        $this->state = new learner_state(
            $now ?? time(),
            $completions,
            $groupids,
            $groupingids,
            $grades,
            has_capability('moodle/site:accessallgroups', $context, $userid),
            $itemgrades
        );
    }

    /**
     * Core "hidden" flag: 1 = hidden, > 1 = hidden until that time.
     *
     * @param int $hidden Flag.
     * @param int $now Time base.
     * @return bool
     */
    private static function is_hidden(int $hidden, int $now): bool {
        return $hidden === 1 || $hidden > $now;
    }

    /**
     * Scope.
     *
     * @return string
     */
    public function get_scope(): string {
        return self::SCOPE_REAL;
    }

    /**
     * State.
     *
     * @return learner_state
     */
    public function get_state(): learner_state {
        return $this->state;
    }

    /**
     * Core access.
     *
     * @param int $cmid Course module id.
     * @return array|null
     */
    public function get_core_access(int $cmid): ?array {
        return $this->access[$cmid] ?? null;
    }

    /**
     * Only activities the learner can see on the course page.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function includes_cm(int $cmid): bool {
        return !empty($this->access[$cmid]['visible_on_page']);
    }

    /**
     * Grade hidden from the learner.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function is_grade_hidden(int $cmid): bool {
        return !empty($this->hiddengrades[$cmid]);
    }

    /**
     * Attempts used, counted by the activity's recovery provider.
     *
     * @param int $cmid Course module id.
     * @return int|null
     */
    public function get_attempts_used(int $cmid): ?int {
        if (!array_key_exists($cmid, $this->attempts)) {
            $provider = recovery::provider_for_cmid($cmid);
            $modname = $this->modnames[$cmid] ?? '';
            if ($provider instanceof batch_attempts_provider && $modname !== '' && empty($this->prefetched[$modname])) {
                // One query for all activities of this module type instead of one per activity.
                $this->prefetched[$modname] = true;
                $cmids = array_keys(array_filter($this->modnames, fn ($name) => $name === $modname));
                foreach ($provider->count_attempts_batch($cmids, $this->userid) as $id => $count) {
                    $this->attempts[(int) $id] = (int) $count;
                }
            }
            if (!array_key_exists($cmid, $this->attempts)) {
                $this->attempts[$cmid] = $provider ? $provider->count_attempts($cmid, $this->userid) : null;
            }
        }
        return $this->attempts[$cmid];
    }

    /**
     * The real context has no label.
     *
     * @return string
     */
    public function get_label(): string {
        return '';
    }

    /**
     * User id (kept inside the context; not part of exported evidence).
     *
     * @return int
     */
    public function get_userid(): int {
        return $this->userid;
    }
}
