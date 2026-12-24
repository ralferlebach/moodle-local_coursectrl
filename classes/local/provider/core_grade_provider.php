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
 * Grades from the gradebook.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\provider;

use local_coursectrl\local\simulation\course_meta;

/**
 * Reads the final grades of the gradebook in one query and withholds hidden ones.
 *
 * The values equal grade_get_grades() and core's grade condition (compared in the tests); the
 * API itself is not called per activity because it would regrade and query per item.
 */
final class core_grade_provider implements grade_provider {
    /** @var float Core treats smaller pass grades as "none" (completion_info::internal_get_grade_state()). */
    private const NO_PASS_GRADE = 0.000009;

    /**
     * Grade facts of a learner for every grade item of the course.
     *
     * @param course_meta $meta Course metadata with the grade items.
     * @param int $userid Learner.
     * @param int $now Time base for "hidden until".
     * @return array[]
     */
    public function get_facts(course_meta $meta, int $userid, int $now): array {
        global $DB;
        $facts = array_fill_keys(array_keys($meta->gradeitems), ['status' => self::NONE, 'pct' => null, 'passed' => null,
            'locked' => false]);
        if (!$facts) {
            return [];
        }
        [$insql, $params] = $DB->get_in_or_equal(array_keys($facts), SQL_PARAMS_NAMED);
        $rows = $DB->get_records_sql(
            "SELECT itemid, finalgrade, rawgrademin, rawgrademax, hidden, locked
               FROM {grade_grades}
              WHERE userid = :userid AND itemid $insql",
            $params + ['userid' => $userid]
        );
        $viewhidden = has_capability('moodle/grade:viewhidden', \context_course::instance($meta->courseid), $userid);
        $withheld = false;
        foreach ($meta->gradeitems as $itemid => $item) {
            $facts[$itemid]['locked'] = !empty($item['locked']);
            // Withheld even without a grade: whether one exists is not disclosed either.
            if (!$viewhidden && self::is_hidden($item['hidden'], $now)) {
                $facts[$itemid]['status'] = self::UNDISCLOSED;
                $withheld = true;
            }
        }
        foreach ($rows as $row) {
            $item = $meta->gradeitems[(int) $row->itemid];
            if (!$viewhidden && self::is_hidden((int) $row->hidden, $now)) {
                $facts[(int) $row->itemid]['status'] = self::UNDISCLOSED;
                $withheld = true;
            }
            // As grade_grade::is_locked(): the lock of the item or of the single grade.
            $locked = !empty($item['locked']) || !empty($row->locked);
            $facts[(int) $row->itemid]['locked'] = $locked;
            if ($row->finalgrade === null || $facts[(int) $row->itemid]['status'] === self::UNDISCLOSED) {
                continue;
            }
            $range = (float) $row->rawgrademax - (float) $row->rawgrademin;
            $facts[(int) $row->itemid] = [
                'status' => self::GRADED,
                // As core's grade condition: the grade's own raw range, final grade with overrides.
                'pct' => $range != 0.0 ? ((float) $row->finalgrade - (float) $row->rawgrademin) * 100 / $range : null,
                'passed' => $item['gradepass'] > self::NO_PASS_GRADE ? (float) $row->finalgrade >= $item['gradepass'] : null,
                'locked' => $locked,
            ];
        }
        if ($withheld) {
            // Course and category totals contain the hidden grade, so they would reveal it.
            foreach ($meta->gradeitems as $itemid => $item) {
                if (in_array($item['itemtype'], ['course', 'category'], true)) {
                    $facts[$itemid] = ['status' => self::UNDISCLOSED, 'pct' => null, 'passed' => null, 'locked' => false];
                }
            }
        }
        return $facts;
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
}
