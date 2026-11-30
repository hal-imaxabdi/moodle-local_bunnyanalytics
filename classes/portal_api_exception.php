<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * An error answered by the portal API with a JSON body and an HTTP status.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class portal_api_exception extends \Exception {

    /** @var int HTTP status. */
    public $status;

    /**
     * Constructor.
     *
     * @param string $message shown to the API client (English, no internal details)
     * @param int $status HTTP status
     */
    public function __construct(string $message, int $status) {
        parent::__construct($message, $status);
        $this->status = $status;
    }
}
