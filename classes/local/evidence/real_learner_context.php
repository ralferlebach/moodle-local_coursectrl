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

use local_coursectrl\local\provider\availability_provider;
use local_coursectrl\local\provider\completion_provider;
use local_coursectrl\local\provider\core_availability_provider;
use local_coursectrl\local\provider\core_completion_provider;
use local_coursectrl\local\provider\core_grade_provider;
use local_coursectrl\local\provider\grade_provider;
use local_coursectrl\local\simulation\learner_state;

/**
 * Real data of one learner, read only through Moodle core APIs (issue #70).
 *
 * Access, completion and grades come from the read-only providers in local\provider (#51), groups
 * from groups_get_user_groups(). Activities the learner cannot see on the course page are
 * excluded. A grade hidden from the learner never enters the state, and neither does a completion
 * result that depends on it: everything derived from this context is therefore the same whether
 * the hidden grade passes or fails (#47). Only core's own access decision can still depend on it.
 *
 * Nothing is cached beyond this object, i.e. beyond one request and one user.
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

    /** @var array<int, bool|null> cmid => pass grade reached, as core decides it. */
    private array $passed = [];

    /** @var bool[] Course module id => visible grade is locked. */
    private array $locked = [];

    /**
     * Constructor: loads everything once (stable time base, batched reads).
     *
     * @param course_structure $structure Course structure.
     * @param int $userid Learner.
     * @param int|null $now Time base (default: now).
     * @param grade_provider|null $grades Grade source (default: core gradebook).
     * @param completion_provider|null $completion Completion source (default: core).
     * @param availability_provider|null $availability Access source (default: core).
     */
    public function __construct(
        course_structure $structure,
        int $userid,
        ?int $now = null,
        ?grade_provider $grades = null,
        ?completion_provider $completion = null,
        ?availability_provider $availability = null
    ) {
        $this->userid = $userid;
        $now = $now ?? time();
        $courseid = $structure->courseid;
        $meta = $structure->meta;
        $this->access = array_intersect_key(
            ($availability ?? new core_availability_provider())->get_access($courseid, $userid),
            $structure->cms
        );

        $facts = ($grades ?? new core_grade_provider())->get_facts($meta, $userid, $now);
        $itemgrades = [];
        $undiscloseditems = [];
        foreach ($facts as $itemid => $fact) {
            if ($fact['status'] === grade_provider::UNDISCLOSED) {
                $undiscloseditems[] = $itemid;
            } else if ($fact['pct'] !== null) {
                $itemgrades[$itemid] = $fact['pct'];
            }
        }
        $cmgrades = [];
        foreach ($meta->gradeinfobycmid as $cmid => $info) {
            $fact = $facts[$info['gradeitemid']];
            $this->hiddengrades[$cmid] = $fact['status'] === grade_provider::UNDISCLOSED;
            $this->passed[$cmid] = $fact['passed'];
            $this->locked[$cmid] = !empty($fact['locked']) && !$this->hiddengrades[$cmid];
            if ($fact['pct'] !== null) {
                $cmgrades[$cmid] = round($fact['pct'], 5);
            }
        }

        $completions = [];
        $undisclosedcms = [];
        $states = ($completion ?? new core_completion_provider())->get_activity_states($courseid, $userid);
        foreach (array_intersect_key($states, $structure->cms) as $cmid => $state) {
            $needspass = !empty($meta->gradeinfobycmid[$cmid]['completionpassgrade']);
            if (!empty($this->hiddengrades[$cmid]) && ($needspass || $state >= COMPLETION_COMPLETE_PASS)) {
                // Passed, failed or "not yet" would tell the hidden grade.
                $undisclosedcms[] = $cmid;
                continue;
            }
            // COMPLETION_COMPLETE_FAIL_HIDDEN of a grade this user may see is a plain fail.
            $completions[$cmid] = $state === COMPLETION_COMPLETE_FAIL_HIDDEN ? COMPLETION_COMPLETE_FAIL : $state;
        }

        $usergroups = groups_get_user_groups($courseid, $userid);
        $groupids = array_map('intval', $usergroups[0] ?? []);
        $groupingids = array_values(array_filter(array_map('intval', array_keys($usergroups)), fn($id) => $id > 0));
        $this->state = new learner_state(
            $now,
            $completions,
            $groupids,
            $groupingids,
            $cmgrades,
            has_capability('moodle/site:accessallgroups', \context_course::instance($courseid), $userid),
            $itemgrades,
            $undisclosedcms,
            $undiscloseditems
        );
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
     * Visible grade that is locked; the lock of a hidden grade is not used, it would be a hint.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function is_grade_locked(int $cmid): bool {
        return !empty($this->locked[$cmid]);
    }

    /**
     * Pass result as core's completion decides it: absolute grade against the pass grade.
     *
     * @param int $cmid Course module id.
     * @return bool|null
     */
    public function has_passed_grade(int $cmid): ?bool {
        return $this->passed[$cmid] ?? null;
    }

    /**
     * Real attempts come from the recovery providers, nothing is assumed.
     *
     * @param int $cmid Course module id.
     * @return int|null
     */
    public function get_assumed_attempts(int $cmid): ?int {
        return null;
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
