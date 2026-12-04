<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * "My video progress": the logged-in student's own progress on the videos of one course.
 *
 * Security: the page only ever shows $USER's data. It takes no user id from the URL or a form;
 * the only parameter is the course. It writes nothing, so no sesskey is needed.
 * Staff (teachers, managers, site admins) are sent to the staff "Video analytics" page instead.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

$courseid = required_param('courseid', PARAM_INT);

$course = get_course($courseid);
require_login($course);
$context = context_course::instance($course->id);

if (!local_bunnyanalytics_can_view_own($context)) {
    // Staff have their own page. Everyone else is refused.
    if (is_siteadmin() || has_capability('local/bunnyanalytics:viewreports', $context)) {
        redirect(new moodle_url('/local/bunnyanalytics/index.php', ['courseid' => $course->id]));
    }
    require_capability('local/bunnyanalytics:viewown', $context);
}

$component = 'local_bunnyanalytics';
$PAGE->set_url(new moodle_url('/local/bunnyanalytics/my.php', ['courseid' => $course->id]));
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('myprogress', $component) . moodle_page::TITLE_SEPARATOR . format_string($course->shortname));
$PAGE->set_heading(format_string($course->fullname));

$progress = new \local_bunnyanalytics\output\my_progress($course, (int) $USER->id);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('myprogress', $component));
echo $OUTPUT->render_from_template('local_bunnyanalytics/my_progress', $progress->export_for_template($OUTPUT));
echo $OUTPUT->footer();
