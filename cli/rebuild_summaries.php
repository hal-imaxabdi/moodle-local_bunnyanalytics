<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Rebuilds the per-student summaries from the viewing sessions (e.g. after changing the completion threshold).
 *
 * Usage: php local/bunnyanalytics/cli/rebuild_summaries.php
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(['help' => false], ['h' => 'help']);
if ($options['help']) {
    cli_writeln(get_string('clirebuild_help', 'local_bunnyanalytics'));
    exit(0);
}

core_php_time_limit::raise();
$count = \local_bunnyanalytics\summary::rebuild_all(function(int $done, int $total) {
    if ($done % 500 === 0 || $done === $total) {
        cli_writeln("{$done}/{$total}");
    }
});
cli_writeln(get_string('clirebuild_done', 'local_bunnyanalytics', $count));
