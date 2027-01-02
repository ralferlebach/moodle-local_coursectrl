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
 * Privacy API provider for local_coursectrl.
 *
 * User-specific data stored by this plugin:
 *
 *   local_coursectrl_batch       — userid on each batch (action log).
 *   local_coursectrl_batch_item  — linked to batch via batchid (indirect).
 *   local_coursectrl_snapshot    — linked to batch via batchid (indirect).
 *   user_preferences             — local_coursectrl_showcalendar,
 *                                  local_coursectrl_immediateapply, local_coursectrl_timeprefs,
 *                                  local_coursectrl_choices_<courseid>.
 *   local_coursectrl_reminder    — reminders learners set for own deadlines.
 *   local_coursectrl_feed        — calendar subscriptions (secret only as hash).
 *   local_coursectrl_feeditem    — published calendar entries.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_coursectrl\local\learner\course_choices;
use local_coursectrl\local\learner\time_preferences;

/**
 * Privacy provider for local_coursectrl.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    /** @var array Learner tables: name => exported fields; rows belong to a course, feeds of all courses to the user. */
    private const LEARNER_TABLES = [
        'local_coursectrl_reminder' => ['courseid', 'cmid', 'leadtime', 'deadline', 'status', 'timesent'],
        'local_coursectrl_feed' => ['courseid', 'selection', 'timecreated', 'timeexpires', 'timeused'],
        'local_coursectrl_feeditem' => ['courseid', 'cmid', 'deadline', 'cancelled'],
    ];

    /**
     * Describe all personal data this plugin stores.
     *
     * @param collection $collection Metadata collection to populate.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table(
            'local_coursectrl_batch',
            [
                'userid'      => 'privacy:metadata:batch:userid',
                'courseid'    => 'privacy:metadata:batch:courseid',
                'action'      => 'privacy:metadata:batch:action',
                'status'      => 'privacy:metadata:batch:status',
                'timecreated' => 'privacy:metadata:batch:timecreated',
            ],
            'privacy:metadata:batch'
        );
        $collection->add_user_preference(
            'local_coursectrl_showcalendar',
            'privacy:metadata:pref:showcalendar'
        );
        $collection->add_user_preference(
            'local_coursectrl_immediateapply',
            'privacy:metadata:pref:immediateapply'
        );
        $collection->add_user_preference('local_coursectrl_showpast', 'privacy:metadata:pref:showpast');
        foreach (self::LEARNER_TABLES as $table => $fields) {
            $name = substr($table, strlen('local_coursectrl_'));
            $keys = [];
            foreach (array_merge(['userid'], $fields) as $field) {
                $keys[$field] = 'privacy:metadata:' . $name . ':' . $field;
            }
            $collection->add_database_table($table, $keys, 'privacy:metadata:' . $name);
        }
        $collection->add_user_preference(time_preferences::PREFERENCE, 'privacy:metadata:pref:timeprefs');
        $collection->add_user_preference(course_choices::PREFIX . 'courseid', 'privacy:metadata:pref:choices');
        // Text-hit records capture matched course-text fragments — no personal user data.
        $collection->add_database_table(
            'local_coursectrl_text_hit',
            [
                'courseid'        => 'privacy:metadata:local_coursectrl_text_hit:courseid',
                'entitytype'      => 'privacy:metadata:local_coursectrl_text_hit:entitytype',
                'entityid'        => 'privacy:metadata:local_coursectrl_text_hit:entityid',
                'fieldname'       => 'privacy:metadata:local_coursectrl_text_hit:fieldname',
                'matchedtext'     => 'privacy:metadata:local_coursectrl_text_hit:matchedtext',
                'normalizedvalue' => 'privacy:metadata:local_coursectrl_text_hit:normalizedvalue',
                'confidence'      => 'privacy:metadata:local_coursectrl_text_hit:confidence',
                'contextjson'     => 'privacy:metadata:local_coursectrl_text_hit:contextjson',
                'timecreated'     => 'privacy:metadata:local_coursectrl_text_hit:timecreated',
            ],
            'privacy:metadata:local_coursectrl_text_hit'
        );
        // Risk records are system-generated analysis results — no personal user data.
        $collection->add_database_table(
            'local_coursectrl_risk',
            [
                'courseid'    => 'privacy:metadata:local_coursectrl_risk:courseid',
                'risktype'    => 'privacy:metadata:local_coursectrl_risk:risktype',
                'severity'    => 'privacy:metadata:local_coursectrl_risk:severity',
                'entitytype'  => 'privacy:metadata:local_coursectrl_risk:entitytype',
                'entityid'    => 'privacy:metadata:local_coursectrl_risk:entityid',
                'detailsjson' => 'privacy:metadata:local_coursectrl_risk:detailsjson',
                'timecreated' => 'privacy:metadata:local_coursectrl_risk:timecreated',
            ],
            'privacy:metadata:local_coursectrl_risk'
        );

        // External calendar services: country code, year, and language are
        // administrative configuration values — not personal user data.
        // Documented here for transparency as required by Moodle plugin review.
        $collection->add_external_location_link(
            'nager_date_api',
            [
                'countrycode' => 'privacy:metadata:external:nager:countrycode',
                'year'        => 'privacy:metadata:external:nager:year',
            ],
            'privacy:metadata:external:nager'
        );
        $collection->add_external_location_link(
            'openholidays_api',
            [
                'countryisocode'  => 'privacy:metadata:external:openholidays:countryisocode',
                'languageisocode' => 'privacy:metadata:external:openholidays:languageisocode',
                'subdivisioncode' => 'privacy:metadata:external:openholidays:subdivisioncode',
                'validfrom'       => 'privacy:metadata:external:openholidays:validfrom',
                'validto'         => 'privacy:metadata:external:openholidays:validto',
            ],
            'privacy:metadata:external:openholidays'
        );

        return $collection;
    }

    /**
     * Return contexts that contain personal data for the given user.
     *
     * @param int $userid The user id.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $sql = "SELECT DISTINCT ctx.id
                  FROM {local_coursectrl_batch} b
                  JOIN {context} ctx ON ctx.instanceid = b.courseid
                                    AND ctx.contextlevel = :ctxlevel
                 WHERE b.userid = :userid";
        $contextlist->add_from_sql($sql, [
            'userid'   => $userid,
            'ctxlevel' => CONTEXT_COURSE,
        ]);
        foreach (array_keys(self::LEARNER_TABLES) as $table) {
            $contextlist->add_from_sql(
                "SELECT ctx.id
                   FROM {" . $table . "} t
                   JOIN {context} ctx ON (ctx.instanceid = t.courseid AND ctx.contextlevel = :course)
                        OR (t.courseid = 0 AND ctx.instanceid = t.userid AND ctx.contextlevel = :user)
                  WHERE t.userid = :userid",
                ['course' => CONTEXT_COURSE, 'user' => CONTEXT_USER, 'userid' => $userid]
            );
        }
        return $contextlist;
    }

    /**
     * Return users in a context that have personal data stored.
     *
     * @param userlist $userlist The userlist.
     */
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof \context_user) {
            $userlist->add_from_sql(
                'userid',
                'SELECT userid FROM {local_coursectrl_feed} WHERE courseid = 0 AND userid = :userid',
                ['userid' => $context->instanceid]
            );
            return;
        }
        if (!($context instanceof \context_course)) {
            return;
        }
        $params = ['courseid' => $context->instanceid];
        foreach (array_keys(self::LEARNER_TABLES) as $table) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {' . $table . '} WHERE courseid = :courseid', $params);
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {local_coursectrl_batch} WHERE courseid = :courseid',
            $params
        );
    }

    /**
     * Export personal data for the given approved contextlist.
     *
     * @param approved_contextlist $contextlist Approved context list.
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = $contextlist->get_user()->id;

        foreach ($contextlist->get_contexts() as $context) {
            $where = self::learner_rows($context, $userid);
            foreach ($where !== null ? self::LEARNER_TABLES : [] as $table => $fields) {
                $rows = $DB->get_records($table, $where, 'id', 'id, ' . implode(', ', $fields));
                if ($rows) {
                    writer::with_context($context)->export_data(
                        [get_string('privacy:path:' . substr($table, strlen('local_coursectrl_')) . 's', 'local_coursectrl')],
                        (object) ['entries' => array_values($rows)]
                    );
                }
            }
            if (!($context instanceof \context_course)) {
                continue;
            }
            $courseid = $context->instanceid;

            // Export batch records.
            $batches = $DB->get_records(
                'local_coursectrl_batch',
                ['userid' => $userid, 'courseid' => $courseid]
            );
            if (!empty($batches)) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:batches', 'local_coursectrl')],
                    (object)['batches' => array_values($batches)]
                );
            }
        }
    }

    /**
     * Export the user preferences of this plugin. Called for every user, whether or not
     * other data exists.
     *
     * @param int $userid User.
     */
    public static function export_user_preferences(int $userid): void {
        $texts = [
            'local_coursectrl_showcalendar' => 'privacy:metadata:pref:showcalendar',
            'local_coursectrl_immediateapply' => 'privacy:metadata:pref:immediateapply',
            'local_coursectrl_showpast' => 'privacy:metadata:pref:showpast',
            time_preferences::PREFERENCE => 'privacy:metadata:pref:timeprefs',
        ];
        foreach (get_user_preferences(null, null, $userid) as $name => $value) {
            $text = str_starts_with($name, course_choices::PREFIX) ? 'privacy:metadata:pref:choices' : ($texts[$name] ?? null);
            if ($text !== null) {
                writer::export_user_preference('local_coursectrl', $name, $value, get_string($text, 'local_coursectrl'));
            }
        }
    }

    /**
     * Which learner rows belong to a context.
     *
     * @param \context $context Context.
     * @param int $userid User.
     * @return int[]|null Conditions, null when the context holds none.
     */
    private static function learner_rows(\context $context, int $userid): ?array {
        if ($context instanceof \context_course) {
            return ['courseid' => (int) $context->instanceid, 'userid' => $userid];
        }
        return $context instanceof \context_user && (int) $context->instanceid === $userid
            ? ['courseid' => 0, 'userid' => $userid] : null;
    }

    /**
     * Delete all personal data in the given context.
     *
     * @param \context $context The context.
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context instanceof \context_user) {
            $DB->delete_records('local_coursectrl_feed', ['courseid' => 0, 'userid' => $context->instanceid]);
            return;
        }
        if (!($context instanceof \context_course)) {
            return;
        }
        $courseid = $context->instanceid;
        foreach (array_keys(self::LEARNER_TABLES) as $table) {
            $DB->delete_records($table, ['courseid' => $courseid]);
        }
        $DB->delete_records('user_preferences', ['name' => course_choices::PREFIX . $courseid]);
        $batchids = $DB->get_fieldset_select(
            'local_coursectrl_batch',
            'id',
            'courseid = :courseid',
            ['courseid' => $courseid]
        );
        if (!empty($batchids)) {
            [$insql, $inparams] = $DB->get_in_or_equal($batchids, SQL_PARAMS_NAMED);
            $DB->delete_records_select('local_coursectrl_batch_item', "batchid $insql", $inparams);
            $DB->delete_records_select('local_coursectrl_snapshot', "batchid $insql", $inparams);
            $DB->delete_records_select('local_coursectrl_batch', "id $insql", $inparams);
        }
        $DB->delete_records('local_coursectrl_text_hit', ['courseid' => $courseid]);
        $DB->delete_records('local_coursectrl_risk', ['courseid' => $courseid]);
    }

    /**
     * Delete personal data for a specific user in the given contexts.
     *
     * @param approved_contextlist $contextlist Approved context list.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $where = self::learner_rows($context, (int) $userid);
            foreach ($where !== null ? array_keys(self::LEARNER_TABLES) : [] as $table) {
                $DB->delete_records($table, $where);
            }
            if (!($context instanceof \context_course)) {
                continue;
            }
            $courseid = $context->instanceid;
            unset_user_preference(course_choices::PREFIX . $courseid, $userid);
            $batchids = $DB->get_fieldset_select(
                'local_coursectrl_batch',
                'id',
                'userid = :userid AND courseid = :courseid',
                ['userid' => $userid, 'courseid' => $courseid]
            );
            if (!empty($batchids)) {
                [$insql, $inparams] = $DB->get_in_or_equal($batchids, SQL_PARAMS_NAMED);
                $DB->delete_records_select('local_coursectrl_batch_item', "batchid $insql", $inparams);
                $DB->delete_records_select('local_coursectrl_snapshot', "batchid $insql", $inparams);
                $DB->delete_records_select('local_coursectrl_batch', "id $insql", $inparams);
            }
        }
        unset_user_preference('local_coursectrl_showcalendar', $userid);
        unset_user_preference('local_coursectrl_immediateapply', $userid);
        unset_user_preference('local_coursectrl_showpast', $userid);
        unset_user_preference(time_preferences::PREFERENCE, $userid);
    }

    /**
     * Delete data for a list of users within a single context.
     *
     * @param approved_userlist $userlist Approved user list.
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        foreach ($userlist->get_userids() as $userid) {
            $singlecontextlist = new approved_contextlist(
                \core_user::get_user($userid),
                'local_coursectrl',
                [$context->id]
            );
            static::delete_data_for_user($singlecontextlist);
        }
    }
}
