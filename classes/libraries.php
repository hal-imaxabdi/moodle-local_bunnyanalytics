<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * The configured Bunny Stream libraries (setting "libraries": one "libraryid,apikey,name" per line).
 *
 * API keys are only ever returned by configured(), which is for server-side API calls.
 * Everything meant for display (names(), label()) leaves the keys out.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class libraries {

    /** @var string Shown instead of an API key on the settings page. */
    const MASK = '********';

    /**
     * Parses the setting text.
     *
     * @param string $text
     * @return array ['libraries' => [libraryid => stdClass {id, apikey, name}], 'errors' => string[]]
     */
    public static function parse(string $text): array {
        $libraries = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $a = (object) ['line' => $index + 1, 'id' => ''];
            $parts = array_map('trim', explode(',', $line, 3));
            if (count($parts) < 2) {
                $errors[] = get_string('libraries_err_format', 'local_bunnyanalytics', $a);
                continue;
            }
            [$id, $key] = $parts;
            $name = $parts[2] ?? '';
            if (!preg_match('/^[1-9][0-9]{0,9}$/', $id)) {
                $errors[] = get_string('libraries_err_id', 'local_bunnyanalytics', $a);
                continue;
            }
            $a->id = $id;
            if ($key === self::MASK) {
                $errors[] = get_string('libraries_err_mask', 'local_bunnyanalytics', $a);
                continue;
            }
            if ($key === '' || !preg_match('/^[^\s,]+$/', $key)) {
                $errors[] = get_string('libraries_err_key', 'local_bunnyanalytics', $a);
                continue;
            }
            if (isset($libraries[(int) $id])) {
                $errors[] = get_string('libraries_err_duplicate', 'local_bunnyanalytics', $a);
                continue;
            }
            $libraries[(int) $id] = (object) ['id' => (int) $id, 'apikey' => $key, 'name' => $name];
        }
        return ['libraries' => $libraries, 'errors' => $errors];
    }

    /**
     * The valid configured libraries, with API keys. Server-side use only.
     *
     * @return array libraryid => stdClass {id, apikey, name}
     */
    public static function configured(): array {
        return self::parse((string) get_config('local_bunnyanalytics', 'libraries'))['libraries'];
    }

    /**
     * Names of the configured libraries (no keys), for reports.
     *
     * @return array libraryid => name ('' if none given)
     */
    public static function names(): array {
        static $names = null;
        if ($names === null) {
            $names = array_map(fn($lib) => $lib->name, self::configured());
        }
        return $names;
    }

    /**
     * How to show a library in reports: its name from the setting, or its ID.
     *
     * @param int $libraryid
     * @return string
     */
    public static function label(int $libraryid): string {
        if ($libraryid <= 0) {
            return '–';
        }
        $name = self::names()[$libraryid] ?? '';
        return $name !== '' ? $name : (string) $libraryid;
    }

    /**
     * The setting text with every API key replaced by the mask.
     *
     * @param string $text
     * @return string
     */
    public static function mask(string $text): string {
        $lines = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $parts = explode(',', $line, 3);
            if (count($parts) >= 2 && trim($parts[1]) !== '') {
                $parts[1] = self::MASK;
                $line = implode(',', array_map('trim', $parts));
            }
            $lines[] = $line;
        }
        return implode("\n", $lines);
    }

    /**
     * Puts back the saved API key on lines where the mask was left in place for a library that is already saved.
     *
     * @param string $text submitted text
     * @param string $saved currently saved text
     * @return string
     */
    public static function unmask(string $text, string $saved): string {
        $known = self::parse($saved)['libraries'];
        $lines = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $parts = array_map('trim', explode(',', $line, 3));
            if (count($parts) >= 2 && $parts[1] === self::MASK && isset($known[(int) $parts[0]])
                    && (string) (int) $parts[0] === $parts[0]) {
                $parts[1] = $known[(int) $parts[0]]->apikey;
                if (isset($parts[2]) && $parts[2] === '') {
                    unset($parts[2]);
                }
                $line = implode(',', $parts);
            }
            $lines[] = $line;
        }
        return trim(implode("\n", $lines));
    }
}
