<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_bunnyanalytics;

/**
 * Finds the Bunny Stream videos of a course, grouped by the activity (or section) they are in, in course order.
 *
 * Two sources are combined:
 * 1. The course content: Bunny player URLs (mediadelivery.net/embed|play/<library>/<guid>) in section summaries,
 *    activity descriptions, Page content, Book chapters, Lesson pages and answers, and URL activities.
 * 2. What was actually watched: a video that students watched inside an activity that is still in the course is
 *    listed under that activity even when its embed can't be read from the content (for example when it is added
 *    by a filter or a shortcode). Videos the given user watched that are no longer anywhere in the course are listed
 *    in a last "Other videos" group.
 *
 * Only sections and activities the given user can see on the course page are included.
 *
 * @package    local_bunnyanalytics
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_videos {

    /** @var string Same pattern the tracker (amd/src/tracker.js) uses to recognise Bunny players. */
    const EMBED_RE = '~mediadelivery\.net/(?:embed|play)/(\d+)/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})~i';

    /**
     * The course's videos, grouped in course order. Each video is listed once (first appearance wins).
     *
     * @param \stdClass $course
     * @param int $userid whose visibility applies (the logged-in user)
     * @return array of stdClass {name, type (e.g. "Lesson", '' for other videos),
     *     videos: array of stdClass {videoguid, cmid, url (\moodle_url), fromcontent}}
     */
    public static function in_course(\stdClass $course, int $userid): array {
        $modinfo = get_fast_modinfo($course, $userid);
        $texts = self::module_texts($modinfo);
        $groups = [];
        $seen = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            // Subsections are walked from the activity that holds them, so they keep their place in the course.
            if (!$section->is_delegated()) {
                self::walk_section($course, $modinfo, $section, $texts, $groups, $seen);
            }
        }
        self::add_watched($course, $userid, $groups, $seen);
        return array_values(array_filter($groups, fn($g) => !empty($g->videos)));
    }

    /**
     * Adds a section (its summary, then each activity) to the groups.
     *
     * @param \stdClass $course
     * @param \course_modinfo $modinfo
     * @param \section_info $section
     * @param array $texts see {@see module_texts()}
     * @param array $groups key => group, updated
     * @param array $seen videoguid => true, updated
     */
    protected static function walk_section(\stdClass $course, \course_modinfo $modinfo, \section_info $section,
            array $texts, array &$groups, array &$seen): void {
        // Sections shown with their restrictions ("Not available unless...") are listed too.
        if (!$section->uservisible && !($section->visible && !empty($section->availableinfo))) {
            return;
        }
        $key = 'section-' . $section->id;
        $groups[$key] = (object) ['name' => get_section_name($course, $section), 'type' => get_string('section'),
            'videos' => []];
        $url = new \moodle_url('/course/view.php', ['id' => $course->id], 'section-' . $section->section);
        self::collect((string) $section->summary, 0, $url, $groups[$key], $seen);

        foreach ($modinfo->sections[$section->section] ?? [] as $cmid) {
            $cm = $modinfo->cms[$cmid];
            if (!$cm->uservisible && !$cm->is_visible_on_course_page()) {
                continue;
            }
            $delegated = $cm->get_delegated_section_info();
            if ($delegated) {
                self::walk_section($course, $modinfo, $delegated, $texts, $groups, $seen);
                continue;
            }
            $key = 'cm-' . $cmid;
            $groups[$key] = (object) ['name' => $cm->get_formatted_name(), 'type' => $cm->modfullname, 'videos' => [],
                'url' => self::cm_url($cm)];
            foreach ($texts[$cmid] ?? [] as [$text, $where]) {
                self::collect($text, (int) $cmid, $where ?? $groups[$key]->url, $groups[$key], $seen);
            }
        }
    }

    /**
     * Adds videos that were watched in this course but not found in its content.
     *
     * Students' viewings place a video in the activity where it was watched; the user's own viewings of a video that
     * is no longer in any visible activity go to the "Other videos" group. Staff viewings are not used.
     *
     * @param \stdClass $course
     * @param int $userid
     * @param array $groups key => group, updated
     * @param array $seen videoguid => true, updated
     */
    protected static function add_watched(\stdClass $course, int $userid, array &$groups, array &$seen): void {
        global $DB;
        [$studentsql, $params] = report::student_ids_sql((int) $course->id);
        $params += ['cvcourseid' => $course->id, 'cvuserid' => $userid, 'cvown' => $userid];
        $rs = $DB->get_recordset_sql("SELECT s.videoguid, s.cmid, COUNT(1) AS viewings,
                                             SUM(CASE WHEN s.userid = :cvown THEN 1 ELSE 0 END) AS own
                                        FROM {local_bunnyanalytics_sess} s
                                       WHERE s.courseid = :cvcourseid
                                         AND (s.userid = :cvuserid OR s.userid IN ($studentsql))
                                    GROUP BY s.videoguid, s.cmid", $params);
        $places = [];
        $own = [];
        foreach ($rs as $r) {
            if (isset($seen[$r->videoguid])) {
                continue;
            }
            if ($r->own) {
                $own[$r->videoguid] = true;
            }
            $key = 'cm-' . (int) $r->cmid;
            if ($r->cmid && isset($groups[$key])) {
                $places[$r->videoguid][$key] = ($places[$r->videoguid][$key] ?? 0) + (int) $r->viewings;
            }
        }
        $rs->close();

        $other = (object) ['name' => get_string('myothervideos', 'local_bunnyanalytics'), 'type' => '', 'videos' => []];
        ksort($own);
        foreach (array_keys($places + $own) as $guid) {
            if (!empty($places[$guid])) {
                // The activity where it was watched most.
                arsort($places[$guid]);
                $key = array_key_first($places[$guid]);
                $groups[$key]->videos[] = (object) ['videoguid' => $guid, 'cmid' => (int) substr($key, 3),
                    'url' => $groups[$key]->url, 'fromcontent' => false];
            } else {
                $other->videos[] = (object) ['videoguid' => $guid, 'cmid' => 0,
                    'url' => new \moodle_url('/course/view.php', ['id' => $course->id]), 'fromcontent' => false];
            }
            $seen[$guid] = true;
        }
        $groups['other'] = $other;
    }

    /**
     * Where an activity is opened: its own page, or its place on the course page (e.g. text and media areas).
     *
     * @param \cm_info $cm
     * @return \moodle_url
     */
    protected static function cm_url(\cm_info $cm): \moodle_url {
        return $cm->url ?: new \moodle_url('/course/view.php', ['id' => $cm->course], 'module-' . $cm->id);
    }

    /**
     * Adds the Bunny videos found in a text to a group.
     *
     * @param string $text
     * @param int $cmid 0 for a section summary
     * @param \moodle_url $url where the student watches it
     * @param \stdClass $group updated
     * @param array $seen videoguid => true, updated
     */
    protected static function collect(string $text, int $cmid, \moodle_url $url, \stdClass $group, array &$seen): void {
        if ($text === '' || !preg_match_all(self::EMBED_RE, $text, $matches, PREG_SET_ORDER)) {
            return;
        }
        foreach ($matches as $m) {
            $guid = strtolower($m[2]);
            if (!isset($seen[$guid])) {
                $seen[$guid] = true;
                $group->videos[] = (object) ['videoguid' => $guid, 'cmid' => $cmid, 'url' => $url, 'fromcontent' => true];
            }
        }
    }

    /**
     * The texts of every activity that can hold an embedded video, fetched in bulk per activity type.
     *
     * @param \course_modinfo $modinfo
     * @return array cmid => list of [text, \moodle_url|null] (null: the activity's own link)
     */
    protected static function module_texts(\course_modinfo $modinfo): array {
        global $DB;
        $bytype = [];
        foreach ($modinfo->cms as $cm) {
            $bytype[$cm->modname][(int) $cm->instance] = (int) $cm->id;
        }
        $texts = [];
        foreach ($bytype as $modname => $instances) {
            $columns = $DB->get_columns($modname);
            $fields = array_values(array_intersect(['intro', 'content', 'externalurl'], array_keys($columns)));
            if ($fields) {
                foreach ($DB->get_records_list($modname, 'id', array_keys($instances), '', 'id, ' . implode(', ', $fields))
                        as $record) {
                    $text = '';
                    foreach ($fields as $field) {
                        $text .= ' ' . $record->$field;
                    }
                    $texts[$instances[$record->id]][] = [$text, null];
                }
            }
            if ($modname === 'book') {
                [$insql, $params] = $DB->get_in_or_equal(array_keys($instances));
                $rs = $DB->get_recordset_select('book_chapters', "bookid $insql AND hidden = 0", $params, 'pagenum, id',
                    'id, bookid, content');
                foreach ($rs as $chapter) {
                    $cmid = $instances[$chapter->bookid];
                    $texts[$cmid][] = [$chapter->content,
                        new \moodle_url('/mod/book/view.php', ['id' => $cmid, 'chapterid' => $chapter->id])];
                }
                $rs->close();
            } else if ($modname === 'lesson') {
                foreach (self::lesson_pages(array_keys($instances)) as $page) {
                    $cmid = $instances[$page->lessonid];
                    $texts[$cmid][] = [$page->contents . ' ' . $page->answers,
                        new \moodle_url('/mod/lesson/view.php', ['id' => $cmid, 'pageid' => $page->id])];
                }
            }
        }
        return $texts;
    }

    /**
     * Lesson pages in the order students go through them (the page chain), with their answers' text.
     *
     * @param array $lessonids
     * @return array of stdClass {id, lessonid, contents, answers}
     */
    protected static function lesson_pages(array $lessonids): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($lessonids);
        $pages = $DB->get_records_select('lesson_pages', "lessonid $insql", $params, 'id',
            'id, lessonid, prevpageid, nextpageid, contents');
        foreach ($pages as $page) {
            $page->answers = '';
        }
        $rs = $DB->get_recordset_select('lesson_answers', "lessonid $insql", $params, 'id', 'id, pageid, answer, response');
        foreach ($rs as $answer) {
            if (isset($pages[$answer->pageid])) {
                $pages[$answer->pageid]->answers .= ' ' . $answer->answer . ' ' . $answer->response;
            }
        }
        $rs->close();

        // Follow each lesson's chain from its first page; pages off the chain follow, by id.
        $ordered = [];
        foreach ($pages as $page) {
            if ((int) $page->prevpageid !== 0) {
                continue;
            }
            for ($p = $page; $p && !isset($ordered[$p->id]) && (int) $p->lessonid === (int) $page->lessonid;
                    $p = $pages[$p->nextpageid] ?? null) {
                $ordered[$p->id] = $p;
            }
        }
        return array_values($ordered + $pages);
    }
}
