<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics\output;

use local_bunnyanalytics\course_videos;
use local_bunnyanalytics\report;

/**
 * "My video progress": one student's own progress on the videos of a course, grouped by activity.
 *
 * Built for the logged-in user only (my.php passes $USER->id; there is no way to ask for another user).
 * Uses the same totals and completion rule as the staff Summary ({@see report::own_totals()},
 * {@see report::is_completed()}).
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class my_progress implements \renderable, \templatable {

    /** @var int Above this many videos an activity shows only its count, not one bar segment per video. */
    const MAX_SEGMENTS = 12;

    /** @var float Circumference of the progress ring (radius 28 in a 64 x 64 box). */
    const RING_LENGTH = 175.93;

    /** @var \stdClass Course. */
    protected $course;

    /** @var int The logged-in user. */
    protected $userid;

    /**
     * Constructor.
     *
     * @param \stdClass $course
     * @param int $userid the logged-in user ($USER->id)
     */
    public function __construct(\stdClass $course, int $userid) {
        $this->course = $course;
        $this->userid = $userid;
    }

    /**
     * The course's videos grouped by activity in course order, with this user's progress on each.
     *
     * @return array of stdClass {name, type, videos: array of stdClass}
     */
    public function groups(): array {
        $totals = report::own_totals((int) $this->course->id, $this->userid);
        $groups = course_videos::in_course($this->course, $this->userid);

        $all = [];
        foreach ($groups as $group) {
            foreach ($group->videos as $v) {
                $all[] = $v;
            }
        }
        report::add_titles($all);

        foreach ($groups as $group) {
            foreach ($group->videos as $v) {
                $t = $totals[$v->videoguid] ?? null;
                $v->started = $t !== null;
                $v->coverage = $t ? (float) $t->percentwatched : 0.0;
                $v->completed = $t && report::is_completed($v->coverage);
                $v->watchtime = $t ? $t->watchtime : null;
                $v->timelast = $t ? (int) $t->timelast : 0;
            }
            // Videos found only through viewings follow those found in the content, by title.
            usort($group->videos, fn($a, $b) => ($b->fromcontent <=> $a->fromcontent)
                ?: ($a->fromcontent ? 0 : strnatcasecmp(report::display_title($a), report::display_title($b))));
        }
        return $groups;
    }

    /**
     * Data for templates/my_progress.mustache.
     *
     * @param \renderer_base $output
     * @return array
     */
    public function export_for_template(\renderer_base $output): array {
        $c = 'local_bunnyanalytics';
        $groups = $this->groups();

        // The one video to highlight (the first in progress, in course order) and the one activity to open:
        // the activity of that video, otherwise the first activity not fully completed.
        $current = null;
        $open = null;
        foreach ($groups as $i => $group) {
            foreach ($group->videos as $v) {
                if ($current === null && $v->started && !$v->completed) {
                    $current = $v;
                    $open = $i;
                }
            }
        }
        if ($open === null) {
            foreach ($groups as $i => $group) {
                if (array_filter($group->videos, fn($v) => !$v->completed)) {
                    $open = $i;
                    break;
                }
            }
        }

        $total = 0;
        $completed = 0;
        $seconds = 0;
        $timelast = 0;
        $cards = [];
        foreach ($groups as $i => $group) {
            $rows = [];
            $segments = [];
            $done = 0;
            foreach ($group->videos as $n => $v) {
                $percent = (int) floor($v->coverage);
                $inprogress = $v->started && !$v->completed;
                if ($v->completed) {
                    $status = get_string('mystatus_completed', $c);
                    $segment = 'lba-seg-done text-success';
                } else if ($inprogress) {
                    $status = get_string('mystatus_inprogress', $c) . ', ' . get_string('mycoverage', $c, $percent);
                    $segment = 'lba-seg-partial text-primary';
                } else {
                    $status = get_string('mystatus_notstarted', $c);
                    $segment = 'lba-seg-none text-secondary';
                }
                $rows[] = [
                    'number' => $n + 1,
                    'title' => report::display_title($v),
                    'url' => $v->url->out(false),
                    'completed' => $v->completed,
                    'inprogress' => $inprogress,
                    'notstarted' => !$v->started,
                    'percent' => $percent,
                    'statustext' => $status,
                    'current' => $v === $current,
                ];
                $segments[] = ['class' => $segment];
                $done += $v->completed ? 1 : 0;
                $seconds += (int) ($v->watchtime ?? 0);
                $timelast = max($timelast, $v->timelast);
            }
            $count = count($rows);
            $total += $count;
            $completed += $done;
            $videos = get_string($count === 1 ? 'myvideocount_one' : 'myvideocount', $c, $count);
            $cards[] = [
                'id' => 'local-bunnyanalytics-mygroup-' . $i,
                'name' => $group->name,
                'meta' => $group->type !== '' ? get_string('mygroupmeta', $c, (object) ['type' => $group->type,
                    'videos' => $videos]) : $videos,
                'count' => get_string('mygroupcount', $c, (object) ['completed' => $done, 'total' => $count]),
                'countlabel' => get_string('mycompleted', $c, (object) ['completed' => $done, 'total' => $count]),
                'showsegments' => $count <= self::MAX_SEGMENTS,
                'segments' => $segments,
                'expanded' => $i === $open,
                'videos' => $rows,
            ];
        }

        $percent = $total ? (int) round($completed / $total * 100) : 0;
        return [
            'hasvideos' => $total > 0,
            'percent' => $percent,
            'percenttext' => get_string('mypercent', $c, $percent),
            'ringlength' => self::RING_LENGTH,
            'ringoffset' => round(self::RING_LENGTH * (1 - $percent / 100), 2),
            'completedvalue' => get_string('mycompletedvalue', $c, (object) ['completed' => $completed, 'total' => $total]),
            'timewatched' => self::time_watched($seconds),
            'lastwatched' => $timelast ? self::last_watched($timelast) : get_string('mynone', $c),
            'groups' => $cards,
        ];
    }

    /**
     * Time watched in whole minutes: "38 min", "1 h 12 min", "0 min".
     *
     * @param int $seconds
     * @return string
     */
    public static function time_watched(int $seconds): string {
        $minutes = (int) round($seconds / 60);
        if ($minutes < 60) {
            return get_string('mytime_min', 'local_bunnyanalytics', $minutes);
        }
        return get_string('mytime_hmin', 'local_bunnyanalytics', (object) ['h' => intdiv($minutes, 60), 'm' => $minutes % 60]);
    }

    /**
     * When a video was last watched: "Today, 11:48", "Yesterday, 09:10" or a short date.
     *
     * @param int $time
     * @param int|null $now for tests
     * @return string
     */
    public static function last_watched(int $time, ?int $now = null): string {
        $today = usergetmidnight($now ?? time());
        $clock = userdate($time, get_string('strftimetime24', 'langconfig'));
        if ($time >= $today) {
            return get_string('mytoday', 'local_bunnyanalytics', $clock);
        }
        if ($time >= $today - DAYSECS) {
            return get_string('myyesterday', 'local_bunnyanalytics', $clock);
        }
        return userdate($time, get_string('strftimeperiod', 'local_bunnyanalytics'));
    }
}
