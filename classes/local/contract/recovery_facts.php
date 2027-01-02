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
 * Value format of recovery_provider::get_recovery_facts().
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

/**
 * Builds the facts array of a recovery provider; every key is always present.
 */
final class recovery_facts {
    /** @var string Work is possible at the time base. */
    public const WINDOW_OPEN = 'open';

    /** @var string Work becomes possible later. */
    public const WINDOW_LATER = 'later';

    /** @var string The time for work is over; only a teacher can extend it. */
    public const WINDOW_CLOSED = 'closed';

    /**
     * Facts with defaults for everything not given.
     *
     *  - attempts_allowed (int|null): 0 = unlimited, null = the module gives no answer;
     *  - attempts_used (int|null): used-up attempts, null = not determined;
     *  - reopen (string): recovery_provider::REOPEN_*;
     *  - grade_method (string|null): highest, average, first, last;
     *  - window (string): WINDOW_*;
     *  - opens (int|null): when WINDOW_LATER ends;
     *  - can_continue (bool): a started or reopened attempt can be worked on;
     *  - open_task (bool): the learner has another own task here (e.g. a peer assessment);
     *  - deadline (int|null): the learner's own due date, with overrides and extensions; it may be
     *    earlier than the end of the window;
     *  - timelimit (int|null): seconds one attempt may take;
     *  - final_when_used (bool): whether "all attempts used" really ends the work.
     *
     * @param array $facts Known facts.
     * @return array
     */
    public static function make(array $facts): array {
        return $facts + [
            'attempts_allowed' => null,
            'attempts_used' => null,
            'reopen' => recovery_provider::REOPEN_NONE,
            'grade_method' => null,
            'window' => self::WINDOW_OPEN,
            'opens' => null,
            'can_continue' => false,
            'open_task' => false,
            'deadline' => null,
            'timelimit' => null,
            'final_when_used' => true,
        ];
    }

    /**
     * Window facts for a start and an end time.
     *
     * @param int|string|null $from Start, 0 or null = none.
     * @param int|string|null $to End, 0 or null = none.
     * @param int $now Time base.
     * @return array window and opens.
     */
    public static function window($from, $to, int $now): array {
        if ((int) $to > 0 && (int) $to <= $now) {
            return ['window' => self::WINDOW_CLOSED, 'opens' => null];
        }
        if ((int) $from > $now) {
            return ['window' => self::WINDOW_LATER, 'opens' => (int) $from];
        }
        return ['window' => self::WINDOW_OPEN, 'opens' => null];
    }

    /**
     * Effective value of an overridable setting, as quiz and lesson combine overrides: the user's
     * own override wins, then the most generous group override, then the activity setting.
     *
     * @param object[] $overrides Override rows of the learner for one activity.
     * @param string $field Setting.
     * @param int $default Activity setting.
     * @param bool $earliest True: the smallest value is the most generous (start times). False: the
     *                       largest, with 0 = unlimited.
     * @return int
     */
    public static function effective(array $overrides, string $field, int $default, bool $earliest = false): int {
        $group = [];
        foreach ($overrides as $row) {
            if ($row->{$field} === null) {
                continue;
            }
            if (!empty($row->userid)) {
                return (int) $row->{$field};
            }
            $group[] = (int) $row->{$field};
        }
        if (!$group) {
            return $default;
        }
        return $earliest ? min($group) : (in_array(0, $group, true) ? 0 : max($group));
    }

    /**
     * Override rows of a learner per activity instance: own rows and rows of the learner's groups.
     *
     * @param string $table Override table with userid and groupid.
     * @param string $instancefield Instance column.
     * @param int[] $instanceids Instances.
     * @param int $courseid Course of the instances.
     * @param int $userid Learner.
     * @param string $sort Sort order.
     * @return array[] Instance id => rows.
     */
    public static function overrides(
        string $table,
        string $instancefield,
        array $instanceids,
        int $courseid,
        int $userid,
        string $sort = 'id'
    ): array {
        global $DB;
        if (!$instanceids) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal($instanceids, SQL_PARAMS_NAMED, 'i');
        $params['userid'] = $userid;
        $where = 'userid = :userid';
        $groups = groups_get_user_groups($courseid, $userid)[0] ?? [];
        if ($groups) {
            [$groupsql, $groupparams] = $DB->get_in_or_equal(array_values($groups), SQL_PARAMS_NAMED, 'g');
            $where = "userid = :userid OR groupid $groupsql";
            $params += $groupparams;
        }
        $result = [];
        foreach ($DB->get_records_select($table, "$instancefield $insql AND ($where)", $params, $sort) as $row) {
            $result[(int) $row->{$instancefield}][] = $row;
        }
        return $result;
    }
}
