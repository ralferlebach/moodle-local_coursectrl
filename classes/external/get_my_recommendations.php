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
        return self::without_nulls((new learner_service())->get_overview($courseid, (int) $USER->id));
    }

    /**
     * Optional values are omitted rather than returned as null.
     *
     * @param array $data Data.
     * @return array
     */
    private static function without_nulls(array $data): array {
        $result = [];
        foreach ($data as $key => $value) {
            if ($value !== null) {
                $result[$key] = is_array($value) ? self::without_nulls($value) : $value;
            }
        }
        return $result;
    }

    /**
     * Structure of one recommendation.
     *
     * @param string $description Description.
     * @return external_single_structure
     */
    private static function tip_structure(string $description): external_single_structure {
        return new external_single_structure([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'name' => new external_value(PARAM_RAW, 'Activity name as plain text; escape it for display'),
            'modname' => new external_value(PARAM_PLUGIN, 'Module type'),
            'url' => new external_value(PARAM_URL, 'Activity URL'),
            'positionurl' => new external_value(PARAM_URL, 'Position in the course'),
            'reason' => new external_value(PARAM_ALPHANUMEXT, 'Code of the first reason'),
            'reasons' => new external_multiple_structure(new external_single_structure([
                'code' => new external_value(PARAM_ALPHANUMEXT, 'retry | due_soon | criterion | goal | learning_need | unlocks'
                    . ' | short_step | milestone | next_in_course'),
                'value' => new external_value(PARAM_INT, 'Deadline, number of activities, minutes, or 1 for a certain'
                    . ' learning need, depending on the code'),
                'label' => new external_value(PARAM_RAW, 'Name of the goal, badge or unlocked activity as plain text'),
            ]), 'At most two reasons, the strongest first'),
            'deadline' => new external_value(PARAM_INT, 'Next deadline', VALUE_OPTIONAL),
            'unlocks' => new external_value(PARAM_INT, 'Activities this unlocks'),
            'minutes' => new external_value(PARAM_INT, 'Time limit of the activity in minutes', VALUE_OPTIONAL),
            'certain' => new external_value(PARAM_BOOL, 'False when it is not known whether there is something to do'),
            'aside' => new external_value(PARAM_BOOL, 'Put aside by the learner for today'),
            'plan' => new external_single_structure([
                'days' => new external_value(PARAM_INT, 'Days until the deadline that suit the learner'),
                'date' => new external_value(PARAM_TEXT, 'Suggested day (Y-m-d)', VALUE_OPTIONAL),
                'conflict' => new external_value(
                    PARAM_ALPHANUMEXT,
                    'free_days | deadline_on_free_day',
                    VALUE_OPTIONAL
                ),
            ], 'Suggested day; the deadline itself never changes', VALUE_OPTIONAL),
            'ranking' => new external_multiple_structure(new external_single_structure([
                'signal' => new external_value(PARAM_ALPHANUMEXT, 'Ranking signal'),
                'points' => new external_value(PARAM_INT, 'Points of the signal'),
            ]), 'Why this order'),
            'reminder' => new external_single_structure([
                'status' => new external_value(PARAM_ALPHA, 'active | sent | done | gone'),
                'time' => new external_value(PARAM_INT, 'Planned time, or time of the message'),
            ], 'Reminder the learner set', VALUE_OPTIONAL),
        ], $description, VALUE_OPTIONAL);
    }

    /**
     * Structure of the learner status (#61).
     *
     * @return external_single_structure
     */
    private static function status_structure(): external_single_structure {
        $text = fn (string $description, int $required = VALUE_REQUIRED) =>
            new external_value(PARAM_ALPHANUMEXT, $description, $required);
        $number = fn (string $description, int $required = VALUE_REQUIRED) =>
            new external_value(PARAM_INT, $description, $required);
        $flag = fn (string $description, int $required = VALUE_REQUIRED) =>
            new external_value(PARAM_BOOL, $description, $required);
        return new external_single_structure([
            'cmid' => $number('Course module id'),
            'visible_to_user' => $flag('Always true: other activities are not mentioned'),
            'currently_actionable' => $text('yes | no | unknown'),
            'access_state' => $text('always_open | conditional_open_now | locked | expired | unknown'),
            'future_access_state' => $text('scheduled | prerequisite_pending | scheduled_and_conditional | '
                . 'currently_unreachable | unknown; missing when open now', VALUE_OPTIONAL),
            'blocking_reasons' => new external_multiple_structure(new external_single_structure([
                'code' => new external_value(PARAM_RAW_TRIMMED, 'Reason code'),
                'cmid' => $number('Activity the reason names, 0 for none'),
                'name' => new external_value(PARAM_RAW, 'Name of that activity as plain text; escape it for display'),
                'time' => $number('Date the reason names, 0 for none'),
            ])),
            'earliest_known_open_ts' => $number('Earliest opening', VALUE_OPTIONAL),
            'has_viable_path' => $flag('Can be opened now or later; missing when not known', VALUE_OPTIONAL),
            'certainty' => $text('certain | uncertain'),
            'completion_configured' => $flag('Completion is tracked'),
            'completion_state' => $number('Completion state of core; missing when not tracked or not disclosed', VALUE_OPTIONAL),
            'completion_disclosed' => $flag('False when the completion depends on a hidden grade'),
            'grade_configured' => $flag('The activity is graded'),
            'grade_state' => $text('not_graded | pending | received_passed | received_failed | '
                . 'received_unknown_pass_status | hidden_or_unavailable'),
            'fulfilled' => $text('yes | no | partial | unknown | not_applicable'),
            'is_unmet_prerequisite_for' => new external_multiple_structure($number('Course module id')),
            'unlock_impact_count' => $number('Number of these activities'),
            'recommended_unblock_cmid' => $number('Next activity on the way to opening this one', VALUE_OPTIONAL),
            'recovery_state' => $text('not_needed | can_improve_now | can_improve_later | teacher_dependent | '
                . 'cannot_improve_final | unknown'),
            'remaining_attempts' => $number('Attempts left; missing when unlimited or not known', VALUE_OPTIONAL),
            'grade_improvable' => $flag('The grade can still change; missing when not known', VALUE_OPTIONAL),
            'completion_can_still_be_met' => $flag('The goals can still be reached; missing when not known', VALUE_OPTIONAL),
        ], 'Learner status');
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
            'coursecompletion' => new external_value(
                PARAM_ALPHA,
                'Course completion recorded by core: complete | incomplete | untracked'
            ),
            'tip' => self::tip_structure('Recommendation'),
            'alternative' => self::tip_structure('Another possibility'),
            'activities' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'name' => new external_value(PARAM_RAW, 'Activity name as plain text; escape it for display'),
                'modname' => new external_value(PARAM_PLUGIN, 'Module type'),
                'url' => new external_value(PARAM_URL, 'Activity URL, empty when it cannot be opened now'),
                'positionurl' => new external_value(PARAM_URL, 'Position in the course'),
                'sectionnum' => new external_value(PARAM_INT, 'Section number'),
                'sectionname' => new external_value(PARAM_RAW, 'Section name as plain text; escape it for display'),
                'available' => new external_value(PARAM_BOOL, 'Accessible now'),
                'opens_later' => new external_value(PARAM_BOOL, 'Locked now, becomes accessible later'),
                'completion' => new external_value(
                    PARAM_ALPHANUMEXT,
                    'none | incomplete | complete | complete_pass | complete_fail | unknown (depends on a hidden grade)'
                ),
                'grade' => new external_value(PARAM_ALPHANUMEXT, 'none | pending | passed | failed | graded | hidden'),
                'outcome' => new external_value(
                    PARAM_ALPHANUMEXT,
                    'succeeded | failed_recoverable | failed_final | pass_unknown | open'
                ),
                'deadline' => new external_value(PARAM_INT, 'Next deadline', VALUE_OPTIONAL),
                'still_reachable' => new external_value(PARAM_BOOL, 'Open now or later on known conditions'),
                'still_open' => new external_value(PARAM_BOOL, 'Can be worked on now and is not reached yet'),
                'status' => self::status_structure(),
            ])),
            'counts' => new external_single_structure([
                'total' => new external_value(PARAM_INT, 'Visible activities'),
                'succeeded' => new external_value(PARAM_INT, 'Completed successfully'),
                'open' => new external_value(PARAM_INT, 'Can be worked on now'),
                'locked' => new external_value(PARAM_INT, 'Not accessible now'),
            ]),
            'progress' => new external_single_structure([
                'total' => new external_value(PARAM_INT, 'Activities that count for course completion'),
                'done' => new external_value(PARAM_INT, 'Of these reached'),
                'unknown' => new external_value(PARAM_INT, 'Of these not published yet'),
            ]),
            'recent' => new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Course module id'),
                'name' => new external_value(PARAM_RAW, 'Activity name as plain text; escape it for display'),
                'time' => new external_value(PARAM_INT, 'Time of completion'),
            ], 'Activity completed just now', VALUE_OPTIONAL),
            'goals' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Goal (competency) id'),
                'name' => new external_value(PARAM_RAW, 'Name as plain text; escape it for display'),
                'chosen' => new external_value(PARAM_BOOL, 'Chosen by the learner'),
            ])),
            'leads' => new external_multiple_structure(new external_value(PARAM_INT, 'Lead time for a reminder in hours')),
            'choices' => new external_single_structure([
                'short' => new external_value(PARAM_BOOL, 'The learner asked for short steps today'),
                'aside' => new external_value(PARAM_INT, 'Activities put aside for today'),
            ]),
        ]);
    }
}
