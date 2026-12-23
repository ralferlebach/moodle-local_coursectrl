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
 * Upgrade steps for local_coursectrl.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Perform the upgrade steps.
 *
 * @param int $oldversion The version we are upgrading from.
 * @return bool True on success.
 */
function xmldb_local_coursectrl_upgrade(int $oldversion): bool {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026041903) {
        // Add local_coursectrl_risk table introduced in 0.1.58.
        $table = new xmldb_table('local_coursectrl_risk');

        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('risktype', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
            $table->add_field('severity', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL);
            $table->add_field('entitytype', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL);
            $table->add_field('entityid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('detailsjson', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);

            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);

            $table->add_index('idx_risk_course', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
            $table->add_index('idx_risk_type', XMLDB_INDEX_NOTUNIQUE, ['risktype']);
            $table->add_index('idx_risk_severity', XMLDB_INDEX_NOTUNIQUE, ['severity']);
            $table->add_index('idx_risk_entity', XMLDB_INDEX_NOTUNIQUE, ['entitytype', 'entityid']);

            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026041903, 'local', 'coursectrl');
    }

    if ($oldversion < 2026041904) {
        // Version bump for 0.1.59 (no schema change).
        upgrade_plugin_savepoint(true, 2026041904, 'local', 'coursectrl');
    }

    if ($oldversion < 2026042830) {
        // 1.1.0: holiday cache is now warmed via a scheduled task and an
        // adhoc twin. Run a synchronous warm now so existing installations
        // see holidays immediately after the upgrade rather than waiting
        // up to 24 hours for the next nightly cron tick. The adhoc fallback
        // is also queued in case the synchronous run fails (network down,
        // misconfigured provider, etc.).
        // Queue adhoc task only; synchronous warming removed from upgrade
        // to keep upgrade deterministic and free of external IO.
        \local_coursectrl\task\warm_calendar_cache_adhoc::queue();

        upgrade_plugin_savepoint(true, 2026042830, 'local', 'coursectrl');
    }

    if ($oldversion < 2026042908) {
        // Re-queue calendar cache warm after cache purge from version bumps.
        // Moodle purges all caches after any plugin upgrade, so the MUC caldata
        // cache becomes empty. Queue the adhoc task so the next cron tick
        // repopulates holiday data without requiring an admin intervention.
        // Queue adhoc task only; synchronous warming removed from upgrade
        // to keep upgrade deterministic and free of external IO.
        \local_coursectrl\task\warm_calendar_cache_adhoc::queue();

        upgrade_plugin_savepoint(true, 2026042908, 'local', 'coursectrl');
    }

    if ($oldversion < 2026042952) {
        // Remove unused local_coursectrl_preset and local_coursectrl_report tables.
        // These tables were defined in install.xml but never implemented. Removing
        // them keeps the schema honest and prevents confusion during future upgrades.
        foreach (['local_coursectrl_preset', 'local_coursectrl_report'] as $tablename) {
            $table = new xmldb_table($tablename);
            if ($dbman->table_exists($table)) {
                $dbman->drop_table($table);
            }
        }
        upgrade_plugin_savepoint(true, 2026042952, 'local', 'coursectrl');
    }

    if ($oldversion < 2026050300) {
        // Version 1.0.0: no schema changes; savepoint marks stable release.
        upgrade_plugin_savepoint(true, 2026050300, 'local', 'coursectrl');
    }

    if ($oldversion < 2026051200) {
        global $CFG;
        // Initialise calendar-provider defaults that were missing on existing installs.
        // Only sets values that have not yet been configured by the admin.
        $rawcountry = get_config('core', 'country') ?: ($CFG->country ?? '');
        $rawlang    = get_config('core', 'lang') ?: ($CFG->lang ?? current_language());

        $country = strtoupper(substr(trim((string) $rawcountry), 0, 2));
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            $country = 'DE';
        }
        $lang = strtoupper(substr(trim((string) $rawlang), 0, 2));
        if (!preg_match('/^[A-Z]{2}$/', $lang)) {
            $lang = 'EN';
        }

        $defaults = [
            'calopenholidays_enabled'        => 1,
            'calopenholidays_countryisocode' => $country,
            'calopenholidays_languageisocode' => $lang,
            'calnager_countrycode'           => $country,
        ];
        foreach ($defaults as $key => $default) {
            if (get_config('local_coursectrl', $key) === false) {
                set_config($key, $default, 'local_coursectrl');
            }
        }

        upgrade_plugin_savepoint(true, 2026051200, 'local', 'coursectrl');
    }

    if ($oldversion < 2026121000) {
        // Calendar refresh failures of a batch and their retry state (#53).
        $table = new xmldb_table('local_coursectrl_batch');
        $field = new xmldb_field('sideeffectsjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'timemodified');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026121000, 'local', 'coursectrl');
    }

    if ($oldversion < 2026122300) {
        // Reminders, calendar subscriptions and their published entries (#60).
        $table = new xmldb_table('local_coursectrl_reminder');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('leadtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('deadline', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timeplanned', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'active');
        $table->add_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timesent', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timechecked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('idx_rem_user_cm', XMLDB_INDEX_UNIQUE, ['userid', 'cmid']);
        $table->add_index('idx_rem_due', XMLDB_INDEX_NOTUNIQUE, ['status', 'timeplanned']);
        $table->add_index('idx_rem_course', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_coursectrl_feed');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('selection', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'reminders');
        $table->add_field('tokenhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timeexpires', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timeused', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('idx_feed_token', XMLDB_INDEX_UNIQUE, ['tokenhash']);
        $table->add_index('idx_feed_user', XMLDB_INDEX_NOTUNIQUE, ['userid', 'courseid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table('local_coursectrl_feeditem');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('deadline', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sequence', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('cancelled', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('idx_item_user_cm', XMLDB_INDEX_UNIQUE, ['userid', 'cmid']);
        $table->add_index('idx_item_course', XMLDB_INDEX_NOTUNIQUE, ['courseid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Comparison before and after a batch (#57).
        $table = new xmldb_table('local_coursectrl_batch');
        $field = new xmldb_field('impactjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'sideeffectsjson');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Personal events are no longer read into the shared calendar (#59).
        $types = get_config('local_coursectrl', 'calmoodlecal_eventtype');
        if ($types !== false && in_array('user', explode(',', $types), true)) {
            set_config('calmoodlecal_eventtype', implode(',', array_diff(explode(',', $types), ['user'])), 'local_coursectrl');
        }
        upgrade_plugin_savepoint(true, 2026122300, 'local', 'coursectrl');
    }

    return true;
}
