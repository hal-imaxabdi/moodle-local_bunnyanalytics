<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * English strings for local_bunnyanalytics.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Bunny Stream video analytics';
$string['reporttitle'] = 'Video analytics';
$string['bunnyanalytics:viewown'] = 'View own video progress';
$string['myprogress'] = 'My video progress';
$string['bunnyanalytics:viewreports'] = 'View Bunny video analytics reports';
$string['taskfetchstats'] = 'Fetch video statistics from Bunny Stream';
$string['apierror'] = 'Bunny Stream API error: {$a}';
$string['idlemessage'] = 'Are you still watching? Press play to continue.';
$string['clirebuild_help'] = 'Rebuilds every per-student video summary from the stored viewing sessions.';
$string['clirebuild_done'] = 'Rebuilt {$a} summaries.';

// Settings.
$string['enabled'] = 'Enable tracking';
$string['enabled_desc'] = 'Track play, pause, replay and watch progress of Bunny Stream videos embedded in courses.';
$string['libraries'] = 'Bunny libraries';
$string['libraries_desc'] = 'One Stream library per line, as <code>libraryid,apikey,name</code>. The name is optional and is shown in the admin report, e.g. <code>123456,abcd1234-ef56-…,Discrete Mathematics</code>. The ID and API key are in the Bunny dashboard under Stream → your library → API. Keys stay on the server: they are shown here as ******** — leave ******** in place to keep a saved key, or replace it with a new key. Empty lines are ignored.';
$string['libraries_err_format'] = 'Line {$a->line}: use the format libraryid,apikey,name (the name is optional).';
$string['libraries_err_id'] = 'Line {$a->line}: the library ID must be a whole number, e.g. 123456.';
$string['libraries_err_key'] = 'Line {$a->line}: the API key for library {$a->id} is missing or contains spaces.';
$string['libraries_err_mask'] = 'Line {$a->line}: enter the API key for library {$a->id} (******** can only keep a key that is already saved for that library ID).';
$string['libraries_err_duplicate'] = 'Line {$a->line}: library {$a->id} is listed more than once.';
$string['playerjsurl'] = 'player.js URL';
$string['playerjsurl_desc'] = 'Bunny-hosted player.js build used to listen to the player.';
$string['completionthreshold'] = 'Completion threshold (%)';
$string['completionthreshold_desc'] = 'A video counts as completed when a student has watched at least this percentage of it (unique seconds over all sessions, so rewatching does not count twice).';
$string['flushinterval'] = 'Send interval (seconds)';
$string['flushinterval_desc'] = 'How often the browser sends progress while a video is playing. Pauses, hidden tabs and endings are always sent immediately.';
$string['idletimeout'] = 'Pause after inactivity (minutes)';
$string['idletimeout_desc'] = 'If the student has not moved the mouse, typed, touched, scrolled or used the player for this many minutes while a video plays, the video is paused and the student is asked whether they are still watching. Pressing play continues from the same point. 0 turns this off.';
$string['storerawevents'] = 'Store raw events';
$string['storerawevents_desc'] = 'Keep every play/pause/rewind event with its video position, for detailed analysis later (e.g. which parts students rewatch). The reports work without this.';
$string['statsdays'] = 'Statistics period (days)';
$string['statsdays_desc'] = 'How many days back to request Bunny statistics for (max 365).';
$string['apiheading'] = 'Portal API';
$string['apiheading_desc'] = 'A read-only JSON interface for the university portal at <code>{$a->url}</code>. It returns courses, videos, viewing sessions and summaries, never e-mail addresses or API keys. See <code>docs/API.md</code> in the plugin folder for the developer documentation.<br>{$a->status}';
$string['apistatus'] = 'Last successful call: {$a->last}. Last rejected call: {$a->rejected}.';
$string['apienabled'] = 'Enable portal API';
$string['apienabled_desc'] = 'Allow the university portal to read video analytics through api.php. When this is off, every request is refused.';
$string['apitoken'] = 'Portal API token';
$string['apitoken_desc'] = 'The secret the portal sends with every request (preferably in the header <code>Authorization: Bearer &lt;token&gt;</code>). Without a token, every request is refused. <a href="{$a}">Generate new token</a>';
$string['apiallowedips'] = 'Allowed IP addresses';
$string['apiallowedips_desc'] = 'Optional. One IP address or range per line (e.g. <code>192.0.2.10</code> or <code>192.0.2.0/24</code>). When filled in, requests from any other address are refused. Leave empty to allow any address that has the token.';
$string['apitoken_generate'] = 'Generate new portal API token';
$string['apitoken_confirm'] = 'Generate a new portal API token? The current token stops working immediately, and the portal must be updated with the new one.';
$string['apitoken_done'] = 'A new portal API token has been generated and saved.';
$string['apitoken_copy'] = 'Copy this token into the portal configuration. It is also shown in the "Portal API token" setting.';

// Report: pages and headings.
$string['intro_site'] = 'Video viewing in every course with tracked Bunny Stream videos. Select a course to view its session log and summary.';
$string['intro_video'] = 'Viewing totals for each student on “{$a->title}” (video ID {$a->guid}) in the selected period. Select a student to view their videos and viewing sessions.';
$string['intro_student'] = 'Videos and viewing sessions of {$a->name} (Student ID: {$a->id}) in the selected period.';
$string['intro_daily'] = 'Statistics reported by Bunny Stream for “{$a->title}” (video ID {$a->guid}), one row per day. These figures include all viewers, not only students of this site.';
$string['intro_summary'] = 'Totals of all viewing sessions in the selected period. Every session is stored; see the session log for each individual viewing.';
$string['backtosite'] = 'Back to all courses';
$string['backtocourse'] = 'Back to course video analytics';
$string['heading_courses'] = 'Courses';
$string['heading_library'] = 'Bunny Stream libraries';
$string['heading_videos'] = 'Videos';
$string['heading_sessions'] = 'Viewing sessions';
$string['heading_pervideo'] = 'Per video';
$string['heading_perstudent'] = 'Per student';
$string['tab_log'] = 'Session log';
$string['tab_summary'] = 'Summary';
$string['sessioncount'] = 'Number of sessions: {$a}';
$string['footnote'] = 'Video coverage is the percentage of the video watched, counting each part once. Time watched counts only active viewing.';
$string['footnote_site'] = 'Figures in the Courses table cover all time. Bunny views, watch time and engagement are reported by Bunny Stream for all viewers and are updated daily.';
$string['footnote_bunny'] = 'Bunny views, watch time and engagement are reported by Bunny Stream for all viewers and are updated daily.';

// Report: help icons.
$string['sessionlog'] = 'Session log';
$string['sessionlog_help'] = 'Each row is one viewing session: one visit to a page in which the student played the video.

* A session ends when the page is closed or reloaded, or when the video has been paused, or the student inactive, for longer than the inactivity time set by the administrator. The next play then starts a new session.
* Pauses, rewinds and replays within one visit are counted in the same session. A rewind is a jump back of more than 5 seconds; a replay is playing the video again after it has ended.
* A session is stored permanently and is not changed after it has ended.
* Time watched counts only the time the video was playing in a visible browser tab while the student was active.
* Video coverage is the percentage of the video watched in that session, counting each part once.
* "Not recorded" means the session was recorded before version 0.2.0, when time watched was not yet measured.
* The download also contains the end time, the start and furthest position in the video, and how each session ended.';
$string['summary'] = 'Summary';
$string['summary_help'] = 'The summary is calculated from the viewing sessions that started in the selected period.

* Video coverage combines all sessions of a student on a video, counting each part of the video once. A video counts as completed when its coverage reaches the completion threshold set by the administrator.
* Averages are calculated over the students who started the video. Sessions recorded before version 0.2.0 have no time watched and are not included in time averages.
* "Enrolled" is the number of students currently enrolled in the course.
* Only students enrolled in the course are counted. Viewings by teachers, managers and site administrators are stored but not shown or counted.';

// Report: filters and periods.
$string['filter_student'] = 'Student';
$string['filter_allstudents'] = 'All students';
$string['filter_video'] = 'Video';
$string['filter_allvideos'] = 'All videos';
$string['filter_from'] = 'From';
$string['filter_to'] = 'To';
$string['filter_apply'] = 'Apply';
$string['period_last7'] = 'Last 7 days';
$string['period_last30'] = 'Last 30 days';
$string['period_coursestart'] = 'Course start to today';
$string['period_alltime'] = 'All time';
$string['period_all'] = 'Showing all time';
$string['period_range'] = 'Showing {$a->from} – {$a->to}';
$string['period_from'] = 'Showing {$a} – today';
$string['period_until'] = 'Showing up to {$a}';
$string['strftimeperiod'] = '%d/%m/%Y';
$string['strftimedatetimeformal'] = '%d/%m/%Y %H:%M';

// Report: empty tables.
$string['empty_sessions'] = 'No viewing sessions were recorded in the selected period.';
$string['empty_summary'] = 'No students viewed a video in the selected period.';
$string['empty_students'] = 'No students are enrolled in this course.';
$string['empty_videos'] = 'This student did not view any video in the selected period.';
$string['empty_site'] = 'No video viewing has been recorded yet.';
$string['empty_library'] = 'No videos have been retrieved from Bunny Stream yet.';
$string['empty_daily'] = 'No daily statistics have been recorded for this video yet.';

// Report: values.
$string['titlemissing'] = '{$a} (no longer in Bunny Stream)';
$string['notinbunnysince'] = 'No, removed (noticed {$a})';
$string['untitled'] = 'Untitled video';
$string['untitledlibrary'] = 'Untitled video (library {$a})';
$string['notrecorded'] = 'Not recorded';
$string['duration_hm'] = '{$a->h} h {$a->m} min';
$string['duration_ms'] = '{$a->m} min {$a->s} s';
$string['duration_s'] = '{$a} s';
$string['status_notstarted'] = 'Not started';
$string['status_inprogress'] = 'In progress';
$string['status_completed'] = 'Completed';
$string['reason_paused'] = 'Paused';
$string['reason_idle'] = 'Inactive (paused automatically)';
$string['reason_hidden'] = 'Browser tab hidden';
$string['reason_closed'] = 'Page closed';
$string['reason_ended'] = 'Video ended';
$string['reason_imported'] = 'Recorded before version 0.2.0';
$string['reason_inprogress'] = 'In progress';
$string['reason_none'] = 'Unknown';

// Student page: My video progress.
$string['mycompleted'] = '{$a->completed} of {$a->total} videos completed';
$string['mycompletedvalue'] = '{$a->completed} of {$a->total}';
$string['mycoverage'] = '{$a}% watched';
$string['mygroupcount'] = '{$a->completed}/{$a->total}';
$string['mygroupmeta'] = '{$a->type} · {$a->videos}';
$string['mynone'] = '-';
$string['mynovideos'] = 'There are no videos in this course yet.';
$string['myothervideos'] = 'Other videos';
$string['mypercent'] = '{$a}%';
$string['mystat_completed'] = 'Videos completed';
$string['mystat_last'] = 'Last watched';
$string['mystat_time'] = 'Time watched';
$string['mystatus_completed'] = 'Completed';
$string['mystatus_inprogress'] = 'In progress';
$string['mystatus_notstarted'] = 'Not started';
$string['mytime_hmin'] = '{$a->h} h {$a->m} min';
$string['mytime_min'] = '{$a} min';
$string['mytoday'] = 'Today, {$a}';
$string['myvideocount'] = '{$a} videos';
$string['myvideocount_one'] = '1 video';
$string['myyesterday'] = 'Yesterday, {$a}';

// Tracking status (site report).
$string['trackingstatus'] = 'Tracking status: the latest viewing session was recorded on {$a->last}; {$a->recent} sessions were recorded in the last 7 days.';
$string['trackingstatus_none'] = 'Tracking status: no viewing session has been recorded since version 0.2.0. If students have watched videos since then, the tracker is not saving data. Open a course page with a video and check the comment "bunnyanalytics" at the end of the page source, and the browser console, for the reason.';

// Report: column headings.
$string['col_studentid'] = 'Student ID';
$string['col_studentname'] = 'Student name';
$string['col_video'] = 'Video';
$string['col_originaltitle'] = 'Original title';
$string['col_videoid'] = 'Video ID';
$string['col_datetime'] = 'Date & time';
$string['col_ended_at'] = 'Ended';
$string['col_timewatched'] = 'Time watched';
$string['col_covered'] = 'Video coverage';
$string['col_startpos'] = 'Started at position';
$string['col_furthest'] = 'Furthest position';
$string['col_pauses'] = 'Pauses';
$string['col_rewinds'] = 'Rewinds';
$string['col_replays'] = 'Replays';
$string['col_endreason'] = 'Ended because';
$string['col_started'] = 'Students started';
$string['col_completions'] = 'Students completed';
$string['col_avgpercent'] = 'Average coverage';
$string['col_avgtime'] = 'Average time watched';
$string['col_lastwatched'] = 'Last viewed';
$string['col_firstwatched'] = 'First viewed';
$string['col_videosstarted'] = 'Videos started';
$string['col_videoscompleted'] = 'Videos completed';
$string['col_totaltime'] = 'Total time watched';
$string['col_sessions'] = 'Sessions';
$string['col_status'] = 'Status';
$string['col_completed'] = 'Completed';
$string['col_course'] = 'Course';
$string['col_videos'] = 'Videos';
$string['col_viewers'] = 'Students';
$string['col_date'] = 'Date';
$string['col_library'] = 'Library';
$string['col_length'] = 'Length';
$string['col_bunnyviews'] = 'Bunny views';
$string['col_bunnywatchtime'] = 'Bunny watch time';
$string['col_engagement'] = 'Engagement (0–100)';
$string['col_inbunny'] = 'Available in Bunny Stream';
$string['col_fetched'] = 'Last updated';

// Privacy.
$string['privacy:metadata:sess'] = 'One record per viewing session of a Bunny Stream video.';
$string['privacy:metadata:prog'] = 'A summary of how each user watched each Bunny Stream video in a course, calculated from the sessions.';
$string['privacy:metadata:events'] = 'Individual player events (play, pause, rewind, etc.) for Bunny Stream videos.';
$string['privacy:metadata:userid'] = 'The user who watched the video.';
$string['privacy:metadata:courseid'] = 'The course the video was watched in.';
$string['privacy:metadata:cmid'] = 'The activity the video was watched in.';
$string['privacy:metadata:videoguid'] = 'The Bunny Stream video identifier.';
$string['privacy:metadata:timestart'] = 'When the user started watching.';
$string['privacy:metadata:timeend'] = 'When the viewing session ended.';
$string['privacy:metadata:activeseconds'] = 'How long the user actually watched.';
$string['privacy:metadata:uniqueseconds'] = 'How many different seconds of the video the user watched.';
$string['privacy:metadata:segments'] = 'Which parts of the video the user watched.';
$string['privacy:metadata:maxposition'] = 'The furthest point in the video the user reached.';
$string['privacy:metadata:startposition'] = 'The position in the video where the viewing session started.';
$string['privacy:metadata:closed'] = 'Whether the viewing session has ended.';
$string['privacy:metadata:reachedend'] = 'Whether the user reached the end of the video.';
$string['privacy:metadata:endreason'] = 'Why the viewing session ended (paused, inactive, tab hidden, page closed, video ended).';
$string['privacy:metadata:percentwatched'] = 'How much of the video the user has watched.';
$string['privacy:metadata:completed'] = 'Whether the user watched enough of the video to complete it.';
$string['privacy:metadata:counts'] = 'How many times the user viewed, paused, replayed, sought or rewound the video.';
$string['privacy:metadata:timelast'] = 'When the user last watched the video.';
$string['privacy:metadata:eventtype'] = 'The type of player event.';
$string['privacy:metadata:position'] = 'The position in the video when the event happened.';
$string['privacy:metadata:timecreated'] = 'When the event was recorded.';
$string['privacy:metadata:portal'] = 'When the portal API is enabled, the university portal can read viewing data through a token-protected interface.';
$string['privacy:metadata:portal:studentid'] = 'The student\'s ID number, or username if there is no ID number.';
$string['privacy:metadata:portal:studentname'] = 'The student\'s full name.';
$string['privacy:metadata:portal:sessions'] = 'The student\'s viewing sessions and totals: videos, times, time watched, coverage, pauses, rewinds, replays and how each session ended.';
