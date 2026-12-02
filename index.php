<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Video analytics report for lecturers and admins (capability local/bunnyanalytics:viewreports).
 *
 * - No params: site overview (one row per course) and the Bunny libraries with Bunny's own statistics.
 * - video (no course): daily Bunny statistics of one video.
 * - courseid: the course report, in two tabs:
 *     view=log (default): session log, one row per viewing session, filtered by student, video and period;
 *     view=summary: totals per video and per student, calculated from the sessions in the period.
 * - courseid + video: every student's totals on that video in the period.
 * - courseid + userid: one student's videos and viewing sessions in the period.
 *
 * The period (from/to) stays in every link. Each table has its own columns on screen and in the
 * CSV/Excel download; downloads add the original Bunny title, the video ID and the technical session details.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_bunnyanalytics\format;
use local_bunnyanalytics\libraries;
use local_bunnyanalytics\period;
use local_bunnyanalytics\report;

/** Sessions per page in the session log. */
const LOCAL_BUNNYANALYTICS_PERPAGE = 50;

$courseid = optional_param('courseid', 0, PARAM_INT);
$videoguid = strtolower(optional_param('video', '', PARAM_ALPHANUMEXT));
$userid = optional_param('userid', 0, PARAM_INT);
$view = optional_param('view', 'log', PARAM_ALPHA);
$fuser = optional_param('fuser', 0, PARAM_INT);
$fvideo = strtolower(optional_param('fvideo', '', PARAM_ALPHANUMEXT));
$page = optional_param('page', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$tablekey = optional_param('table', '', PARAM_ALPHA);
$period = period::from_request();
$view = $view === 'summary' ? 'summary' : 'log';

$component = 'local_bunnyanalytics';
$keep = $period->params(); // Kept in every link, so the period survives clicking into a video or student.
$state = array_filter(['courseid' => $courseid, 'video' => $videoguid, 'userid' => $userid]) + $keep;
if ($courseid && !$videoguid && !$userid) {
    $state += array_filter(['view' => $view === 'summary' ? 'summary' : '', 'fuser' => $fuser, 'fvideo' => $fvideo]);
}
$PAGE->set_url(new moodle_url('/local/bunnyanalytics/index.php', $state + array_filter(['page' => $page])));

if ($courseid) {
    $course = get_course($courseid);
    require_login($course);
    $context = context_course::instance($courseid);
    require_capability('local/bunnyanalytics:viewreports', $context);
    $PAGE->set_pagelayout('report');
    $PAGE->set_heading(format_string($course->fullname));
} else {
    require_login();
    $context = context_system::instance();
    require_capability('local/bunnyanalytics:viewreports', $context);
    $PAGE->set_context($context);
    $PAGE->set_pagelayout('admin');
    $PAGE->set_heading(get_string('reporttitle', $component));
}
$PAGE->set_title(get_string('reporttitle', $component));

$reporturl = fn(array $params) => new moodle_url('/local/bunnyanalytics/index.php', $params);

/**
 * A new report table.
 *
 * @param string $heading heading above the table ('' for none)
 * @param array $headers column headings on screen
 * @param array $plainheaders column headings in the download
 * @param string $empty language string shown when there are no rows
 * @param string $help language string for a help icon next to the heading ('' for none)
 * @return array
 */
function local_bunnyanalytics_section(string $heading, array $headers, array $plainheaders, string $empty,
        string $help = ''): array {
    return ['heading' => $heading, 'help' => $help, 'headers' => $headers, 'plainheaders' => $plainheaders,
        'empty' => $empty, 'plain' => [], 'html' => [], 'paging' => null];
}

/**
 * Column headings from language string ids (core strings as "core:id").
 *
 * @param string[] $ids
 * @return string[]
 */
function local_bunnyanalytics_headings(array $ids): array {
    return array_map(function($id) {
        return strpos($id, 'core:') === 0 ? get_string(substr($id, 5)) : get_string($id, 'local_bunnyanalytics');
    }, $ids);
}

/**
 * Download cells for a video: display title, original Bunny title, video ID.
 *
 * @param stdClass $row with title, originaltitle, missing, videoguid
 * @return array
 */
function local_bunnyanalytics_video_cells(stdClass $row): array {
    return [report::display_title($row), $row->originaltitle, $row->videoguid];
}

/**
 * Session log table.
 *
 * @param array $rows from report::session_log()
 * @param bool $withstudent include Student ID and Student name columns
 * @param int $courseid
 * @param array $keep URL params to keep in links
 * @param callable $reporturl
 * @return array section
 */
function local_bunnyanalytics_sessions_section(array $rows, bool $withstudent, int $courseid, array $keep,
        callable $reporturl): array {
    $student = $withstudent ? ['col_studentid', 'col_studentname'] : [];
    $section = local_bunnyanalytics_section('',
        local_bunnyanalytics_headings(array_merge($student, ['col_video', 'col_datetime', 'col_timewatched',
            'col_covered', 'col_pauses', 'col_rewinds', 'col_replays'])),
        local_bunnyanalytics_headings(array_merge($student, ['col_video', 'col_originaltitle', 'col_videoid',
            'col_datetime', 'col_ended_at', 'col_timewatched', 'col_covered', 'col_startpos', 'col_furthest',
            'col_pauses', 'col_rewinds', 'col_replays', 'col_endreason'])),
        'empty_sessions', 'sessionlog');
    foreach ($rows as $r) {
        $title = report::display_title($r);
        $html = [report::title_html($title, $r->tooltip,
                $reporturl(['courseid' => $courseid, 'video' => $r->videoguid] + $keep)),
            format::datetime($r->timestart), format::watchtime($r->watched), format::percent($r->percent),
            format::number($r->pauses), format::number($r->rewinds), format::number($r->replays)];
        $plain = array_merge(local_bunnyanalytics_video_cells($r), [format::datetime($r->timestart),
            format::datetime($r->timeend), format::watchtime($r->watched, true), format::percent($r->percent),
            format::position($r->startposition), format::position($r->maxposition), format::number($r->pauses),
            format::number($r->rewinds), format::number($r->replays), format::session_end($r)]);
        if ($withstudent) {
            $id = report::student_id($r);
            $name = fullname($r);
            array_unshift($html, s($id),
                html_writer::link($reporturl(['courseid' => $courseid, 'userid' => $r->userid] + $keep), s($name)));
            array_unshift($plain, $id, $name);
        }
        $section['html'][] = $html;
        $section['plain'][] = $plain;
    }
    return $section;
}

/**
 * The filter bar: optional student and video lists, From / To dates, quick periods, and the chosen period.
 *
 * @param stdClass $course
 * @param period $period
 * @param array $hidden params the form must keep
 * @param array|null $people [studentoptions, videooptions, fuser, fvideo], or null for dates only
 * @param callable $reporturl
 * @return string HTML
 */
function local_bunnyanalytics_filters(stdClass $course, period $period, array $hidden, ?array $people,
        callable $reporturl): string {
    $c = 'local_bunnyanalytics';
    $out = html_writer::start_tag('form', ['method' => 'get', 'action' => $reporturl([])->out_omit_querystring(),
        'class' => 'local-bunnyanalytics-filters d-flex flex-wrap align-items-end mb-2']);
    foreach ($hidden as $name => $value) {
        $out .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    $field = function(string $label, string $id, string $control): string {
        return html_writer::div(html_writer::label($label, $id, false, ['class' => 'd-block small mb-1']) . $control,
            'mr-3 me-3 mb-2');
    };
    if ($people) {
        [$students, $videos, $fuser, $fvideo] = $people;
        $out .= $field(get_string('filter_student', $c), 'ba-fuser', html_writer::select($students, 'fuser', $fuser,
            [0 => get_string('filter_allstudents', $c)], ['id' => 'ba-fuser', 'class' => 'custom-select form-select']));
        $out .= $field(get_string('filter_video', $c), 'ba-fvideo', html_writer::select($videos, 'fvideo', $fvideo,
            ['' => get_string('filter_allvideos', $c)], ['id' => 'ba-fvideo', 'class' => 'custom-select form-select']));
    }
    $out .= $field(get_string('filter_from', $c), 'ba-from', html_writer::empty_tag('input',
        ['type' => 'date', 'name' => 'from', 'id' => 'ba-from', 'value' => $period->from, 'class' => 'form-control']));
    $out .= $field(get_string('filter_to', $c), 'ba-to', html_writer::empty_tag('input',
        ['type' => 'date', 'name' => 'to', 'id' => 'ba-to', 'value' => $period->to, 'class' => 'form-control']));
    $out .= html_writer::div(html_writer::empty_tag('input', ['type' => 'submit', 'class' => 'btn btn-primary',
        'value' => get_string('filter_apply', $c)]), 'mb-2');
    $out .= html_writer::end_tag('form');

    // Quick periods keep the other filters but reset the page number.
    $links = [];
    foreach (period::presets($course) as [$label, $from, $to]) {
        $current = $period->from === $from && $period->to === $to;
        $links[] = html_writer::link($reporturl($hidden + array_filter(['from' => $from, 'to' => $to])
            + ($people ? array_filter(['fuser' => $people[2], 'fvideo' => $people[3]]) : [])), $label,
            ['class' => 'btn btn-sm mr-1 me-1 mb-1 ' . ($current ? 'btn-secondary active' : 'btn-outline-secondary'),
                'aria-current' => $current ? 'true' : 'false']);
    }
    $out .= html_writer::div(implode('', $links), 'mb-2');
    $out .= html_writer::tag('p', s($period->label()), ['class' => 'font-weight-bold fw-bold mb-3']);
    return $out;
}

// Each section is one table, with its own screen and download columns.
$sections = [];
$intro = '';
$back = null;
$above = '';
$filename = 'video-analytics';
$footnotes = [get_string('footnote', $component)];

if (!$courseid && $videoguid !== '') {
    // Admin: Bunny's daily statistics of one video.
    $row = report::add_titles([(object) ['videoguid' => $videoguid]])[0];
    $headings = local_bunnyanalytics_headings(['col_date', 'col_library', 'col_bunnyviews', 'col_bunnywatchtime',
        'col_engagement']);
    $section = local_bunnyanalytics_section('', $headings, $headings, 'empty_daily');
    foreach (report::daily_history($videoguid) as $r) {
        $engagement = $r->engagementscore === null ? format::NONE : format_float((float) $r->engagementscore, 0);
        $library = libraries::label((int) $r->libraryid);
        $section['html'][] = [format::statdate((int) $r->statdate), s($library), format::number($r->views),
            format::duration($r->totalwatchtime), $engagement];
        $section['plain'][] = [format::statdate((int) $r->statdate), $library, format::number($r->views),
            format::duration($r->totalwatchtime, true), $engagement];
    }
    $sections['daily'] = $section;
    $intro = get_string('intro_daily', $component, (object) ['title' => s(report::display_title($row)),
        'guid' => s($videoguid)]);
    $back = [$reporturl([]), get_string('backtosite', $component)];
    $filename .= '-' . clean_filename($row->title);
    $footnotes = [get_string('footnote_bunny', $component)];

} else if (!$courseid) {
    // Site overview.
    $headings = local_bunnyanalytics_headings(['col_course', 'col_videos', 'col_viewers', 'col_sessions',
        'col_avgpercent', 'col_videoscompleted', 'col_lastwatched']);
    $section = local_bunnyanalytics_section(get_string('heading_courses', $component), $headings, $headings, 'empty_site');
    foreach (report::site_summary() as $r) {
        $plain = [format_string($r->fullname), format::number($r->videos), format::number($r->viewers),
            format::number($r->sessions), format::percent($r->avgpercent), format::number($r->completions),
            format::datetime($r->lastwatched)];
        $html = $plain;
        $html[0] = html_writer::link($reporturl(['courseid' => $r->courseid]), $plain[0]);
        $section['html'][] = $html;
        $section['plain'][] = $plain;
    }
    $sections['courses'] = $section;

    // Bunny libraries, with Bunny's own numbers (all viewers everywhere).
    $section = local_bunnyanalytics_section(get_string('heading_library', $component),
        local_bunnyanalytics_headings(['col_library', 'col_video', 'col_length', 'col_bunnyviews', 'col_bunnywatchtime',
            'col_engagement', 'col_inbunny', 'col_fetched']),
        local_bunnyanalytics_headings(['col_library', 'col_video', 'col_originaltitle', 'col_videoid', 'col_length',
            'col_bunnyviews', 'col_bunnywatchtime', 'col_engagement', 'col_inbunny', 'col_fetched']),
        'empty_library');
    foreach (report::library() as $r) {
        $inbunny = $r->missing ? get_string('notinbunnysince', $component, format::datetime($r->missing))
            : ($r->timefetched ? get_string('yes') : format::NONE);
        $engagement = $r->engagementscore === null ? format::NONE : format_float((float) $r->engagementscore, 0);
        $length = fn($plain) => $r->length ? format::duration($r->length, $plain) : format::NONE;
        $section['html'][] = [s($r->librarylabel), report::title_html($r->title, $r->tooltip,
            $reporturl(['video' => $r->videoguid])), $length(false), format::number($r->bunnyviews),
            format::duration($r->totalwatchtime), $engagement, $inbunny, format::datetime($r->timefetched)];
        $section['plain'][] = array_merge([$r->librarylabel], local_bunnyanalytics_video_cells($r), [$length(true),
            format::number($r->bunnyviews), format::duration($r->totalwatchtime, true), $engagement, $inbunny,
            format::datetime($r->timefetched)]);
    }
    $sections['library'] = $section;
    $intro = get_string('intro_site', $component);
    // Whether the tracker is saving viewings at all (sessions rebuilt from 0.1.x data are not counted).
    [$lastrecorded, $recent] = report::tracking_status();
    $above = $OUTPUT->notification($lastrecorded
        ? get_string('trackingstatus', $component, (object) ['last' => format::datetime($lastrecorded), 'recent' => $recent])
        : get_string('trackingstatus_none', $component),
        $lastrecorded ? \core\output\notification::NOTIFY_INFO : \core\output\notification::NOTIFY_WARNING);
    $footnotes = [get_string('footnote_site', $component)];

} else if ($userid) {
    // One student: their videos and viewing sessions in the period.
    if (!report::has_student($courseid, $userid)) {
        throw new moodle_exception('invaliduser', 'error');
    }
    $user = core_user::get_user($userid, '*', MUST_EXIST);
    $a = (object) ['name' => s(fullname($user)), 'id' => s(report::student_id($user))];
    $above = local_bunnyanalytics_filters($course, $period, ['courseid' => $courseid, 'userid' => $userid], null,
        $reporturl);

    $rest = ['col_covered', 'col_timewatched', 'col_sessions', 'col_pauses', 'col_rewinds', 'col_replays',
        'col_completed', 'col_lastwatched'];
    $section = local_bunnyanalytics_section(get_string('heading_videos', $component),
        local_bunnyanalytics_headings(array_merge(['col_video'], $rest)),
        local_bunnyanalytics_headings(array_merge(['col_video', 'col_originaltitle', 'col_videoid'], $rest)),
        'empty_videos', 'summary');
    foreach (report::student_videos($courseid, $period, $userid) as $r) {
        $cells = fn($plain) => [format::percent($r->percentwatched), format::watchtime($r->watchtime, $plain),
            format::number($r->sessions), format::number($r->pauses), format::number($r->rewinds),
            format::number($r->replays), format::yesno($r->completed), format::datetime($r->timelast)];
        $section['html'][] = array_merge([report::title_html(report::display_title($r), $r->tooltip,
            $reporturl(['courseid' => $courseid, 'video' => $r->videoguid] + $keep))], $cells(false));
        $section['plain'][] = array_merge(local_bunnyanalytics_video_cells($r), $cells(true));
    }
    $sections['videos'] = $section;

    $perpage = $download ? 0 : LOCAL_BUNNYANALYTICS_PERPAGE;
    [$rows, $total] = report::session_log($courseid, $period, $userid, '', $page * LOCAL_BUNNYANALYTICS_PERPAGE, $perpage);
    $section = local_bunnyanalytics_sessions_section($rows, false, $courseid, $keep, $reporturl);
    $section['heading'] = get_string('heading_sessions', $component);
    $section['paging'] = $total;
    $sections['sessions'] = $section;

    $intro = get_string('intro_student', $component, $a);
    $back = [$reporturl(['courseid' => $courseid] + $keep), get_string('backtocourse', $component)];
    $filename .= '-course' . $courseid . '-' . clean_filename(report::student_id($user));

} else if ($videoguid !== '') {
    // One video: every student's totals in the period.
    $video = report::add_titles([(object) ['videoguid' => $videoguid]])[0];
    $title = report::display_title($video);
    $above = local_bunnyanalytics_filters($course, $period, ['courseid' => $courseid, 'video' => $videoguid], null,
        $reporturl);
    $headings = local_bunnyanalytics_headings(['col_studentid', 'col_studentname', 'col_status', 'col_covered',
        'col_timewatched', 'col_sessions', 'col_firstwatched', 'col_lastwatched']);
    $section = local_bunnyanalytics_section('', $headings, $headings, 'empty_students', 'summary');
    foreach (report::video_students($courseid, $period, $videoguid) as $r) {
        $id = report::student_id($r);
        $name = fullname($r);
        $time = fn($plain) => $r->sessions ? format::watchtime($r->watchtime, $plain) : format::NONE;
        $cells = [format::status($r), format::percent($r->percentwatched)];
        $after = [format::number($r->sessions), format::datetime($r->timefirst), format::datetime($r->timelast)];
        $section['html'][] = array_merge([s($id), html_writer::link($reporturl(['courseid' => $courseid,
            'userid' => $r->id] + $keep), s($name))], $cells, [$time(false)], $after);
        $section['plain'][] = array_merge([$id, $name], $cells, [$time(true)], $after);
    }
    $sections['students'] = $section;
    $intro = get_string('intro_video', $component, (object) ['title' => s($title), 'guid' => s($videoguid)]);
    $back = [$reporturl(['courseid' => $courseid, 'view' => 'summary'] + $keep), get_string('backtocourse', $component)];
    $filename .= '-course' . $courseid . '-' . clean_filename($video->title);

} else {
    // Course report: session log or summary.
    $people = $view === 'log'
        ? [report::student_options($courseid), report::video_options($courseid), $fuser, $fvideo] : null;
    $hidden = ['courseid' => $courseid] + ($view === 'summary' ? ['view' => 'summary'] : []);
    $above = $OUTPUT->tabtree([
        new tabobject('log', $reporturl(['courseid' => $courseid] + $keep + array_filter(['fuser' => $fuser,
            'fvideo' => $fvideo])), get_string('tab_log', $component)),
        new tabobject('summary', $reporturl(['courseid' => $courseid, 'view' => 'summary'] + $keep),
            get_string('tab_summary', $component)),
    ], $view);
    $above .= local_bunnyanalytics_filters($course, $period, $hidden, $people, $reporturl);
    $filename .= '-course' . $courseid;

    if ($view === 'log') {
        $perpage = $download ? 0 : LOCAL_BUNNYANALYTICS_PERPAGE;
        [$rows, $total] = report::session_log($courseid, $period, $fuser, $fvideo,
            $page * LOCAL_BUNNYANALYTICS_PERPAGE, $perpage);
        $section = local_bunnyanalytics_sessions_section($rows, true, $courseid, $keep, $reporturl);
        $section['heading'] = get_string('tab_log', $component);
        $section['paging'] = $total;
        $sections['sessions'] = $section;
    } else {
        $learners = report::count_learners($courseid);
        $ofenrolled = fn($v) => $learners ? format::number($v) . ' / ' . $learners : format::number($v);
        $rest = ['col_started', 'col_completions', 'col_avgpercent', 'col_avgtime', 'col_lastwatched'];
        $section = local_bunnyanalytics_section(get_string('heading_pervideo', $component),
            local_bunnyanalytics_headings(array_merge(['col_video'], $rest)),
            local_bunnyanalytics_headings(array_merge(['col_video', 'col_originaltitle', 'col_videoid'], $rest)),
            'empty_summary');
        foreach (report::course_videos($courseid, $period) as $r) {
            $cells = fn($plain) => [$ofenrolled($r->started), $ofenrolled($r->completions),
                format::percent($r->avgpercent), format::watchtime($r->avgwatchtime, $plain),
                format::datetime($r->lastwatched)];
            $section['html'][] = array_merge([report::title_html(report::display_title($r), $r->tooltip,
                $reporturl(['courseid' => $courseid, 'video' => $r->videoguid] + $keep))], $cells(false));
            $section['plain'][] = array_merge(local_bunnyanalytics_video_cells($r), $cells(true));
        }
        $sections['videos'] = $section;

        $headings = local_bunnyanalytics_headings(['col_studentid', 'col_studentname', 'col_videosstarted',
            'col_videoscompleted', 'col_totaltime', 'col_sessions', 'col_lastwatched']);
        $section = local_bunnyanalytics_section(get_string('heading_perstudent', $component), $headings, $headings,
            'empty_summary');
        foreach (report::course_students($courseid, $period) as $r) {
            $id = report::student_id($r);
            $name = fullname($r);
            $cells = fn($plain) => [format::number($r->videos), format::number($r->completed),
                format::watchtime($r->watchtime, $plain), format::number($r->sessions), format::datetime($r->lastwatched)];
            $section['html'][] = array_merge([s($id), html_writer::link($reporturl(['courseid' => $courseid,
                'userid' => $r->id] + $keep), s($name))], $cells(false));
            $section['plain'][] = array_merge([$id, $name], $cells(true));
        }
        $sections['students'] = $section;
    }
}

if ($download) {
    $key = isset($sections[$tablekey]) ? $tablekey : array_key_first($sections);
    $section = $sections[$key];
    $name = $filename . '-' . $key . ($courseid ? '-' . $period->filename() : '');
    \core\dataformat::download_data($name, $download, $section['plainheaders'], $section['plain']);
    die();
}

echo $OUTPUT->header();

if ($back) {
    echo html_writer::div(html_writer::link($back[0], '← ' . $back[1]), 'mb-3');
}
echo $OUTPUT->heading(get_string('reporttitle', $component));
echo $above;

if ($courseid && !$videoguid && !$userid && $view === 'summary') {
    // Summary tab: its heading with help, and the intro.
    echo $OUTPUT->heading(get_string('tab_summary', $component) . ' ' . $OUTPUT->help_icon('summary', $component),
        3, 'mt-2');
    echo html_writer::tag('p', get_string('intro_summary', $component));
} else if ($intro !== '') {
    echo html_writer::tag('p', $intro);
}

foreach ($sections as $key => $section) {
    if ($section['heading'] !== '') {
        $help = $section['help'] !== '' ? ' ' . $OUTPUT->help_icon($section['help'], $component) : '';
        echo $OUTPUT->heading($section['heading'] . $help, $courseid && !$videoguid && !$userid && $view === 'summary'
            ? 4 : 3, 'mt-4');
    }
    if (!$section['html']) {
        echo $OUTPUT->notification(get_string($section['empty'], $component), \core\output\notification::NOTIFY_INFO);
        continue;
    }
    if ($section['paging'] !== null) {
        echo html_writer::tag('p', get_string('sessioncount', $component, $section['paging']), ['class' => 'small']);
        echo $OUTPUT->paging_bar($section['paging'], $page, LOCAL_BUNNYANALYTICS_PERPAGE, $PAGE->url);
    }
    $table = new html_table();
    $table->head = $section['headers'];
    $table->data = $section['html'];
    $table->attributes['class'] = 'generaltable table-sm';
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    if ($section['paging'] !== null) {
        echo $OUTPUT->paging_bar($section['paging'], $page, LOCAL_BUNNYANALYTICS_PERPAGE, $PAGE->url);
    }
    // Downloads use the same filters (and all pages of the session log).
    echo $OUTPUT->download_dataformat_selector(get_string('downloadas', 'table'),
        new moodle_url('/local/bunnyanalytics/index.php'), 'download', $state + ['table' => $key]);
}

foreach ($footnotes as $note) {
    echo html_writer::tag('p', $note, ['class' => 'text-muted small mt-3']);
}
echo $OUTPUT->footer();
