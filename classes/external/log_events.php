<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bunnyanalytics\hook_callbacks;
use local_bunnyanalytics\segments;
use local_bunnyanalytics\summary;

/**
 * Receives a batch from the browser for one viewing session and updates it.
 *
 * One session row = one viewing visit. While it is active, pauses, rewinds, replays and watch time
 * are added to that row. It is closed (and never changed again) when the page is closed or reloaded,
 * or after the video was paused or the student inactive for longer than the inactivity setting.
 * The next play after that always comes with a new session id, so it creates a new row.
 *
 * The browser cannot be trusted: a batch never adds more watch time than the real time since the
 * session's previous update (plus a small margin), and never more than one send interval's worth.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class log_events extends external_api {

    /** @var string[] Event types the tracker may send. */
    const EVENT_TYPES = ['play', 'pause', 'ended', 'replay', 'rewind', 'seek'];

    /** @var string[] Reasons a session stopped. */
    const END_REASONS = ['paused', 'idle', 'hidden', 'closed', 'ended'];

    /** @var int Seconds of slack after the inactivity time before a silent session counts as over. */
    const STALE_MARGIN = 60;

    /** @var int Max events per request, to limit abuse. */
    const MAX_EVENTS = 200;

    /** @var int Seconds of slack allowed on top of the real time between two updates. */
    const TIME_MARGIN = 5;

    /** @var int Extra seconds allowed, on top of the send interval, for the first batch of a session. */
    const FIRST_BATCH_MARGIN = 10;

    /** @var float Video seconds that may be covered per real second (allows up to 2x playback speed). */
    const MAX_SPEED = 2.5;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'cmid' => new external_value(PARAM_INT, 'Course module id, 0 if not in an activity', VALUE_DEFAULT, 0),
            'libraryid' => new external_value(PARAM_INT, 'Bunny Stream library id'),
            'videoguid' => new external_value(PARAM_ALPHANUMEXT, 'Bunny video GUID'),
            'sessionid' => new external_value(PARAM_ALPHANUMEXT, 'Random id of this viewing session'),
            'duration' => new external_value(PARAM_FLOAT, 'Video length in seconds', VALUE_DEFAULT, 0),
            'position' => new external_value(PARAM_FLOAT, 'Last known playback position', VALUE_DEFAULT, 0),
            'activeseconds' => new external_value(PARAM_FLOAT, 'Seconds actually watched since the last batch',
                VALUE_DEFAULT, 0),
            'endreason' => new external_value(PARAM_ALPHA, 'Why playback stopped, empty while playing', VALUE_DEFAULT, ''),
            'final' => new external_value(PARAM_BOOL, 'The session ends with this batch', VALUE_DEFAULT, false),
            'events' => new external_multiple_structure(
                new external_single_structure([
                    'type' => new external_value(PARAM_ALPHA, 'play, pause, ended, replay, rewind or seek'),
                    'position' => new external_value(PARAM_FLOAT, 'Position in seconds'),
                    'time' => new external_value(PARAM_INT, 'Client unix time'),
                ]), 'Events', VALUE_DEFAULT, []),
            'segments' => new external_multiple_structure(
                new external_single_structure([
                    'start' => new external_value(PARAM_FLOAT, 'Start second'),
                    'end' => new external_value(PARAM_FLOAT, 'End second'),
                ]), 'Ranges watched since the last batch', VALUE_DEFAULT, []),
        ]);
    }

    /**
     * Records the batch.
     *
     * @param int $courseid
     * @param int $cmid
     * @param int $libraryid
     * @param string $videoguid
     * @param string $sessionid
     * @param float $duration
     * @param float $position
     * @param float $activeseconds
     * @param string $endreason
     * @param bool $final
     * @param array $events
     * @param array $segments
     * @return array
     */
    public static function execute(int $courseid, int $cmid, int $libraryid, string $videoguid, string $sessionid,
            float $duration = 0, float $position = 0, float $activeseconds = 0, string $endreason = '',
            bool $final = false, array $events = [], array $segments = []): array {
        global $DB, $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'cmid' => $cmid, 'libraryid' => $libraryid, 'videoguid' => $videoguid,
            'sessionid' => $sessionid, 'duration' => $duration, 'position' => $position,
            'activeseconds' => $activeseconds, 'endreason' => $endreason, 'final' => $final,
            'events' => $events, 'segments' => $segments,
        ]);

        if ($params['cmid']) {
            $cm = get_coursemodule_from_id('', $params['cmid'], $params['courseid'], false, MUST_EXIST);
            $context = \context_module::instance($cm->id);
        } else {
            $context = \context_course::instance($params['courseid']);
        }
        // Checks the user is logged in and can access this course/activity.
        self::validate_context($context);

        $guid = strtolower($params['videoguid']);
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $guid)) {
            throw new \invalid_parameter_exception('Invalid video GUID');
        }
        $sessionkey = \core_text::substr($params['sessionid'], 0, 64);
        if ($sessionkey === '') {
            throw new \invalid_parameter_exception('Missing session id');
        }
        $userid = (int) $USER->id;
        $courseid = (int) $params['courseid'];
        $params['events'] = array_slice(array_values(array_filter($params['events'],
            fn($e) => in_array($e['type'], self::EVENT_TYPES, true))), 0, self::MAX_EVENTS);

        self::ensure_video($guid, (int) $params['libraryid'], (float) $params['duration']);
        $length = (float) $DB->get_field('local_bunnyanalytics_videos', 'length', ['videoguid' => $guid]);
        if ($length <= 0) {
            $length = max(0.0, (float) $params['duration']);
        }

        $saved = false;
        for ($attempt = 0; $attempt < 2 && !$saved; $attempt++) {
            $now = time();
            $session = $DB->get_record('local_bunnyanalytics_sess', ['userid' => $userid, 'sessionkey' => $sessionkey]);
            if ($session) {
                if ($session->videoguid !== $guid || (int) $session->courseid !== $courseid || $session->closed) {
                    break; // Not this session's video, or the session has ended: leave it untouched.
                }
                if (self::is_stale($session, $now)) {
                    // Paused or silent for longer than the inactivity time: this viewing is over. Close the row
                    // as it was; nothing from this late batch is added (the browser starts a new session).
                    $DB->update_record('local_bunnyanalytics_sess', (object) ['id' => $session->id, 'closed' => 1,
                        'endreason' => (string) $session->endreason !== '' ? $session->endreason : 'idle']);
                    break;
                }
                // Real time since the previous update, but never more than one send interval's worth (a real
                // browser sends at least that often while playing), so an old session id cannot be reused to
                // add hours of watching.
                $allowed = min(max(0, $now - (int) $session->timeend) + self::TIME_MARGIN,
                    hook_callbacks::flush_interval() + self::FIRST_BATCH_MARGIN);
            } else {
                if (!$params['events'] && !$params['segments'] && $params['activeseconds'] <= 0) {
                    break; // Nothing was played yet, so there is no session to record.
                }
                $session = (object) [
                    'userid' => $userid, 'courseid' => $courseid, 'cmid' => (int) $params['cmid'],
                    'videoguid' => $guid, 'sessionkey' => $sessionkey, 'timestart' => $now, 'timeend' => $now,
                    'activeseconds' => 0, 'uniqueseconds' => 0, 'segments' => '[]',
                    'startposition' => self::start_position($params, $length), 'maxposition' => 0,
                    'pauses' => 0, 'rewinds' => 0, 'seeks' => 0, 'replays' => 0, 'reachedend' => 0,
                    'endreason' => null, 'closed' => 0,
                ];
                $allowed = hook_callbacks::flush_interval() + self::FIRST_BATCH_MARGIN;
            }
            self::apply($session, $params, $allowed, $length, $now);
            try {
                if (empty($session->id)) {
                    $session->id = $DB->insert_record('local_bunnyanalytics_sess', $session);
                } else {
                    $DB->update_record('local_bunnyanalytics_sess', $session);
                }
                $saved = true;
            } catch (\dml_write_exception $e) {
                // A parallel request created the session first: try once more as an update.
                if ($attempt > 0) {
                    throw $e;
                }
            }
        }

        if ($saved) {
            self::store_raw_events($userid, $courseid, (int) $params['cmid'], $guid, $sessionkey, $params['events']);
            $summary = summary::rebuild($userid, $courseid, $guid);
        } else {
            $summary = $DB->get_record(summary::TABLE, ['userid' => $userid, 'courseid' => $courseid, 'videoguid' => $guid]);
        }

        return [
            'percentwatched' => $summary ? (float) $summary->percentwatched : 0.0,
            'completed' => $summary ? (bool) $summary->completed : false,
        ];
    }

    /**
     * Adds a batch to a session, never accepting more than the real time allows.
     *
     * @param \stdClass $session
     * @param array $params validated parameters
     * @param float $allowed seconds of watching this batch may add
     * @param float $length video length, 0 if unknown
     * @param int $now
     */
    protected static function apply(\stdClass $session, array $params, float $allowed, float $length, int $now): void {
        $active = min(max(0.0, (float) $params['activeseconds']), $allowed);
        $session->activeseconds = round((float) $session->activeseconds + $active, 1);

        // Watched ranges: at most MAX_SPEED video seconds per allowed real second.
        $budget = $allowed * self::MAX_SPEED;
        $accepted = [];
        foreach ($params['segments'] as $seg) {
            $start = max(0.0, (float) $seg['start']);
            $end = (float) $seg['end'];
            if ($length > 0) {
                $end = min($end, $length);
            }
            if ($end <= $start || $budget <= 0) {
                continue;
            }
            $end = min($end, $start + $budget);
            $budget -= $end - $start;
            $accepted[] = [$start, $end];
        }
        if ($accepted) {
            $existing = json_decode((string) $session->segments, true) ?: [];
            $merged = segments::merge($existing, $accepted, $length);
            $session->segments = json_encode($merged);
            $session->uniqueseconds = round(segments::total($merged), 2);
        }

        $furthest = max((float) $session->maxposition, (float) $params['position']);
        foreach ($params['events'] as $e) {
            $furthest = max($furthest, (float) $e['position']);
            switch ($e['type']) {
                case 'pause':
                    $session->pauses++;
                    break;
                case 'rewind':
                    $session->rewinds++;
                    break;
                case 'seek':
                    $session->seeks++;
                    break;
                case 'replay':
                    $session->replays++;
                    break;
                case 'ended':
                    $session->reachedend = 1;
                    break;
            }
        }
        if ($length > 0) {
            $furthest = min($furthest, $length);
        }
        $session->maxposition = round(max(0.0, $furthest), 2);

        $reason = in_array($params['endreason'], self::END_REASONS, true) ? $params['endreason'] : null;
        $session->endreason = $reason;
        if ($reason === 'ended') {
            $session->reachedend = 1;
        }
        if (!empty($params['final'])) {
            $session->closed = 1;
            if ($reason === null) {
                $session->endreason = 'closed';
            }
        }
        $session->timeend = $now;
    }

    /**
     * Whether an open session has been silent for longer than the inactivity time, so it counts as over.
     *
     * @param \stdClass $session
     * @param int $now
     * @return bool
     */
    public static function is_stale(\stdClass $session, int $now): bool {
        $idle = hook_callbacks::idle_timeout();
        return $idle > 0 && $now - (int) $session->timeend > $idle * 60 + self::STALE_MARGIN;
    }

    /**
     * Where in the video a new session started: the first play event, else the first watched range.
     *
     * @param array $params validated parameters
     * @param float $length video length, 0 if unknown
     * @return float
     */
    protected static function start_position(array $params, float $length): float {
        $start = null;
        foreach ($params['events'] as $e) {
            if ($e['type'] === 'play') {
                $start = (float) $e['position'];
                break;
            }
        }
        if ($start === null && $params['segments']) {
            $start = (float) $params['segments'][0]['start'];
        }
        if ($start === null) {
            $start = (float) $params['position'];
        }
        $start = max(0.0, $start);
        return round($length > 0 ? min($start, $length) : $start, 2);
    }

    /**
     * Makes sure the video has a row, so its length and (later) title are kept even if Bunny removes it.
     *
     * @param string $guid
     * @param int $libraryid
     * @param float $duration length reported by the player
     */
    protected static function ensure_video(string $guid, int $libraryid, float $duration): void {
        global $DB;
        $length = (int) round(max(0, $duration));
        $video = $DB->get_record('local_bunnyanalytics_videos', ['videoguid' => $guid], 'id, length');
        if ($video) {
            if ((int) $video->length === 0 && $length > 0) {
                $DB->set_field('local_bunnyanalytics_videos', 'length', $length, ['id' => $video->id]);
            }
            return;
        }
        try {
            $DB->insert_record('local_bunnyanalytics_videos', (object) [
                'libraryid' => max(0, $libraryid),
                'videoguid' => $guid,
                'title' => '',
                'length' => $length,
                'bunnyviews' => 0,
                'totalwatchtime' => 0,
                'engagementscore' => null,
                'timefetched' => 0,
                'timemissing' => 0,
            ]);
        } catch (\dml_write_exception $e) {
            // Created by a parallel request.
            return;
        }
    }

    /**
     * Keeps the raw events, if that setting is on.
     *
     * @param int $userid
     * @param int $courseid
     * @param int $cmid
     * @param string $guid
     * @param string $sessionkey
     * @param array $events
     */
    protected static function store_raw_events(int $userid, int $courseid, int $cmid, string $guid,
            string $sessionkey, array $events): void {
        global $DB;
        if (!$events || get_config('local_bunnyanalytics', 'storerawevents') === '0') {
            return;
        }
        $now = time();
        $rows = [];
        foreach ($events as $e) {
            $rows[] = (object) [
                'userid' => $userid,
                'courseid' => $courseid,
                'cmid' => $cmid,
                'videoguid' => $guid,
                'sessionid' => $sessionkey,
                'eventtype' => $e['type'],
                'position' => round(max(0, $e['position']), 2),
                'timecreated' => $now,
            ];
        }
        $DB->insert_records('local_bunnyanalytics_events', $rows);
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'percentwatched' => new external_value(PARAM_FLOAT, 'Unique percent of the video watched'),
            'completed' => new external_value(PARAM_BOOL, 'Whether the completion threshold is reached'),
        ]);
    }
}
