<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Read-only JSON API for the university portal.
 *
 * /local/bunnyanalytics/api.php?action=courses|videos|sessions|summary, with the portal API token.
 * No Moodle login and no cookies. See docs/API.md.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true); // Any error Moodle itself raises is answered as JSON, never as an HTML page.

require_once(__DIR__ . '/../../config.php');

\local_bunnyanalytics\portal_api::serve();
