<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics\admin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/adminlib.php');

use local_bunnyanalytics\libraries;

/**
 * "Bunny libraries" setting: one "libraryid,apikey,name" per line.
 *
 * Works like a password field: the page only ever shows ******** instead of the API keys
 * (they are never sent to the browser), leaving ******** in place keeps the saved key,
 * and the config change log stores masked values.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_libraries extends \admin_setting_configtextarea {

    /**
     * Constructor.
     *
     * @param string $name
     * @param string $visiblename
     * @param string $description
     */
    public function __construct($name, $visiblename, $description) {
        parent::__construct($name, $visiblename, $description, '', PARAM_RAW, '80', '7');
        $this->set_force_ltr(true);
    }

    /**
     * Shows the setting with the API keys masked.
     *
     * @param string $data
     * @param string $query
     * @return string
     */
    public function output_html($data, $query = '') {
        return parent::output_html(libraries::mask((string) $data), $query);
    }

    /**
     * Saves the setting, keeping saved keys where the mask was left in place.
     *
     * @param string $data
     * @return string empty on success, otherwise the error
     */
    public function write_setting($data) {
        $data = libraries::unmask((string) $data, (string) $this->get_setting());
        $validated = $this->validate($data);
        if ($validated !== true) {
            return $validated;
        }
        return $this->config_write($this->name, $data) ? '' : get_string('errorsetting', 'admin');
    }

    /**
     * Checks every line.
     *
     * @param string $data
     * @return true|string true if valid, otherwise the errors
     */
    public function validate($data) {
        $errors = libraries::parse((string) $data)['errors'];
        return $errors ? implode(' ', $errors) : true;
    }

    /**
     * Logs the change without the API keys.
     *
     * @param string $name
     * @param string $oldvalue
     * @param string $value
     */
    protected function add_to_config_log($name, $oldvalue, $value) {
        parent::add_to_config_log($name, $oldvalue === null ? null : libraries::mask((string) $oldvalue),
            libraries::mask((string) $value));
    }
}
