<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Data migration helpers for the 0.2.0 upgrade.
 *
 * Kept apart from the plugin's classes on purpose (upgrade code must not depend on code that may
 * change later); only the small, stable \local_bunnyanalytics\segments helper is reused.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/** Session end reason given to sessions rebuilt from 0.1.x data. */
define('LOCAL_BUNNYANALYTICS_IMPORTED', 'imported');

/**
 * Copies the video length known from the player (prog.duration) into the videos table,
 * creating a placeholder row for videos the Bunny task has not seen.
 */
function local_bunnyanalytics_upgrade_copy_durations(): void {
    global $DB;
    $dbman = $DB->get_manager();
    $progtable = new xmldb_table('local_bunnyanalytics_prog');
    if (!$dbman->field_exists($progtable, 'duration')) {
        return;
    }
    $libsql = $dbman->field_exists($progtable, 'libraryid') ? 'MAX(libraryid)' : '0';
    $rs = $DB->get_recordset_sql("SELECT videoguid, MAX(duration) AS duration, $libsql AS libraryid
                                    FROM {local_bunnyanalytics_prog}
                                GROUP BY videoguid");
    foreach ($rs as $row) {
        $length = (int) round((float) $row->duration);
        $video = $DB->get_record('local_bunnyanalytics_videos', ['videoguid' => $row->videoguid], 'id, length');
        if (!$video) {
            $DB->insert_record('local_bunnyanalytics_videos', (object) [
                'libraryid' => (int) $row->libraryid,
                'videoguid' => $row->videoguid,
                'title' => '',
                'length' => $length,
                'bunnyviews' => 0,
                'totalwatchtime' => 0,
                'engagementscore' => null,
                'timefetched' => 0,
                'timemissing' => 0,
            ]);
        } else if ((int) $video->length === 0 && $length > 0) {
            $DB->set_field('local_bunnyanalytics_videos', 'length', $length, ['id' => $video->id]);
        }
    }
    $rs->close();
}

/**
 * Rebuilds viewing sessions from 0.1.x data.
 *
 * For each old summary row: one session per distinct session id in the raw events table (start/end
 * times, pauses, rewinds, seeks, replays, furthest position, reached end). The old watched ranges
 * and any counts the raw events don't explain (raw logging switched off) go on the latest session.
 * Without raw events, the summary row itself becomes one session. Watch time was not recorded
 * before 0.2.0, so it is estimated as the unique seconds watched.
 */
function local_bunnyanalytics_upgrade_create_sessions(): void {
    global $DB;
    $dbman = $DB->get_manager();
    if (!$dbman->field_exists(new xmldb_table('local_bunnyanalytics_prog'), 'segments')) {
        return; // Already migrated.
    }
    $total = $DB->count_records('local_bunnyanalytics_prog');
    if (!$total) {
        return;
    }
    core_php_time_limit::raise();
    raise_memory_limit(MEMORY_EXTRA);

    $pbar = new progress_bar('local_bunnyanalytics_sessions', 500, true);
    $done = 0;
    $rs = $DB->get_recordset('local_bunnyanalytics_prog', null, 'id');
    foreach ($rs as $prog) {
        local_bunnyanalytics_upgrade_sessions_for($prog);
        $done++;
        $pbar->update($done, $total, "Video analytics: rebuilding viewing sessions ({$done}/{$total})");
    }
    $rs->close();
}

/**
 * Creates the sessions for one old summary row.
 *
 * @param stdClass $prog
 */
function local_bunnyanalytics_upgrade_sessions_for(stdClass $prog): void {
    global $DB;
    $conditions = ['userid' => $prog->userid, 'courseid' => $prog->courseid, 'videoguid' => $prog->videoguid];
    if ($DB->record_exists('local_bunnyanalytics_sess', $conditions + ['endreason' => LOCAL_BUNNYANALYTICS_IMPORTED])) {
        return; // Done in an earlier, interrupted run.
    }
    $duration = (float) ($prog->duration ?? 0);
    $blank = function(string $key, int $cmid, int $time): stdClass {
        return (object) [
            'sessionkey' => $key, 'cmid' => $cmid, 'timestart' => $time, 'timeend' => $time,
            'activeseconds' => 0, 'uniqueseconds' => 0, 'segments' => '[]', 'maxposition' => 0,
            'pauses' => 0, 'rewinds' => 0, 'seeks' => 0, 'replays' => 0, 'reachedend' => 0,
        ];
    };

    $sessions = [];
    $events = $DB->get_recordset('local_bunnyanalytics_events', $conditions, 'timecreated, id',
        'id, cmid, sessionid, eventtype, position, timecreated');
    foreach ($events as $e) {
        $key = $e->sessionid !== '' ? $e->sessionid : 'imported-' . $prog->id;
        if (!isset($sessions[$key])) {
            $sessions[$key] = $blank($key, (int) $e->cmid, (int) $e->timecreated);
        }
        $s = $sessions[$key];
        $s->timestart = min($s->timestart, (int) $e->timecreated);
        $s->timeend = max($s->timeend, (int) $e->timecreated);
        $s->maxposition = max($s->maxposition, (float) $e->position);
        if ($e->cmid) {
            $s->cmid = (int) $e->cmid;
        }
        switch ($e->eventtype) {
            case 'pause':
                $s->pauses++;
                break;
            case 'rewind':
                $s->rewinds++;
                break;
            case 'seek':
                $s->seeks++;
                break;
            case 'replay':
                $s->replays++;
                break;
            case 'ended':
                $s->reachedend = 1;
                break;
        }
    }
    $events->close();

    if (!$sessions) {
        $s = $blank('imported-' . $prog->id, (int) $prog->cmid, (int) $prog->timefirst);
        $s->timeend = (int) $prog->timelast;
        $s->maxposition = (float) ($prog->lastposition ?? 0);
        $s->reachedend = ($duration > 0 && $s->maxposition >= $duration - 1) ? 1 : 0;
        $sessions[$s->sessionkey] = $s;
    }

    // The latest session carries the old watched ranges and whatever the raw events don't explain.
    $last = null;
    foreach ($sessions as $s) {
        if (!$last || $s->timeend >= $last->timeend) {
            $last = $s;
        }
    }
    foreach (['pauses', 'rewinds', 'replays'] as $counter) {
        $sum = array_sum(array_column($sessions, $counter));
        if ((int) $prog->$counter > $sum) {
            $last->$counter += (int) $prog->$counter - $sum;
        }
    }
    $last->segments = (string) ($prog->segments ?: '[]');
    $last->uniqueseconds = round((float) $prog->secondswatched, 2);
    $last->activeseconds = round((float) $prog->secondswatched, 1);
    $last->timeend = max($last->timeend, (int) $prog->timelast);

    foreach ($sessions as $s) {
        $s->userid = $prog->userid;
        $s->courseid = $prog->courseid;
        $s->videoguid = $prog->videoguid;
        $s->endreason = LOCAL_BUNNYANALYTICS_IMPORTED;
        if ($duration > 0) {
            $s->maxposition = min($s->maxposition, $duration);
        }
        $s->maxposition = round($s->maxposition, 2);
        $s->sessionkey = core_text::substr($s->sessionkey, 0, 64);
        if ($DB->record_exists('local_bunnyanalytics_sess', ['userid' => $s->userid, 'sessionkey' => $s->sessionkey])) {
            $s->sessionkey = core_text::substr($s->sessionkey, 0, 50) . '-' . $prog->id;
        }
        $DB->insert_record('local_bunnyanalytics_sess', $s);
    }
}

/**
 * Recalculates every per-student summary from the sessions.
 */
function local_bunnyanalytics_upgrade_rebuild_summaries(): void {
    global $DB;
    $total = $DB->count_records('local_bunnyanalytics_prog');
    if (!$total) {
        return;
    }
    $threshold = (int) get_config('local_bunnyanalytics', 'completionthreshold');
    $threshold = ($threshold > 0 && $threshold <= 100) ? $threshold : 90;

    $pbar = new progress_bar('local_bunnyanalytics_summaries', 500, true);
    $done = 0;
    $rs = $DB->get_recordset('local_bunnyanalytics_prog', null, 'id');
    foreach ($rs as $prog) {
        $conditions = ['userid' => $prog->userid, 'courseid' => $prog->courseid, 'videoguid' => $prog->videoguid];
        $sessions = $DB->get_records('local_bunnyanalytics_sess', $conditions, 'timestart, id',
            'id, cmid, timestart, timeend, activeseconds, segments, pauses, rewinds, replays');
        $done++;
        if (!$sessions) {
            continue;
        }
        $length = (float) $DB->get_field('local_bunnyanalytics_videos', 'length', ['videoguid' => $prog->videoguid]);
        $update = (object) ['id' => $prog->id, 'sessions' => 0, 'watchtime' => 0, 'pauses' => 0, 'rewinds' => 0,
            'replays' => 0, 'timefirst' => 0, 'timelast' => 0, 'cmid' => (int) $prog->cmid];
        $merged = [];
        $active = 0.0;
        foreach ($sessions as $s) {
            $update->sessions++;
            $active += (float) $s->activeseconds;
            $update->pauses += (int) $s->pauses;
            $update->rewinds += (int) $s->rewinds;
            $update->replays += (int) $s->replays;
            $update->timefirst = $update->timefirst ? min($update->timefirst, (int) $s->timestart) : (int) $s->timestart;
            $update->timelast = max($update->timelast, (int) $s->timeend);
            if ($s->cmid) {
                $update->cmid = (int) $s->cmid;
            }
            $segs = json_decode((string) $s->segments, true);
            if (is_array($segs) && $segs) {
                $merged = \local_bunnyanalytics\segments::merge($merged, $segs, $length);
            }
        }
        $update->watchtime = (int) round($active);
        $percent = $length > 0
            ? round(min(100, \local_bunnyanalytics\segments::total($merged) / $length * 100), 2)
            : (float) $prog->percentwatched;
        // Never lower what students already had: the old % used the player's (more precise) duration.
        $update->percentwatched = max($percent, (float) $prog->percentwatched);
        $update->completed = ($prog->completed || $update->percentwatched >= $threshold) ? 1 : 0;
        $DB->update_record('local_bunnyanalytics_prog', $update);
        $pbar->update($done, $total, "Video analytics: rebuilding summaries ({$done}/{$total})");
    }
    $rs->close();
    $pbar->update($total, $total, 'Video analytics: summaries rebuilt');
}

/**
 * Fills sessions.startposition from the first "play" event of each session (0.3.0).
 * Sessions without raw events keep 0. Only rows still at 0 are touched, so running it again is safe.
 */
function local_bunnyanalytics_upgrade_start_positions(): void {
    global $DB;
    $rs = $DB->get_recordset_select('local_bunnyanalytics_events', 'eventtype = :type', ['type' => 'play'],
        'userid, sessionid, id', 'id, userid, sessionid, position');
    $lastkey = null;
    foreach ($rs as $e) {
        $key = $e->userid . '|' . $e->sessionid;
        if ($key === $lastkey) {
            continue;
        }
        $lastkey = $key;
        $DB->set_field('local_bunnyanalytics_sess', 'startposition', round(max(0, (float) $e->position), 2),
            ['userid' => $e->userid, 'sessionkey' => $e->sessionid, 'startposition' => 0]);
    }
    $rs->close();
}
