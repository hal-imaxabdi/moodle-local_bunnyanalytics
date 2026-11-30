<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * Data for the reports.
 *
 * Course, video and student reports are calculated directly from the viewing sessions that started in the
 * selected period, so every total matches the session log. They include the course's learners (users who
 * appear in completion reports, i.e. students) and former participants who have sessions; staff checking a
 * video are left out. Only the site overview uses the per-student summary cache.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {

    /** @var string Capability that marks a user as a learner. */
    const LEARNER_CAP = 'moodle/course:isincompletionreports';

    /** @var string Session fields used by the session log. */
    const LOG_FIELDS = 's.id, s.userid, s.videoguid, s.timestart, s.timeend, s.activeseconds, s.uniqueseconds,
                        s.startposition, s.maxposition, s.pauses, s.rewinds, s.seeks, s.replays, s.reachedend,
                        s.endreason, s.closed';

    /**
     * Student ID shown in reports: the user's ID number, or the username if that is empty.
     *
     * @param \stdClass $user with idnumber and username
     * @return string
     */
    public static function student_id(\stdClass $user): string {
        $idnumber = trim((string) ($user->idnumber ?? ''));
        return $idnumber !== '' ? $idnumber : (string) ($user->username ?? '');
    }

    // Site-wide (admin) report.

    /**
     * One row per course that has tracked video activity (all time, from the summary cache).
     *
     * @return array of stdClass
     */
    public static function site_summary(): array {
        global $DB;
        $sql = "SELECT p.courseid, c.fullname,
                       COUNT(DISTINCT p.videoguid) AS videos,
                       COUNT(DISTINCT p.userid) AS viewers,
                       SUM(p.sessions) AS sessions,
                       AVG(p.percentwatched) AS avgpercent,
                       SUM(p.completed) AS completions,
                       MAX(p.timelast) AS lastwatched
                  FROM {local_bunnyanalytics_prog} p
                  JOIN {course} c ON c.id = p.courseid
              GROUP BY p.courseid, c.fullname
              ORDER BY c.fullname";
        return array_values($DB->get_records_sql($sql));
    }

    /**
     * Every known video with Bunny's own statistics (all viewers everywhere), for the admin report.
     * Sorted by library, then title.
     *
     * @return array of stdClass
     */
    public static function library(): array {
        global $DB;
        $rows = self::add_titles(array_values($DB->get_records('local_bunnyanalytics_videos', null, '',
            'id, videoguid, libraryid, length, bunnyviews, totalwatchtime, engagementscore, timefetched, timemissing')));
        foreach ($rows as $row) {
            $row->librarylabel = libraries::label((int) $row->libraryid);
        }
        usort($rows, fn($a, $b) => strcasecmp($a->librarylabel, $b->librarylabel) ?: strcasecmp($a->title, $b->title));
        return $rows;
    }

    /**
     * Daily Bunny statistics of one video, newest first.
     *
     * @param string $videoguid
     * @return array of stdClass
     */
    public static function daily_history(string $videoguid): array {
        global $DB;
        return array_values($DB->get_records('local_bunnyanalytics_daily', ['videoguid' => $videoguid], 'statdate DESC',
            'id, statdate, libraryid, views, totalwatchtime, engagementscore'));
    }

    // Course reports, from the sessions.

    /**
     * SQL limiting sessions (alias s) to a course, period, and optionally one student and/or video,
     * keeping learners and former participants and leaving out staff.
     *
     * @param int $courseid
     * @param period $period
     * @param int $userid 0 for all
     * @param string $videoguid '' for all
     * @return array [joins, where, params]
     */
    protected static function session_filter(int $courseid, period $period, int $userid = 0, string $videoguid = ''): array {
        $context = \context_course::instance($courseid);
        [$lsql, $lparams] = get_enrolled_sql($context, self::LEARNER_CAP, 0, false);
        [$asql, $aparams] = get_enrolled_sql($context, '', 0, false);
        $joins = "LEFT JOIN ($lsql) le ON le.id = s.userid
                  LEFT JOIN ($asql) ae ON ae.id = s.userid";
        $where = ['s.courseid = :filtercourseid', '(le.id IS NOT NULL OR ae.id IS NULL)'];
        $params = array_merge($lparams, $aparams, ['filtercourseid' => $courseid]);
        [$psql, $pparams] = $period->sql('s.timestart');
        if ($psql !== '') {
            $where[] = $psql;
            $params += $pparams;
        }
        if ($userid) {
            $where[] = 's.userid = :filteruserid';
            $params['filteruserid'] = $userid;
        }
        if ($videoguid !== '') {
            $where[] = 's.videoguid = :filtervideo';
            $params['filtervideo'] = $videoguid;
        }
        return [$joins, implode(' AND ', $where), $params];
    }

    /**
     * Session log: one row per viewing session, newest first.
     *
     * @param int $courseid
     * @param period $period
     * @param int $userid 0 for all students
     * @param string $videoguid '' for all videos
     * @param int $limitfrom
     * @param int $limitnum 0 for all
     * @return array [rows, total count]
     */
    public static function session_log(int $courseid, period $period, int $userid = 0, string $videoguid = '',
            int $limitfrom = 0, int $limitnum = 0): array {
        global $DB;
        [$joins, $where, $params] = self::session_filter($courseid, $period, $userid, $videoguid);
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $from = "FROM {local_bunnyanalytics_sess} s
                 JOIN {user} u ON u.id = s.userid
                      $joins
                WHERE $where";
        $total = $DB->count_records_sql("SELECT COUNT(1) $from", $params);
        $rows = $DB->get_records_sql("SELECT " . self::LOG_FIELDS . ", u.idnumber, u.username, $namefields
                                      $from
                                      ORDER BY s.timestart DESC, s.id DESC", $params, $limitfrom, $limitnum);
        $rows = self::add_titles(array_values($rows));
        foreach ($rows as $row) {
            $row->percent = $row->length > 0 ? min(100, (float) $row->uniqueseconds / $row->length * 100) : null;
            // Sessions recorded before 0.2.0 have no real watch time: null means "Not recorded".
            $row->watched = self::is_recorded($row) ? (float) $row->activeseconds : null;
        }
        return [$rows, $total];
    }

    /**
     * Totals per student and video, from the sessions that started in the period.
     *
     * % watched = unique seconds over all those sessions (overlapping ranges count once). Old imported
     * sessions without stored ranges add their stored unique seconds. Watch time only counts sessions
     * where it was recorded (0.2.0 and later); it is null when none of them was.
     *
     * @param int $courseid
     * @param period $period
     * @param int $userid 0 for all
     * @param string $videoguid '' for all
     * @return array of stdClass {userid, videoguid, sessions, watchtime, percentwatched, completed, pauses,
     *               rewinds, replays, timefirst, timelast}
     */
    public static function period_totals(int $courseid, period $period, int $userid = 0, string $videoguid = ''): array {
        global $DB;
        [$joins, $where, $params] = self::session_filter($courseid, $period, $userid, $videoguid);
        $rs = $DB->get_recordset_sql("SELECT s.id, s.userid, s.videoguid, s.timestart, s.timeend, s.activeseconds,
                                             s.uniqueseconds, s.segments, s.pauses, s.rewinds, s.replays, s.endreason
                                        FROM {local_bunnyanalytics_sess} s
                                             $joins
                                       WHERE $where", $params);
        $totals = [];
        foreach ($rs as $s) {
            $key = $s->userid . '|' . $s->videoguid;
            if (!isset($totals[$key])) {
                $totals[$key] = (object) ['userid' => (int) $s->userid, 'videoguid' => $s->videoguid, 'sessions' => 0,
                    'watchtime' => 0.0, 'pauses' => 0, 'rewinds' => 0, 'replays' => 0, 'timefirst' => 0, 'timelast' => 0,
                    'recorded' => 0, 'ranges' => [], 'extra' => 0.0];
            }
            $t = $totals[$key];
            $t->sessions++;
            if (self::is_recorded($s)) {
                $t->watchtime += (float) $s->activeseconds;
                $t->recorded++;
            }
            $t->pauses += (int) $s->pauses;
            $t->rewinds += (int) $s->rewinds;
            $t->replays += (int) $s->replays;
            $t->timefirst = $t->timefirst ? min($t->timefirst, (int) $s->timestart) : (int) $s->timestart;
            $t->timelast = max($t->timelast, (int) $s->timeend);
            $ranges = json_decode((string) $s->segments, true);
            if (is_array($ranges) && $ranges) {
                $t->ranges = array_merge($t->ranges, $ranges);
            } else {
                $t->extra += (float) $s->uniqueseconds;
            }
        }
        $rs->close();

        $info = self::video_info(array_unique(array_column($totals, 'videoguid')));
        $threshold = summary::completion_threshold();
        foreach ($totals as $t) {
            $length = isset($info[$t->videoguid]) ? (float) $info[$t->videoguid]->length : 0.0;
            $unique = segments::total(segments::merge([], $t->ranges, $length)) + $t->extra;
            $t->percentwatched = $length > 0 ? round(min(100, $unique / $length * 100), 2) : 0.0;
            $t->completed = $t->percentwatched >= $threshold ? 1 : 0;
            $t->watchtime = $t->recorded ? (int) round($t->watchtime) : null;
            unset($t->ranges, $t->extra, $t->recorded);
        }
        return array_values($totals);
    }

    /**
     * Summary per video for the period (learners only; averages over students who started; the average
     * time watched only over students whose watch time was recorded).
     *
     * @param int $courseid
     * @param period $period
     * @return array of stdClass
     */
    public static function course_videos(int $courseid, period $period): array {
        $learners = array_flip(self::learner_ids($courseid));
        $videos = [];
        foreach (self::period_totals($courseid, $period) as $t) {
            if (!isset($learners[$t->userid])) {
                continue;
            }
            if (!isset($videos[$t->videoguid])) {
                $videos[$t->videoguid] = (object) ['videoguid' => $t->videoguid, 'started' => 0, 'completions' => 0,
                    'sumpercent' => 0.0, 'sumwatch' => 0, 'withwatch' => 0, 'pauses' => 0, 'rewinds' => 0, 'replays' => 0,
                    'lastwatched' => 0];
            }
            $v = $videos[$t->videoguid];
            $v->started++;
            $v->completions += $t->completed;
            $v->sumpercent += $t->percentwatched;
            if ($t->watchtime !== null) {
                $v->sumwatch += $t->watchtime;
                $v->withwatch++;
            }
            $v->pauses += $t->pauses;
            $v->rewinds += $t->rewinds;
            $v->replays += $t->replays;
            $v->lastwatched = max($v->lastwatched, $t->timelast);
        }
        foreach ($videos as $v) {
            $v->avgpercent = $v->sumpercent / $v->started;
            $v->avgwatchtime = $v->withwatch ? $v->sumwatch / $v->withwatch : null;
        }
        $rows = self::add_titles(array_values($videos));
        usort($rows, fn($a, $b) => strcasecmp($a->title, $b->title));
        return $rows;
    }

    /**
     * Summary per student for the period.
     *
     * @param int $courseid
     * @param period $period
     * @return array of stdClass with user fields, videos, completed, watchtime, sessions, lastwatched
     */
    public static function course_students(int $courseid, period $period): array {
        $students = [];
        foreach (self::period_totals($courseid, $period) as $t) {
            if (!isset($students[$t->userid])) {
                $students[$t->userid] = (object) ['videos' => 0, 'completed' => 0, 'watchtime' => null, 'sessions' => 0,
                    'lastwatched' => 0];
            }
            $s = $students[$t->userid];
            $s->videos++;
            $s->completed += $t->completed;
            if ($t->watchtime !== null) {
                $s->watchtime = (int) $s->watchtime + $t->watchtime;
            }
            $s->sessions += $t->sessions;
            $s->lastwatched = max($s->lastwatched, $t->timelast);
        }
        $rows = [];
        foreach (self::users(array_keys($students)) as $user) {
            $rows[] = (object) array_merge((array) $user, (array) $students[$user->id]);
        }
        return $rows;
    }

    /**
     * One video for the period: one row per learner (including those who did not start it), plus former
     * participants who watched it.
     *
     * @param int $courseid
     * @param period $period
     * @param string $videoguid
     * @return array of stdClass with user fields and totals (null totals = not started)
     */
    public static function video_students(int $courseid, period $period, string $videoguid): array {
        $totals = [];
        foreach (self::period_totals($courseid, $period, 0, $videoguid) as $t) {
            $totals[$t->userid] = $t;
        }
        $ids = array_unique(array_merge(self::learner_ids($courseid), array_keys($totals)));
        $rows = [];
        foreach (self::users($ids) as $user) {
            $t = $totals[$user->id] ?? (object) ['sessions' => null, 'watchtime' => null, 'percentwatched' => null,
                'completed' => null, 'pauses' => null, 'rewinds' => null, 'replays' => null, 'timefirst' => null,
                'timelast' => null];
            $row = (object) array_merge((array) $t, (array) $user);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * One student's videos for the period.
     *
     * @param int $courseid
     * @param period $period
     * @param int $userid
     * @return array of stdClass
     */
    public static function student_videos(int $courseid, period $period, int $userid): array {
        $rows = self::add_titles(self::period_totals($courseid, $period, $userid));
        usort($rows, fn($a, $b) => strcasecmp($a->title, $b->title));
        return $rows;
    }

    /**
     * Students for the filter dropdown: learners plus anyone with sessions in the course (staff left out).
     *
     * @param int $courseid
     * @return array userid => display name with student ID
     */
    public static function student_options(int $courseid): array {
        global $DB;
        [$joins, $where, $params] = self::session_filter($courseid, new period());
        $ids = $DB->get_fieldset_sql("SELECT DISTINCT s.userid FROM {local_bunnyanalytics_sess} s $joins WHERE $where",
            $params);
        $options = [];
        foreach (self::users(array_unique(array_merge(self::learner_ids($courseid), $ids))) as $user) {
            $options[$user->id] = fullname($user) . ' (' . self::student_id($user) . ')';
        }
        return $options;
    }

    /**
     * Videos for the filter dropdown: every video with sessions in the course.
     *
     * @param int $courseid
     * @return array guid => title
     */
    public static function video_options(int $courseid): array {
        global $DB;
        $guids = $DB->get_fieldset_sql("SELECT DISTINCT videoguid FROM {local_bunnyanalytics_sess} WHERE courseid = ?",
            [$courseid]);
        $rows = self::add_titles(array_map(fn($g) => (object) ['videoguid' => $g], $guids));
        usort($rows, fn($a, $b) => strcasecmp($a->title, $b->title));
        $options = [];
        foreach ($rows as $row) {
            $options[$row->videoguid] = self::display_title($row);
        }
        return $options;
    }

    /**
     * Whether a user may appear in a course's per-student report: enrolled now, or has history there.
     *
     * @param int $courseid
     * @param int $userid
     * @return bool
     */
    public static function has_student(int $courseid, int $userid): bool {
        global $DB;
        return is_enrolled(\context_course::instance($courseid), $userid)
            || $DB->record_exists('local_bunnyanalytics_sess', ['courseid' => $courseid, 'userid' => $userid]);
    }

    /**
     * Ids of the course's active learners.
     *
     * @param int $courseid
     * @return int[]
     */
    public static function learner_ids(int $courseid): array {
        global $DB;
        [$esql, $eparams] = get_enrolled_sql(\context_course::instance($courseid), self::LEARNER_CAP, 0, true);
        return array_map('intval', $DB->get_fieldset_sql("SELECT e.id FROM ($esql) e", $eparams));
    }

    /**
     * Number of learners enrolled in the course.
     *
     * @param int $courseid
     * @return int
     */
    public static function count_learners(int $courseid): int {
        return count_enrolled_users(\context_course::instance($courseid), self::LEARNER_CAP, 0, true);
    }

    /**
     * Users with the fields reports need, sorted by last name.
     *
     * @param int[] $ids
     * @return array of stdClass
     */
    protected static function users(array $ids): array {
        global $DB;
        if (!$ids) {
            return [];
        }
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        [$insql, $params] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
        return array_values($DB->get_records_sql("SELECT u.id, u.idnumber, u.username, $namefields
                                                    FROM {user} u
                                                   WHERE u.id $insql
                                                ORDER BY u.lastname, u.firstname, u.id", $params));
    }

    // Video titles.

    /**
     * Cached video info, keyed by GUID.
     *
     * @param array $guids
     * @return array
     */
    public static function video_info(array $guids): array {
        global $DB;
        $guids = array_values(array_unique($guids));
        if (!$guids) {
            return [];
        }
        $out = [];
        foreach ($DB->get_records_list('local_bunnyanalytics_videos', 'videoguid', $guids) as $r) {
            $out[$r->videoguid] = $r;
        }
        return $out;
    }

    /**
     * Title to show for a video: its Bunny title, or "Untitled video (library <id>)" while the title is unknown.
     * The GUID is never used as a title; downloads have it in a separate "Video ID" column.
     *
     * @param \stdClass|null $info row from local_bunnyanalytics_videos
     * @param string $guid
     * @return string
     */
    public static function title_of(?\stdClass $info, string $guid): string {
        if ($info && trim((string) $info->title) !== '') {
            return $info->title;
        }
        if ($info && (int) $info->libraryid > 0) {
            return get_string('untitledlibrary', 'local_bunnyanalytics', (int) $info->libraryid);
        }
        return get_string('untitled', 'local_bunnyanalytics');
    }

    /**
     * Video title as HTML, with a hover tooltip (the original Bunny title, or the video ID for untitled videos).
     *
     * @param string $title plain text title
     * @param string $tooltip
     * @param \moodle_url|null $url link target, if any
     * @return string HTML
     */
    public static function title_html(string $title, string $tooltip, ?\moodle_url $url = null): string {
        if ($url) {
            return \html_writer::link($url, s($title), ['title' => $tooltip]);
        }
        return \html_writer::span(s($title), '', ['title' => $tooltip]);
    }

    /**
     * Adds to rows that have ->videoguid: ->title (clean display title), ->originaltitle (Bunny's title, or
     * "Untitled video …"), ->tooltip, ->length and ->missing (no longer in Bunny).
     *
     * @param array $rows
     * @return array
     */
    public static function add_titles(array $rows): array {
        $info = self::video_info(array_column($rows, 'videoguid'));
        foreach ($rows as $row) {
            $video = $info[$row->videoguid] ?? null;
            $hastitle = $video && trim((string) $video->title) !== '';
            $row->originaltitle = self::title_of($video, $row->videoguid);
            $row->title = $hastitle ? format::clean_title($row->originaltitle) : $row->originaltitle;
            $row->tooltip = $hastitle ? $row->originaltitle : $row->videoguid;
            $row->length = $video ? (int) $video->length : 0;
            $row->missing = $video ? (int) $video->timemissing : 0;
        }
        return $rows;
    }

    /**
     * Whether a session's watch time was measured (sessions recorded before 0.2.0 have none).
     *
     * @param \stdClass $session with endreason
     * @return bool
     */
    public static function is_recorded(\stdClass $session): bool {
        return ($session->endreason ?? null) !== 'imported';
    }

    /**
     * Video title for display, with "(no longer in Bunny)" if it was removed there.
     *
     * @param \stdClass $row with title and missing
     * @return string plain text
     */
    public static function display_title(\stdClass $row): string {
        if (!empty($row->missing)) {
            return get_string('titlemissing', 'local_bunnyanalytics', $row->title);
        }
        return $row->title;
    }
}
