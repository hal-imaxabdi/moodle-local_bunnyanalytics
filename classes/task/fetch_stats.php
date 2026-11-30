<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics\task;

use local_bunnyanalytics\api;
use local_bunnyanalytics\libraries;

/**
 * Pulls video titles and aggregate stats (views, watch time, engagement) from Bunny once a day,
 * for every library in the "Bunny libraries" setting.
 *
 * - The current values are kept in local_bunnyanalytics_videos.
 * - A snapshot per video per day goes to local_bunnyanalytics_daily (a second run on the same day updates it).
 * - Videos of a library that Bunny no longer lists are marked as missing, never deleted,
 *   so their title and all viewing history stay in the reports.
 * - If one library fails (wrong key, timeout), it is logged and the other libraries are still fetched.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fetch_stats extends \core\task\scheduled_task {

    /**
     * Task name.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskfetchstats', 'local_bunnyanalytics');
    }

    /**
     * Runs the task.
     */
    public function execute() {
        $libraries = libraries::configured();
        if (!$libraries) {
            mtrace('Bunny analytics: no Bunny libraries configured, skipping.');
            return;
        }
        $days = (int) get_config('local_bunnyanalytics', 'statsdays') ?: 365;
        $now = time();
        $statdate = (int) (new \DateTime('@' . $now))->setTimezone(\core_date::get_server_timezone_object())->format('Ymd');
        $failed = 0;

        foreach ($libraries as $library) {
            $label = $library->name !== '' ? "{$library->id} ({$library->name})" : (string) $library->id;
            mtrace("Bunny analytics: library {$label}");
            try {
                $this->fetch_library(new api($library->id, $library->apikey), $days, $now, $statdate);
            } catch (\Throwable $e) {
                // Never log the key; API errors only contain the HTTP status and response text.
                $failed++;
                mtrace("  Library {$label} failed, continuing with the others: " . $e->getMessage());
            }
        }
        $ok = count($libraries) - $failed;
        mtrace("Bunny analytics: {$ok} of " . count($libraries) . " libraries fetched, snapshot for {$statdate}.");
    }

    /**
     * Fetches one library.
     *
     * @param api $api
     * @param int $days statistics period
     * @param int $now
     * @param int $statdate YYYYMMDD
     */
    protected function fetch_library(api $api, int $days, int $now, int $statdate): void {
        global $DB;
        $libraryid = $api->get_library_id();
        $perpage = 100;
        $page = 1;
        $seen = [];

        do {
            // An API error here throws and ends this library, so its videos are never marked missing on a partial list.
            $result = $api->list_videos($page, $perpage);
            $items = $result['items'] ?? [];
            $total = (int) ($result['totalItems'] ?? 0);

            foreach ($items as $video) {
                $guid = strtolower((string) ($video['guid'] ?? ''));
                if ($guid === '') {
                    continue;
                }
                $seen[$guid] = true;
                $engagement = null;
                try {
                    $stats = $api->get_video_statistics($guid, $days);
                    if (isset($stats['engagementScore']) && is_numeric($stats['engagementScore'])) {
                        $engagement = round((float) $stats['engagementScore'], 2);
                    }
                } catch (\moodle_exception $e) {
                    mtrace("  Could not fetch statistics for {$guid}: " . $e->getMessage());
                }

                $row = (object) [
                    'libraryid' => $libraryid,
                    'videoguid' => $guid,
                    'title' => \core_text::substr((string) ($video['title'] ?? ''), 0, 255),
                    'length' => (int) ($video['length'] ?? 0),
                    'bunnyviews' => (int) ($video['views'] ?? 0),
                    'totalwatchtime' => (int) ($video['totalWatchTime'] ?? 0),
                    'engagementscore' => $engagement,
                    'timefetched' => $now,
                    'timemissing' => 0,
                ];
                if ($id = $DB->get_field('local_bunnyanalytics_videos', 'id', ['videoguid' => $guid])) {
                    $row->id = $id;
                    $DB->update_record('local_bunnyanalytics_videos', $row);
                } else {
                    $DB->insert_record('local_bunnyanalytics_videos', $row);
                }

                $snapshot = (object) [
                    'videoguid' => $guid,
                    'libraryid' => $libraryid,
                    'statdate' => $statdate,
                    'views' => $row->bunnyviews,
                    'totalwatchtime' => $row->totalwatchtime,
                    'engagementscore' => $engagement,
                ];
                if ($id = $DB->get_field('local_bunnyanalytics_daily', 'id', ['videoguid' => $guid, 'statdate' => $statdate])) {
                    $snapshot->id = $id;
                    $DB->update_record('local_bunnyanalytics_daily', $snapshot);
                } else {
                    $DB->insert_record('local_bunnyanalytics_daily', $snapshot);
                }
            }
            $page++;
        } while (!empty($items) && ($page - 1) * $perpage < $total);

        mtrace('  Updated ' . count($seen) . ' videos.');

        // Videos of this library that Bunny no longer lists: keep them, just mark them.
        if (!$seen) {
            mtrace('  Bunny returned no videos for this library, not marking anything as missing.');
            return;
        }
        $missing = 0;
        $known = $DB->get_records('local_bunnyanalytics_videos', ['libraryid' => $libraryid, 'timemissing' => 0],
            '', 'id, videoguid');
        foreach ($known as $video) {
            if (!isset($seen[$video->videoguid])) {
                $DB->set_field('local_bunnyanalytics_videos', 'timemissing', $now, ['id' => $video->id]);
                $missing++;
            }
        }
        if ($missing) {
            mtrace("  {$missing} videos are no longer in Bunny (history kept).");
        }
    }
}
