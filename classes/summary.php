<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * The per-student, per-video summary (local_bunnyanalytics_prog).
 *
 * It is only a cache: every value is calculated from the student's viewing sessions,
 * so it can be rebuilt at any time (see cli/rebuild_summaries.php).
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class summary {

    /** @var string Summary table. */
    const TABLE = 'local_bunnyanalytics_prog';

    /**
     * Completion threshold in percent (setting, default 90).
     *
     * @return int
     */
    public static function completion_threshold(): int {
        $threshold = (int) get_config('local_bunnyanalytics', 'completionthreshold');
        return ($threshold > 0 && $threshold <= 100) ? $threshold : 90;
    }

    /**
     * Recalculates one student's summary for one video in one course from their sessions.
     *
     * By default % watched and completion never go down (watched ranges only grow; this avoids a student
     * losing a completion because Bunny reports a slightly different video length). With $fresh they are
     * calculated from scratch, e.g. after changing the completion threshold.
     *
     * @param int $userid
     * @param int $courseid
     * @param string $videoguid
     * @param bool $fresh recalculate % watched and completion from scratch
     * @return \stdClass|null the summary row, null if the student has no sessions
     */
    public static function rebuild(int $userid, int $courseid, string $videoguid, bool $fresh = false): ?\stdClass {
        global $DB;
        $conditions = ['userid' => $userid, 'courseid' => $courseid, 'videoguid' => $videoguid];
        $sessions = $DB->get_records('local_bunnyanalytics_sess', $conditions, 'timestart ASC, id ASC',
            'id, cmid, timestart, timeend, activeseconds, segments, pauses, rewinds, replays');
        $existing = $DB->get_record(self::TABLE, $conditions);
        if (!$sessions) {
            return $existing ?: null;
        }
        $length = (float) $DB->get_field('local_bunnyanalytics_videos', 'length', ['videoguid' => $videoguid]);

        $record = $existing ?: (object) $conditions;
        $record->cmid = 0;
        $record->sessions = 0;
        $record->pauses = 0;
        $record->rewinds = 0;
        $record->replays = 0;
        $record->timefirst = 0;
        $record->timelast = 0;
        $active = 0.0;
        $merged = [];
        foreach ($sessions as $s) {
            $record->sessions++;
            $active += (float) $s->activeseconds;
            $record->pauses += (int) $s->pauses;
            $record->rewinds += (int) $s->rewinds;
            $record->replays += (int) $s->replays;
            $record->timefirst = $record->timefirst ? min($record->timefirst, (int) $s->timestart) : (int) $s->timestart;
            $record->timelast = max($record->timelast, (int) $s->timeend);
            if ($s->cmid) {
                $record->cmid = (int) $s->cmid;
            }
            $segs = json_decode((string) $s->segments, true);
            if (is_array($segs) && $segs) {
                $merged = segments::merge($merged, $segs, $length);
            }
        }
        $record->watchtime = (int) round($active);
        $record->percentwatched = $length > 0 ? round(min(100, segments::total($merged) / $length * 100), 2) : 0;
        $record->completed = $record->percentwatched >= self::completion_threshold() ? 1 : 0;
        if ($existing && !$fresh) {
            $record->percentwatched = max((float) $record->percentwatched, (float) $existing->percentwatched);
            $record->completed = max((int) $record->completed, (int) $existing->completed);
        }

        if (!empty($record->id)) {
            $DB->update_record(self::TABLE, $record);
            return $record;
        }
        try {
            $record->id = $DB->insert_record(self::TABLE, $record);
        } catch (\dml_write_exception $e) {
            // Another request created the row at the same moment.
            $record->id = $DB->get_field(self::TABLE, 'id', $conditions, MUST_EXIST);
            $DB->update_record(self::TABLE, $record);
        }
        return $record;
    }

    /**
     * Rebuilds every summary that has sessions, from scratch.
     *
     * @param callable|null $progress called with (done, total)
     * @return int number of summaries rebuilt
     */
    public static function rebuild_all(?callable $progress = null): int {
        global $DB;
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM (SELECT DISTINCT userid, courseid, videoguid
                                                                FROM {local_bunnyanalytics_sess}) k");
        $rs = $DB->get_recordset_sql("SELECT DISTINCT userid, courseid, videoguid FROM {local_bunnyanalytics_sess}");
        $done = 0;
        foreach ($rs as $row) {
            self::rebuild((int) $row->userid, (int) $row->courseid, $row->videoguid, true);
            $done++;
            if ($progress) {
                $progress($done, $total);
            }
        }
        $rs->close();
        return $done;
    }
}
