<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * Formats report values: dates as dd/mm/yyyy (hh:mm), durations as "12 min 5 s" on screen and h:mm:ss in downloads.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class format {

    /** @var string Shown for missing values. */
    const NONE = '–';

    /** @var string File extensions removed from video titles. */
    const VIDEO_EXTENSIONS = 'mp4|m4v|mov|mkv|avi|webm|wmv|flv|mpg|mpeg';

    /**
     * Percentage with one decimal.
     *
     * @param mixed $value
     * @return string
     */
    public static function percent($value): string {
        return $value === null ? self::NONE : format_float((float) $value, 1) . '%';
    }

    /**
     * Date and time as dd/mm/yyyy hh:mm.
     *
     * @param mixed $time
     * @return string
     */
    public static function datetime($time): string {
        return empty($time) ? self::NONE : userdate((int) $time, get_string('strftimedatetimeformal', 'local_bunnyanalytics'));
    }

    /**
     * A YYYYMMDD integer as dd/mm/yyyy.
     *
     * @param int $statdate
     * @return string
     */
    public static function statdate(int $statdate): string {
        return sprintf('%02d/%02d/%04d', $statdate % 100, intdiv($statdate, 100) % 100, intdiv($statdate, 10000));
    }

    /**
     * Whole number.
     *
     * @param mixed $value
     * @return string
     */
    public static function number($value): string {
        return $value === null ? self::NONE : (string) (int) round((float) $value);
    }

    /**
     * Length of time: "45 s", "12 min 5 s", "1 h 2 min" on screen; "h:mm:ss" for downloads.
     *
     * @param mixed $seconds null for "–"
     * @param bool $plain download format (h:mm:ss)
     * @return string
     */
    public static function duration($seconds, bool $plain = false): string {
        if ($seconds === null) {
            return self::NONE;
        }
        $seconds = max(0, (int) round((float) $seconds));
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        if ($plain) {
            return sprintf('%d:%02d:%02d', $h, $m, $s);
        }
        $c = 'local_bunnyanalytics';
        if ($h) {
            return get_string('duration_hm', $c, (object) ['h' => $h, 'm' => $m]);
        }
        if ($m) {
            return get_string('duration_ms', $c, (object) ['m' => $m, 's' => $s]);
        }
        return get_string('duration_s', $c, $s);
    }

    /**
     * Time watched, or "Not recorded" when it was not measured (sessions recorded before 0.2.0).
     *
     * @param mixed $seconds null when not recorded
     * @param bool $plain download format
     * @return string
     */
    public static function watchtime($seconds, bool $plain = false): string {
        return $seconds === null ? get_string('notrecorded', 'local_bunnyanalytics') : self::duration($seconds, $plain);
    }

    /**
     * Position in the video, e.g. "4:05" or "1:02:30".
     *
     * @param mixed $seconds
     * @return string
     */
    public static function position($seconds): string {
        $seconds = max(0, (int) floor((float) $seconds));
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;
        return $h ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }

    /**
     * Yes / No.
     *
     * @param mixed $value
     * @return string
     */
    public static function yesno($value): string {
        return get_string($value ? 'yes' : 'no');
    }

    /**
     * Not started / In progress / Completed.
     *
     * @param \stdClass $row with sessions and completed (null if never watched)
     * @return string
     */
    public static function status(\stdClass $row): string {
        if (empty($row->sessions)) {
            return get_string('status_notstarted', 'local_bunnyanalytics');
        }
        return get_string($row->completed ? 'status_completed' : 'status_inprogress', 'local_bunnyanalytics');
    }

    /**
     * Why a session ended.
     *
     * @param string|null $reason
     * @return string
     */
    public static function endreason(?string $reason): string {
        $known = ['paused', 'idle', 'hidden', 'closed', 'ended', 'imported'];
        if ($reason === null || !in_array($reason, $known, true)) {
            return get_string('reason_none', 'local_bunnyanalytics');
        }
        return get_string('reason_' . $reason, 'local_bunnyanalytics');
    }

    /**
     * How a session ended, or "In progress" while it is still open.
     *
     * @param \stdClass $session with closed, timeend and endreason
     * @return string
     */
    public static function session_end(\stdClass $session): string {
        if (empty($session->closed) && !\local_bunnyanalytics\external\log_events::is_stale($session, time())) {
            return get_string('reason_inprogress', 'local_bunnyanalytics');
        }
        return self::endreason($session->endreason);
    }

    /**
     * A clean display title from a Bunny title: no file extension, spaces instead of underscores,
     * no trailing "Final". E.g. "Lecture_03_Sets_FINAL.mp4" becomes "Lecture 03 Sets".
     *
     * @param string $title
     * @return string the original title if nothing would be left
     */
    public static function clean_title(string $title): string {
        $clean = preg_replace('/\.(' . self::VIDEO_EXTENSIONS . ')$/i', '', trim($title));
        $clean = str_replace('_', ' ', $clean);
        $clean = preg_replace('/[\s\-.]*\bfinal$/i', '', trim($clean));
        $clean = trim(preg_replace('/\s+/u', ' ', $clean), " \t-.");
        return $clean !== '' ? $clean : $title;
    }
}
