<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Upgrade steps for local_bunnyanalytics.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrades the plugin's database.
 *
 * @param int $oldversion
 * @return bool
 */
function xmldb_local_bunnyanalytics_upgrade($oldversion) {
    global $DB;
    require_once(__DIR__ . '/upgradelib.php');
    $dbman = $DB->get_manager();

    if ($oldversion < 2026113000) {
        // 0.2.0: permanent viewing sessions, daily Bunny snapshots, summary becomes a cache.
        // Every part checks the current state first, so a step that stopped half way can run again safely.

        // 1. Sessions table.
        $table = new xmldb_table('local_bunnyanalytics_sess');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('videoguid', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('sessionkey', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timestart', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeend', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('activeseconds', XMLDB_TYPE_NUMBER, '10, 1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('uniqueseconds', XMLDB_TYPE_NUMBER, '10, 2', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('segments', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('maxposition', XMLDB_TYPE_NUMBER, '10, 2', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('pauses', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('rewinds', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('seeks', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('replays', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('reachedend', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('endreason', XMLDB_TYPE_CHAR, '10', null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('usersessionkey', XMLDB_INDEX_UNIQUE, ['userid', 'sessionkey']);
        $table->add_index('usercoursevideo', XMLDB_INDEX_NOTUNIQUE, ['userid', 'courseid', 'videoguid']);
        $table->add_index('coursevideo', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'videoguid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // 2. Daily Bunny statistics snapshots.
        $table = new xmldb_table('local_bunnyanalytics_daily');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('videoguid', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, null);
        $table->add_field('statdate', XMLDB_TYPE_INTEGER, '8', null, XMLDB_NOTNULL, null, null);
        $table->add_field('views', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('totalwatchtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('engagementscore', XMLDB_TYPE_NUMBER, '5, 2', null, null, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('videodate', XMLDB_INDEX_UNIQUE, ['videoguid', 'statdate']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // 3. New columns.
        $progtable = new xmldb_table('local_bunnyanalytics_prog');
        $videostable = new xmldb_table('local_bunnyanalytics_videos');

        $field = new xmldb_field('views', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        if ($dbman->field_exists($progtable, 'views') && !$dbman->field_exists($progtable, 'sessions')) {
            $dbman->rename_field($progtable, $field, 'sessions');
        }
        $field = new xmldb_field('sessions', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        if (!$dbman->field_exists($progtable, $field)) {
            $dbman->add_field($progtable, $field);
        }
        $field = new xmldb_field('watchtime', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        if (!$dbman->field_exists($progtable, $field)) {
            $dbman->add_field($progtable, $field);
        }
        $field = new xmldb_field('timemissing', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        if (!$dbman->field_exists($videostable, $field)) {
            $dbman->add_field($videostable, $field);
        }

        // 4. Move existing data into the new structure (before anything is dropped).
        local_bunnyanalytics_upgrade_copy_durations();
        local_bunnyanalytics_upgrade_create_sessions();
        local_bunnyanalytics_upgrade_rebuild_summaries();

        // 5. Remove columns no longer used. Their data now lives in the sessions and videos tables.
        foreach (['plays', 'lastsession', 'lastposition', 'libraryid', 'duration', 'secondswatched', 'segments'] as $name) {
            $field = new xmldb_field($name);
            if ($dbman->field_exists($progtable, $field)) {
                $dbman->drop_field($progtable, $field);
            }
        }
        $field = new xmldb_field('avgwatchtime');
        if ($dbman->field_exists($videostable, $field)) {
            $dbman->drop_field($videostable, $field);
        }

        upgrade_plugin_savepoint(true, 2026113000, 'local', 'bunnyanalytics');
    }

    if ($oldversion < 2026113001) {
        // 0.2.1: several Bunny libraries.

        // Daily snapshots remember their library; fill it in for existing snapshots from the videos table.
        $table = new xmldb_table('local_bunnyanalytics_daily');
        $field = new xmldb_field('libraryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'videoguid');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $rs = $DB->get_recordset_select('local_bunnyanalytics_videos', 'libraryid > 0', null, '', 'id, videoguid, libraryid');
        foreach ($rs as $video) {
            $DB->set_field('local_bunnyanalytics_daily', 'libraryid', $video->libraryid,
                ['videoguid' => $video->videoguid, 'libraryid' => 0]);
        }
        $rs->close();

        // The single library ID + API key become the first line of the new "Bunny libraries" setting.
        $libraries = get_config('local_bunnyanalytics', 'libraries');
        $oldid = (int) get_config('local_bunnyanalytics', 'libraryid');
        $oldkey = trim((string) get_config('local_bunnyanalytics', 'apikey'));
        if (($libraries === false || trim((string) $libraries) === '') && $oldid > 0 && $oldkey !== '') {
            set_config('libraries', $oldid . ',' . $oldkey, 'local_bunnyanalytics');
        }
        unset_config('libraryid', 'local_bunnyanalytics');
        unset_config('apikey', 'local_bunnyanalytics');

        upgrade_plugin_savepoint(true, 2026113001, 'local', 'bunnyanalytics');
    }

    if ($oldversion < 2026113002) {
        // 0.3.0: session start position, closed flag and report indexes. The student capability
        // local/bunnyanalytics:viewown is removed by Moodle itself, as it is no longer in db/access.php.
        $table = new xmldb_table('local_bunnyanalytics_sess');

        $field = new xmldb_field('startposition', XMLDB_TYPE_NUMBER, '10, 2', null, XMLDB_NOTNULL, null, '0', 'segments');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $field = new xmldb_field('closed', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'endreason');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Every session recorded so far is finished: close them all, so they are never changed again.
        // (The site is in maintenance mode during the upgrade, so no session is being recorded right now.)
        $DB->set_field('local_bunnyanalytics_sess', 'closed', 1, []);

        // Start positions from the first play event of each session, where raw events were stored.
        local_bunnyanalytics_upgrade_start_positions();

        // Indexes for the session log and the period summaries. (courseid, videoguid) is covered by the new
        // (courseid, videoguid, userid) index, so it is replaced. Only indexes change; no data is touched.
        $index = new xmldb_index('coursevideo', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'videoguid']);
        if ($dbman->index_exists($table, $index)) {
            $dbman->drop_index($table, $index);
        }
        $index = new xmldb_index('coursetimestart', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'timestart']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        $index = new xmldb_index('coursevideouser', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'videoguid', 'userid']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }

        upgrade_plugin_savepoint(true, 2026113002, 'local', 'bunnyanalytics');
    }

    return true;
}
