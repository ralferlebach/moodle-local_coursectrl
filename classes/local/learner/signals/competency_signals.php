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
 * Goals from the competencies of the course (Learn Tip #3, #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner\signals;

use core_competency\course_module_competency;
use core_competency\user_competency_course;
use local_coursectrl\local\contract\learner_signal_provider;

/**
 * Activities linked to a competency of the course that the learner has not reached yet.
 */
final class competency_signals implements learner_signal_provider {
    /**
     * Whether competencies are enabled on this site.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return \core_competency\api::is_enabled();
    }

    /**
     * Goal signals.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities.
     * @param int $now Time base (not used).
     * @return array[]
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array {
        global $DB;
        $context = \context_course::instance($courseid);
        if (!$cmids || !has_capability('moodle/competency:coursecompetencyview', $context, $userid)) {
            return [];
        }
        $competencies = [];
        foreach (\core_competency\course_competency::list_competencies($courseid) as $competency) {
            $competencies[(int) $competency->get('id')] = format_string(
                $competency->get('shortname'),
                true,
                ['context' => $context, 'escape' => false]
            );
        }
        if (!$competencies) {
            return [];
        }
        $reached = [];
        foreach (user_competency_course::get_records(['userid' => $userid, 'courseid' => $courseid]) as $record) {
            if ($record->get('proficiency')) {
                $reached[(int) $record->get('competencyid')] = true;
            }
        }
        [$insql, $params] = $DB->get_in_or_equal($cmids, SQL_PARAMS_NAMED);
        $signals = [];
        foreach (course_module_competency::get_records_select("cmid $insql", $params, 'cmid, sortorder') as $link) {
            $id = (int) $link->get('competencyid');
            if (isset($competencies[$id]) && !isset($reached[$id])) {
                $signals[] = ['cmid' => (int) $link->get('cmid'), 'type' => self::TYPE_GOAL, 'goalid' => $id,
                    'label' => $competencies[$id], 'confidence' => 'high'];
            }
        }
        return $signals;
    }
}
