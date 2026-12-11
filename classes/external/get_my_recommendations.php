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
 * External function: get_my_recommendations.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_coursectrl\local\learner\learner_service;

/**
 * Read-only learner service: the current user's own progress and next step (local #61).
 *
 * There is no user id parameter: the function only ever answers for the calling user.
 */
class get_my_recommendations extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
        ]);
    }

    /**
     * Overview for the calling user.
     *
     * @param int $courseid Course id.
     * @return array
     */
    public static function execute(int $courseid): array {
        global $USER;
        ['courseid' => $courseid] = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid]);
        $context = \context_course::instance($courseid);
        self::validate_context($context);
        require_capability('local/coursectrl:viewownrecommendations', $context);
        $overview = (new learner_service())->get_overview($courseid, (int) $USER->id);
        // Optional values are omitted rather than returned as null.
        foreach (['tip', 'alternative'] as $key) {
            if ($overview[$key] === null) {
                unset($overview[$key]);
            } else if ($overview[$key]['deadline'] === null) {
                unset($overview[$key]['deadline']);
            }
        }
        foreach ($overview['activities'] as &$activity) {
            if ($activity['deadline'] === null) {
                unset($activity['deadline']);
            }
        }
        unset($activity);
        return $overview;
    }

    /**
     * Structure of one recommendation.
     *
     * @return external_single_structure
     */
    private static function tip_structure(): external_single_structure {
        return new external_single_structure([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'name' => new external_value(PARAM_TEXT, 'Activity name'),
            'url' => new external_value(PARAM_URL, 'Activity URL'),
            'reason' => new external_value(PARAM_ALPHANUMEXT, 'retry | criterion | due_soon | unlocks | next_in_course'),
            'deadline' => new external_value(PARAM_INT, 'Next deadline', VALUE_OPTIONAL),
            'unlocks' => new external_value(PARAM_INT, 'Activities this unlocks'),
        ], 'Recommendation', VALUE_OPTIONAL);
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'version' => new external_value(PARAM_INT, 'Response contract version'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'timegenerated' => new external_value(PARAM_INT, 'Time base'),
            'tip' => self::tip_structure(),
            'alternative' => self::tip_structure(),
            'activities' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'name' => new external_value(PARAM_TEXT, 'Activity name'),
                'modname' => new external_value(PARAM_PLUGIN, 'Module type'),
                'url' => new external_value(PARAM_URL, 'Activity URL'),
                'sectionnum' => new external_value(PARAM_INT, 'Section number'),
                'available' => new external_value(PARAM_BOOL, 'Accessible now'),
                'opens_later' => new external_value(PARAM_BOOL, 'Locked now, becomes accessible later'),
                'completion' => new external_value(
                    PARAM_ALPHANUMEXT,
                    'none | incomplete | complete | complete_pass | complete_fail'
                ),
                'grade' => new external_value(PARAM_ALPHANUMEXT, 'none | pending | passed | failed | graded | hidden'),
                'outcome' => new external_value(
                    PARAM_ALPHANUMEXT,
                    'succeeded | failed_recoverable | failed_final | pass_unknown | open'
                ),
                'deadline' => new external_value(PARAM_INT, 'Next deadline', VALUE_OPTIONAL),
            ])),
            'counts' => new external_single_structure([
                'total' => new external_value(PARAM_INT, 'Visible activities'),
                'succeeded' => new external_value(PARAM_INT, 'Completed successfully'),
                'open' => new external_value(PARAM_INT, 'Can be worked on now'),
                'locked' => new external_value(PARAM_INT, 'Not accessible now'),
            ]),
        ]);
    }
}
