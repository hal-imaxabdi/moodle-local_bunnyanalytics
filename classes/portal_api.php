<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * Read-only JSON API for the university portal (served by /local/bunnyanalytics/api.php). See docs/API.md.
 *
 * - Refused unless enabled, a token is set, the token matches (hash_equals) and, if configured, the
 *   client IP is allowed.
 * - All numbers come from {@see report}, so they always match the report pages.
 * - Every response is built from an explicit list of fields; nothing else (emails, API keys, other user
 *   fields) is ever returned.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class portal_api {

    /** @var string Plugin. */
    const COMPONENT = 'local_bunnyanalytics';

    /** @var string[] Supported actions. */
    const ACTIONS = ['courses', 'videos', 'sessions', 'summary'];

    /** @var int Default sessions per request. */
    const DEFAULT_PERPAGE = 100;

    /** @var int Maximum sessions per request. */
    const MAX_PERPAGE = 500;

    /** @var int Access times are written to the config at most this often (seconds). */
    const ACCESS_WRITE_INTERVAL = 60;

    /**
     * Answers the current request and sends the JSON response.
     */
    public static function serve(): void {
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
                throw new portal_api_exception('Only GET requests are supported.', 405);
            }
            self::authenticate();
            $data = self::handle(self::string_param('action', true));
            self::note_access('apilastaccess');
            self::send(200, $data);
        } catch (portal_api_exception $e) {
            if ($e->status === 401 || $e->status === 403) {
                self::note_access('apilastrejected');
            }
            self::send($e->status, ['error' => $e->getMessage(), 'code' => $e->status]);
        } catch (\Throwable $e) {
            // Never reveal internal details to the client.
            self::send(500, ['error' => 'Internal error.', 'code' => 500]);
        }
    }

    /**
     * Checks that the API is enabled, the IP is allowed and the token is right.
     *
     * @throws portal_api_exception
     */
    protected static function authenticate(): void {
        if ((string) get_config(self::COMPONENT, 'apienabled') !== '1') {
            throw new portal_api_exception('The portal API is disabled.', 403);
        }
        $expected = trim((string) get_config(self::COMPONENT, 'apitoken'));
        if ($expected === '') {
            throw new portal_api_exception('No portal API token is configured.', 403);
        }
        $allowed = trim(str_replace("\r", '', (string) get_config(self::COMPONENT, 'apiallowedips')));
        if ($allowed !== '') {
            $ip = getremoteaddr(null);
            if (!$ip || !\core\ip_utils::is_ip_in_subnet_list($ip, $allowed)) {
                throw new portal_api_exception('Access from this IP address is not allowed.', 403);
            }
        }
        $given = self::given_token();
        if ($given === '' || !hash_equals($expected, $given)) {
            throw new portal_api_exception('Invalid or missing token.', 401);
        }
    }

    /**
     * The token sent by the client: "Authorization: Bearer ..." header (preferred), "X-Api-Token" header,
     * or the "token" URL parameter.
     *
     * @return string
     */
    protected static function given_token(): string {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (!empty($_SERVER[$key]) && preg_match('/^Bearer\s+(\S+)$/i', trim($_SERVER[$key]), $m)) {
                return $m[1];
            }
        }
        if (!empty($_SERVER['HTTP_X_API_TOKEN']) && is_string($_SERVER['HTTP_X_API_TOKEN'])) {
            return trim($_SERVER['HTTP_X_API_TOKEN']);
        }
        $token = $_GET['token'] ?? '';
        return is_string($token) ? trim($token) : '';
    }

    /**
     * Runs an action.
     *
     * @param string $action
     * @return array response data
     * @throws portal_api_exception
     */
    protected static function handle(string $action): array {
        switch ($action) {
            case 'courses':
                return self::courses();
            case 'videos':
                return self::videos();
            case 'sessions':
                return self::sessions();
            case 'summary':
                return self::summary();
        }
        throw new portal_api_exception('Unknown action. Use one of: ' . implode(', ', self::ACTIONS) . '.', 400);
    }

    /**
     * Action "courses": courses with viewing data.
     *
     * @return array
     */
    protected static function courses(): array {
        global $DB;
        $courses = [];
        foreach (report::courses_with_sessions() as $courseid) {
            $course = $DB->get_record('course', ['id' => $courseid], 'id, shortname, fullname');
            if (!$course || $course->id == SITEID) {
                continue;
            }
            [$sessions, $lastviewed] = report::course_activity($courseid);
            $context = \context_course::instance($courseid);
            $courses[] = [
                'id' => (int) $course->id,
                'shortname' => format_string($course->shortname, true, ['context' => $context, 'escape' => false]),
                'fullname' => format_string($course->fullname, true, ['context' => $context, 'escape' => false]),
                'students' => report::count_learners($courseid),
                'sessions' => $sessions,
                'lastviewed' => $lastviewed,
            ];
        }
        return ['action' => 'courses', 'count' => count($courses), 'courses' => $courses];
    }

    /**
     * Action "videos": known videos, optionally only those with sessions in one course.
     *
     * @return array
     */
    protected static function videos(): array {
        $courseid = self::course_param(false);
        $videos = [];
        foreach (report::api_videos($courseid) as $v) {
            $videos[] = [
                'libraryid' => $v->libraryid ?: null,
                'videoid' => $v->videoguid,
                'title' => $v->title,
                'originaltitle' => $v->bunnytitle,
                'length' => $v->length ?: null,
            ];
        }
        return ['action' => 'videos', 'courseid' => $courseid ?: null, 'count' => count($videos), 'videos' => $videos];
    }

    /**
     * Action "sessions": finished viewing sessions, by page or since an id.
     *
     * @return array
     */
    protected static function sessions(): array {
        $courseid = self::course_param(false);
        $studentid = self::string_param('studentid', false);
        $userids = $studentid !== '' ? report::user_ids_by_student_id($studentid) : null;
        $videoguid = self::video_param();
        $from = self::int_param('from', null);
        $to = self::int_param('to', null);
        $sinceid = self::int_param('sinceid', null);
        $page = self::int_param('page', 0);
        $perpage = self::int_param('perpage', self::DEFAULT_PERPAGE, 1, self::MAX_PERPAGE);
        if ($sinceid !== null && $page > 0) {
            throw new portal_api_exception('Use either "page" or "sinceid", not both.', 400);
        }

        [$rows, $total] = report::finished_sessions($courseid, $userids, $videoguid, period::from_times($from, $to),
            $sinceid, $sinceid === null ? $page * $perpage : 0, $perpage);
        $sessions = [];
        foreach ($rows as $r) {
            $sessions[] = [
                'id' => (int) $r->id,
                'courseid' => (int) $r->courseid,
                'studentid' => report::student_id($r),
                'studentname' => fullname($r),
                'videoid' => $r->videoguid,
                'title' => $r->title,
                'start' => (int) $r->timestart,
                'end' => (int) $r->timeend,
                'timewatched' => $r->watched === null ? null : (int) round($r->watched),
                'coverage' => $r->percent === null ? null : round($r->percent, 1),
                'pauses' => (int) $r->pauses,
                'rewinds' => (int) $r->rewinds,
                'replays' => (int) $r->replays,
                'endedbecause' => (string) $r->endreason !== '' ? $r->endreason : null,
            ];
        }

        $out = ['action' => 'sessions', 'count' => count($sessions), 'perpage' => $perpage];
        if ($sinceid === null) {
            $out += ['page' => $page, 'total' => $total];
        } else {
            $last = $sessions ? end($sessions)['id'] : $sinceid;
            $out += ['sinceid' => $sinceid, 'nextsinceid' => $last, 'more' => count($sessions) === $perpage];
        }
        return $out + ['sessions' => $sessions];
    }

    /**
     * Action "summary": per-video and per-student totals of one course, as on the Summary tab.
     *
     * @return array
     */
    protected static function summary(): array {
        $courseid = self::course_param(true);
        $from = self::int_param('from', null);
        $to = self::int_param('to', null);
        $period = period::from_times($from, $to);

        $videos = [];
        foreach (report::course_videos($courseid, $period) as $v) {
            $videos[] = [
                'videoid' => $v->videoguid,
                'title' => $v->title,
                'studentsstarted' => (int) $v->started,
                'studentscompleted' => (int) $v->completions,
                'averagecoverage' => round((float) $v->avgpercent, 1),
                'averagetimewatched' => $v->avgwatchtime === null ? null : (int) round($v->avgwatchtime),
                'lastviewed' => $v->lastwatched ? (int) $v->lastwatched : null,
            ];
        }
        $students = [];
        foreach (report::course_students($courseid, $period) as $s) {
            $students[] = [
                'studentid' => report::student_id($s),
                'studentname' => fullname($s),
                'videosstarted' => (int) $s->videos,
                'videoscompleted' => (int) $s->completed,
                'totaltimewatched' => $s->watchtime === null ? null : (int) $s->watchtime,
                'sessions' => (int) $s->sessions,
                'lastviewed' => $s->lastwatched ? (int) $s->lastwatched : null,
            ];
        }
        return [
            'action' => 'summary',
            'courseid' => $courseid,
            'from' => $from,
            'to' => $to,
            'enrolled' => report::count_learners($courseid),
            'videos' => $videos,
            'students' => $students,
        ];
    }

    /**
     * A URL parameter as a string (arrays are refused).
     *
     * @param string $name
     * @param bool $required
     * @return string '' if absent
     * @throws portal_api_exception
     */
    protected static function string_param(string $name, bool $required): string {
        $raw = $_GET[$name] ?? '';
        if (!is_string($raw)) {
            throw new portal_api_exception("Parameter \"$name\" must be a single value.", 400);
        }
        $raw = trim($raw);
        if ($raw === '' && $required) {
            throw new portal_api_exception("Parameter \"$name\" is required.", 400);
        }
        if (\core_text::strlen($raw) > 100) {
            throw new portal_api_exception("Parameter \"$name\" is too long.", 400);
        }
        return $raw;
    }

    /**
     * A whole-number URL parameter.
     *
     * @param string $name
     * @param int|null $default when absent
     * @param int $min
     * @param int|null $max
     * @return int|null
     * @throws portal_api_exception
     */
    protected static function int_param(string $name, ?int $default, int $min = 0, ?int $max = null): ?int {
        $raw = self::string_param($name, false);
        if ($raw === '') {
            return $default;
        }
        if (!preg_match('/^\d{1,10}$/', $raw)) {
            throw new portal_api_exception("Parameter \"$name\" must be a whole number.", 400);
        }
        $value = (int) $raw;
        if ($value < $min || ($max !== null && $value > $max)) {
            $range = $max === null ? "at least $min" : "between $min and $max";
            throw new portal_api_exception("Parameter \"$name\" must be $range.", 400);
        }
        return $value;
    }

    /**
     * The "courseid" parameter, checked against existing courses.
     *
     * @param bool $required
     * @return int 0 if absent
     * @throws portal_api_exception
     */
    protected static function course_param(bool $required): int {
        global $DB;
        $courseid = self::int_param('courseid', null, 1);
        if ($courseid === null) {
            if ($required) {
                throw new portal_api_exception('Parameter "courseid" is required.', 400);
            }
            return 0;
        }
        if ($courseid == SITEID || !$DB->record_exists('course', ['id' => $courseid])) {
            throw new portal_api_exception('Unknown course.', 404);
        }
        return $courseid;
    }

    /**
     * The "videoid" parameter (a Bunny video GUID).
     *
     * @return string '' if absent
     * @throws portal_api_exception
     */
    protected static function video_param(): string {
        $guid = strtolower(self::string_param('videoid', false));
        if ($guid !== '' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $guid)) {
            throw new portal_api_exception('Parameter "videoid" must be a Bunny video ID (GUID).', 400);
        }
        return $guid;
    }

    /**
     * Remembers when the API was last called (at most one config write per minute).
     *
     * @param string $name apilastaccess or apilastrejected
     */
    protected static function note_access(string $name): void {
        try {
            $last = (int) get_config(self::COMPONENT, $name);
            if (time() - $last >= self::ACCESS_WRITE_INTERVAL) {
                set_config($name, time(), self::COMPONENT);
            }
        } catch (\Throwable $e) {
            // Recording access must never break the response.
            return;
        }
    }

    /**
     * Sends a JSON response.
     *
     * @param int $status HTTP status
     * @param array $data
     */
    protected static function send(int $status, array $data): void {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            if ($status === 405) {
                header('Allow: GET');
            }
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
