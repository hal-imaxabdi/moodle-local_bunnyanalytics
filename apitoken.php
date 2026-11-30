<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Generates a new portal API token (site administrators only). The old token stops working.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$confirm = optional_param('confirm', 0, PARAM_BOOL);

$context = context_system::instance();
require_login();
require_capability('moodle/site:config', $context);

$component = 'local_bunnyanalytics';
$PAGE->set_url(new moodle_url('/local/bunnyanalytics/apitoken.php'));
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('apitoken_generate', $component));
$PAGE->set_heading(get_string('pluginname', $component));
$settingsurl = new moodle_url('/admin/settings.php', ['section' => 'local_bunnyanalytics']);

if ($confirm && confirm_sesskey()) {
    $hadtoken = trim((string) get_config($component, 'apitoken')) !== '';
    $token = random_string(48);
    set_config('apitoken', $token, $component);
    // Log the change without the token itself.
    add_to_config_log('apitoken', $hadtoken ? '********' : '', '********', $component);

    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('apitoken_generate', $component));
    echo $OUTPUT->notification(get_string('apitoken_done', $component), \core\output\notification::NOTIFY_SUCCESS);
    echo html_writer::tag('p', html_writer::tag('code', s($token), ['class' => 'user-select-all']),
        ['class' => 'h5 my-3']);
    echo html_writer::tag('p', get_string('apitoken_copy', $component));
    echo $OUTPUT->continue_button($settingsurl);
    echo $OUTPUT->footer();
    die();
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('apitoken_generate', $component));
echo $OUTPUT->confirm(get_string('apitoken_confirm', $component),
    new moodle_url('/local/bunnyanalytics/apitoken.php', ['confirm' => 1, 'sesskey' => sesskey()]), $settingsurl);
echo $OUTPUT->footer();
