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

    /** @var string Capability that marks a user as staff (teachers, managers): never counted as a student. */
    const STAFF_CAP = 'local/bunnyanalytics:viewreports';

    /** @var string Session fields used to add up totals. */
    const TOTALS_FIELDS = 's.id, s.userid, s.videoguid, s.timestart, s.timeend, s.activeseconds, s.uniqueseconds,
                           s.segments, s.pauses, s.rewinds, s.replays, s.endreason';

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

    /**
     * SQL selecting the ids of a course's students: enrolled users with the learner capability, except
     * staff (anyone who can see the video analytics: teachers, editing teachers, managers, at any level)
     * and site administrators. Staff sessions stay in the database but are never shown or counted.
     *
     * @param int $courseid
     * @param bool $onlyactive only active enrolments (for "x / enrolled" totals)
     * @return array [sql, params]
     */
    public static function student_ids_sql(int $courseid, bool $onlyactive = false): array {
        global $CFG, $DB;
        $context = \context_course::instance($courseid);
        [$lsql, $lparams] = get_enrolled_sql($context, self::LEARNER_CAP, 0, $onlyactive);
        [$ssql, $sparams] = get_with_capability_sql($context, self::STAFF_CAP);
        $sql = "SELECT stu.id FROM ($lsql) stu WHERE stu.id NOT IN ($ssql)";
        $params = array_merge($lparams, $sparams);
        $admins = array_filter(array_map('intval', explode(',', (string) $CFG->siteadmins)));
        if ($admins) {
            [$insql, $inparams] = $DB->get_in_or_equal($admins, SQL_PARAMS_NAMED, 'siteadmin', false);
            $sql .= " AND stu.id $insql";
            $params = array_merge($params, $inparams);
        }
        return [$sql, $params];
    }

    /**
     * The completion rule, shared by the staff summary, the student page and the summary cache:
     * a video is completed when its coverage reaches the completion threshold setting (default 90%).
     *
     * @param float|null $coverage percentage of the video watched, each part counted once
     * @return bool
     */
    public static function is_completed(?float $coverage): bool {
        return $coverage !== null && $coverage >= summary::completion_threshold();
    }

    // Site-wide (admin) report.

    /**
     * One row per course that has tracked video activity (all time, students only).
     *
     * @return array of stdClass
     */
    public static function site_summary(): array {
        global $DB;
        $rows = [];
        foreach (self::courses_with_sessions() as $courseid) {
            $course = $DB->get_record('course', ['id' => $courseid], 'id, fullname');
            if (!$course || $course->id == SITEID) {
                continue;
            }
            $totals = self::period_totals($courseid, new period());
            if (!$totals) {
                continue;
            }
            $rows[] = (object) [
                'courseid' => (int) $course->id,
                'fullname' => $course->fullname,
                'videos' => count(array_unique(array_column($totals, 'videoguid'))),
                'viewers' => count(array_unique(array_column($totals, 'userid'))),
                'sessions' => array_sum(array_column($totals, 'sessions')),
                'avgpercent' => array_sum(array_column($totals, 'percentwatched')) / count($totals),
                'completions' => array_sum(array_column($totals, 'completed')),
                'lastwatched' => max(array_column($totals, 'timelast')),
            ];
        }
        usort($rows, fn($a, $b) => strcasecmp($a->fullname, $b->fullname));
        return $rows;
    }

    /**
     * Whether the tracker is recording: when the latest session was recorded and how many in the last 7 days.
     * Sessions rebuilt from 0.1.x data during the 0.2.0 upgrade are not counted.
     *
     * @return array [time of the latest recorded session or null, sessions in the last 7 days]
     */
    public static function tracking_status(): array {
        global $DB;
        $latest = $DB->get_field_sql("SELECT MAX(timestart) FROM {local_bunnyanalytics_sess}
                                       WHERE endreason IS NULL OR endreason <> :imported", ['imported' => 'imported']);
        $recent = $DB->count_records_select('local_bunnyanalytics_sess',
            "timestart >= :since AND (endreason IS NULL OR endreason <> :imported)",
            ['since' => time() - 7 * DAYSECS, 'imported' => 'imported']);
        return [$latest ? (int) $latest : null, $recent];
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
     * SQL limiting sessions (alias s) to a course's students (see {@see student_ids_sql()}), a period, and
     * optionally one student and/or video.
     *
     * @param int $courseid
     * @param period $period
     * @param int $userid 0 for all
     * @param string $videoguid '' for all
     * @return array [joins, where, params]
     */
    protected static function session_filter(int $courseid, period $period, int $userid = 0, string $videoguid = ''): array {
        [$studentsql, $studentparams] = self::student_ids_sql($courseid);
        $joins = '';
        $where = ['s.courseid = :filtercourseid', "s.userid IN ($studentsql)"];
        $params = array_merge($studentparams, ['filtercourseid' => $courseid]);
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
        $rs = $DB->get_recordset_sql("SELECT " . self::TOTALS_FIELDS . "
                                        FROM {local_bunnyanalytics_sess} s
                                             $joins
                                       WHERE $where", $params);
        return self::aggregate($rs);
    }

    /**
     * One user's own totals per video in a course, all time (for the student's "My video progress" page).
     * Same calculation and completion rule as the staff summary; no student filter, as this is the user's
     * own data.
     *
     * @param int $courseid
     * @param int $userid
     * @return array videoguid => stdClass (see {@see period_totals()})
     */
    public static function own_totals(int $courseid, int $userid): array {
        global $DB;
        $rs = $DB->get_recordset_sql("SELECT " . self::TOTALS_FIELDS . "
                                        FROM {local_bunnyanalytics_sess} s
                                       WHERE s.courseid = :courseid AND s.userid = :userid",
            ['courseid' => $courseid, 'userid' => $userid]);
        $out = [];
        foreach (self::aggregate($rs) as $t) {
            $out[$t->videoguid] = $t;
        }
        return $out;
    }

    /**
     * Adds up sessions per student and video (closes the recordset).
     *
     * @param \moodle_recordset $rs sessions with {@see TOTALS_FIELDS}
     * @return array of stdClass
     */
    protected static function aggregate(\moodle_recordset $rs): array {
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
        foreach ($totals as $t) {
            $length = isset($info[$t->videoguid]) ? (float) $info[$t->videoguid]->length : 0.0;
            $unique = segments::total(segments::merge([], $t->ranges, $length)) + $t->extra;
            $t->percentwatched = $length > 0 ? round(min(100, $unique / $length * 100), 2) : 0.0;
            $t->completed = self::is_completed($t->percentwatched) ? 1 : 0;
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
     * Ids of the course's students with an active enrolment (staff and site admins left out).
     *
     * @param int $courseid
     * @return int[]
     */
    public static function learner_ids(int $courseid): array {
        global $DB;
        [$sql, $params] = self::student_ids_sql($courseid, true);
        return array_map('intval', $DB->get_fieldset_sql($sql, $params));
    }

    /**
     * Number of students enrolled in the course (the "enrolled" in "x / enrolled").
     *
     * @param int $courseid
     * @return int
     */
    public static function count_learners(int $courseid): int {
        return count(self::learner_ids($courseid));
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

    // Portal API (see classes/portal_api.php): same definitions as the report pages, across courses.

    /**
     * Sessions that have not been updated since this time and are not closed also count as finished.
     *
     * @return int
     */
    public static function finished_cutoff(): int {
        $idle = hook_callbacks::idle_timeout();
        return time() - ($idle > 0 ? $idle * 60 + 60 : HOURSECS);
    }

    /**
     * Ids of the courses that have viewing sessions (and still exist).
     *
     * @return int[]
     */
    public static function courses_with_sessions(): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql("SELECT DISTINCT s.courseid
                                                            FROM {local_bunnyanalytics_sess} s
                                                            JOIN {course} c ON c.id = s.courseid
                                                        ORDER BY s.courseid"));
    }

    /**
     * Sessions and last viewing in a course (all time, staff left out).
     *
     * @param int $courseid
     * @return array [sessions, lastviewed]
     */
    public static function course_activity(int $courseid): array {
        global $DB;
        [$joins, $where, $params] = self::session_filter($courseid, new period());
        $row = $DB->get_record_sql("SELECT COUNT(1) AS sessions, MAX(s.timeend) AS lastviewed
                                      FROM {local_bunnyanalytics_sess} s
                                           $joins
                                     WHERE $where", $params);
        return [(int) $row->sessions, $row->lastviewed ? (int) $row->lastviewed : null];
    }

    /**
     * Moodle user ids for a student ID (ID number, or username for users without an ID number).
     *
     * @param string $studentid
     * @return int[]
     */
    public static function user_ids_by_student_id(string $studentid): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_select('user', 'id',
            "deleted = 0 AND (idnumber = :idnumber OR (idnumber = :empty AND username = :username))",
            ['idnumber' => $studentid, 'empty' => '', 'username' => $studentid]));
    }

    /**
     * Finished viewing sessions for the portal API, oldest id first.
     *
     * With $sinceid, only sessions with a higher id are returned, and the list stops just before the oldest
     * session that is still in progress, so a client that remembers the last id it received never misses a
     * session that finishes later.
     *
     * @param int $courseid 0 for all courses
     * @param int[]|null $userids null for all students
     * @param string $videoguid '' for all videos
     * @param period $period on session start
     * @param int|null $sinceid
     * @param int $limitfrom
     * @param int $limitnum
     * @return array [rows, total (null with $sinceid)]
     */
    public static function finished_sessions(int $courseid, ?array $userids, string $videoguid, period $period,
            ?int $sinceid, int $limitfrom, int $limitnum): array {
        global $DB;
        if ($userids !== null && !$userids) {
            return [[], $sinceid === null ? 0 : null];
        }
        // Students only, course by course (staff and site admins left out, as on the report pages).
        $where = [];
        $params = [];
        $percourse = [];
        foreach ($courseid ? [$courseid] : self::courses_with_sessions() as $n => $cid) {
            [$studentsql, $studentparams] = self::student_ids_sql($cid);
            $percourse[] = "(s.courseid = :course{$n} AND s.userid IN ($studentsql))";
            $params = array_merge($params, $studentparams, ["course{$n}" => $cid]);
        }
        if (!$percourse) {
            return [[], $sinceid === null ? 0 : null];
        }
        $where[] = '(' . implode(' OR ', $percourse) . ')';
        if ($userids !== null) {
            [$insql, $inparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'user');
            $where[] = "s.userid $insql";
            $params += $inparams;
        }
        if ($videoguid !== '') {
            $where[] = 's.videoguid = :videoguid';
            $params['videoguid'] = $videoguid;
        }
        [$psql, $pparams] = $period->sql('s.timestart');
        if ($psql !== '') {
            $where[] = $psql;
            $params += $pparams;
        }
        if ($sinceid !== null) {
            $where[] = 's.id > :sinceid';
            $params['sinceid'] = $sinceid;
        }
        $cutoff = self::finished_cutoff();
        $base = $where ? implode(' AND ', $where) : '1 = 1';
        if ($sinceid !== null) {
            // Stop before the oldest session that is still in progress.
            $open = $DB->get_field_sql("SELECT MIN(s.id) FROM {local_bunnyanalytics_sess} s
                                         WHERE $base AND s.closed = 0 AND s.timeend >= :opencutoff",
                $params + ['opencutoff' => $cutoff]);
            if ($open) {
                $base .= ' AND s.id < :openid';
                $params['openid'] = (int) $open;
            }
        }
        $base .= ' AND (s.closed = 1 OR s.timeend < :cutoff)';
        $params['cutoff'] = $cutoff;

        $total = $sinceid === null
            ? $DB->count_records_sql("SELECT COUNT(1) FROM {local_bunnyanalytics_sess} s WHERE $base", $params) : null;
        $namefields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $rows = $DB->get_records_sql("SELECT s.id, s.courseid, " . substr(self::LOG_FIELDS, strlen('s.id, ')) . ",
                                             u.idnumber, u.username, $namefields
                                        FROM {local_bunnyanalytics_sess} s
                                        JOIN {user} u ON u.id = s.userid
                                       WHERE $base
                                    ORDER BY s.id ASC", $params, $limitfrom, $limitnum);
        $rows = self::add_titles(array_values($rows));
        foreach ($rows as $row) {
            $row->percent = $row->length > 0 ? min(100, (float) $row->uniqueseconds / $row->length * 100) : null;
            $row->watched = self::is_recorded($row) ? (float) $row->activeseconds : null;
        }
        return [$rows, $total];
    }

    /**
     * Videos for the portal API: all known videos, or those with sessions in one course.
     *
     * @param int $courseid 0 for all
     * @return array of stdClass with videoguid, libraryid, title, bunnytitle, length
     */
    public static function api_videos(int $courseid): array {
        global $DB;
        if ($courseid) {
            $guids = $DB->get_fieldset_sql("SELECT DISTINCT videoguid FROM {local_bunnyanalytics_sess} WHERE courseid = ?",
                [$courseid]);
        } else {
            $guids = $DB->get_fieldset_sql("SELECT videoguid FROM {local_bunnyanalytics_videos}");
        }
        $rows = self::add_titles(array_map(fn($g) => (object) ['videoguid' => $g], $guids));
        usort($rows, fn($a, $b) => strcasecmp($a->title, $b->title) ?: strcmp($a->videoguid, $b->videoguid));
        return $rows;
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
     * "Untitled video …"), ->bunnytitle (Bunny's title or null), ->tooltip, ->libraryid, ->length and
     * ->missing (no longer in Bunny).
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
            $row->bunnytitle = $hastitle ? $video->title : null;
            $row->libraryid = $video ? (int) $video->libraryid : 0;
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
