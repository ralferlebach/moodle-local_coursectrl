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
 * Badges as milestones (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner\signals;

use local_coursectrl\local\contract\learner_signal_provider;

/**
 * Active course badges that are awarded for completing activities and not issued yet. Whether the
 * badge can still be reached is checked by the caller with the evidence graph ("requires").
 */
final class badge_signals implements learner_signal_provider {
    /**
     * Whether badges are enabled on this site.
     *
     * @return bool
     */
    public static function is_available(): bool {
        global $CFG;
        return !empty($CFG->enablebadges) && !empty($CFG->badges_allowcoursebadges);
    }

    /**
     * Milestone signals.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities.
     * @param int $now Time base; badges that expired are left out.
     * @return array[]
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/badgeslib.php');
        $context = \context_course::instance($courseid);
        if (!has_capability('moodle/badges:viewbadges', $context, $userid)) {
            return [];
        }
        $rows = $DB->get_records_sql(
            "SELECT p.id, b.id AS badgeid, b.name AS badgename, c.method, p.name
               FROM {badge} b
               JOIN {badge_criteria} c ON c.badgeid = b.id AND c.criteriatype = :activity
               JOIN {badge_criteria_param} p ON p.critid = c.id
              WHERE b.courseid = :courseid AND b.status IN (:active, :activelocked)
                    AND (b.expiredate IS NULL OR b.expiredate > :now)
                    AND NOT EXISTS (SELECT 1 FROM {badge_issued} i WHERE i.badgeid = b.id AND i.userid = :userid)
           ORDER BY p.id",
            ['activity' => BADGE_CRITERIA_TYPE_ACTIVITY, 'courseid' => $courseid, 'active' => BADGE_STATUS_ACTIVE,
                'activelocked' => BADGE_STATUS_ACTIVE_LOCKED, 'now' => $now, 'userid' => $userid]
        );
        $badges = [];
        foreach ($rows as $row) {
            // Parameters are named module_<cmid> (and bydate_<cmid> for a limit).
            if (preg_match('/^module_(\d+)$/', $row->name, $match)) {
                $name = format_string($row->badgename, true, ['context' => $context, 'escape' => false]);
                $badges[(int) $row->badgeid]['name'] = $name;
                $badges[(int) $row->badgeid]['all'] = (int) $row->method === BADGE_CRITERIA_AGGREGATION_ALL;
                $badges[(int) $row->badgeid]['cmids'][] = (int) $match[1];
            }
        }
        $signals = [];
        foreach ($badges as $badge) {
            foreach (array_intersect($badge['cmids'], $cmids) as $cmid) {
                $signals[] = ['cmid' => $cmid, 'type' => self::TYPE_MILESTONE, 'label' => $badge['name'],
                    'confidence' => 'high', 'requires' => $badge['all'] ? array_values(array_diff($badge['cmids'], [$cmid])) : []];
            }
        }
        return $signals;
    }
}
