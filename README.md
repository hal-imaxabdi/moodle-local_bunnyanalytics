# Bunny Stream video analytics for Moodle 4.5 / 5.1 (local_bunnyanalytics)

Tracks how students watch Bunny Stream videos embedded in Moodle courses and shows it to lecturers.
Every viewing session is stored permanently and never changed after it ends (start/end, start and furthest
position, watch time, unique seconds, pauses, rewinds, seeks, replays, reached end, how it ended). A session
is one viewing visit: it ends when the page is closed or reloaded, or after the video was paused or the
student inactive for longer than the inactivity setting; the next play starts a new session.
Watch time only counts while the video plays in a visible tab and the student is active; after a
configurable time without activity the video is paused and the student is asked if they are still watching.
A daily task pulls titles, views and engagement scores from the Bunny Stream API and keeps a daily snapshot.

## Install / update
1. Copy the `bunnyanalytics` folder to `<moodle>/local/bunnyanalytics` (Moodle 5.1: `<moodle>/public/local/bunnyanalytics`), replacing the old one.
2. Visit Site administration → Notifications and confirm the upgrade.
3. Settings: Site administration → Plugins → Local plugins → Bunny Stream video analytics.
   "Bunny libraries": one library per line as `libraryid,apikey,name` (name optional), e.g.
   `123456,abcd1234-...,Discrete Mathematics`. ID and key are in Bunny → Stream → your library → API.
   Keys are shown as `********`; leave that in place to keep a saved key.

## Reports
- Site (admins): Site administration → Reports → Video analytics. Courses, plus the Bunny library with
  Bunny's own views/engagement; click a video for its daily history.
- Course (lecturers): course → More → Video analytics. Tab "Session log": one row per viewing session,
  filtered by student, video and date period. Tab "Summary": totals per video and per student, calculated
  from the sessions in the period. Click a video or a student for details; the period is kept.
- Only teachers, editing teachers, managers and admins (capability `local/bunnyanalytics:viewreports`)
  can open the staff reports. Their own viewings are stored but never shown or counted.
- Students: course → More → My video progress (capability `local/bunnyanalytics:viewown`): their own
  progress only: a summary card (progress ring, videos completed, time watched, last watched) and one card
  per activity in course order, with the video they are partway through highlighted.

## Portal API
A read-only JSON interface for the university portal at `/local/bunnyanalytics/api.php` (off by default;
token and optional IP allow-list in the plugin settings, section "Portal API"). Developer documentation:
[docs/API.md](docs/API.md).

## Maintenance
- `php local/bunnyanalytics/cli/rebuild_summaries.php` recalculates the per-student summaries from the
  sessions (e.g. after changing the completion threshold).
- Data is only ever deleted through Moodle's privacy API. Videos removed from Bunny are marked
  "no longer in Bunny" and keep their title and history.

## Troubleshooting
Every course page ends with an HTML comment `<!-- bunnyanalytics: ... -->` that says whether the
tracker loaded (`loaded course=.. cm=..`) or why not (`skipped ...` / `error ...`).

## Changes
- 0.5.2: "My video progress" redesigned: summary card with a progress ring and three stats, one card per
  activity with a per-video segmented bar, numbered rows, the in-progress video highlighted; only the
  activity being worked on starts open. New styles.css (scoped to the page). No database changes.
- 0.5.1: compact "My video progress": one summary line, videos grouped by activity (collapsible, completed
  groups start collapsed), one row per video. Video detection also reads Lesson answers, follows the Lesson
  page order, links to the exact Lesson page or Book chapter, includes activities shown with restrictions and
  subsections, and lists videos students watched in an activity even when the embed can't be read from its
  content. No database changes.
- 0.5.0: "My video progress" page for students; staff and site admins are no longer shown or counted in
  the reports; one shared completion rule; tracking status on the site report; the tracker reports
  rejected saves in the browser console. No database changes.
- 0.4.0: portal API (api.php): courses, videos, sessions (with safe sync via sinceid) and summary, using the
  same numbers as the reports; token, IP allow-list and last-access times in the settings. No database changes.
- 0.3.1: formal report layout: fewer columns on screen (full detail in downloads), clean video titles,
  "Not recorded" for time watched before 0.2.0, help icons, dates as dd/mm/yyyy hh:mm. No database changes.
- 0.3.0: student page removed; course report split into Session log (paged, filters) and Summary,
  both for a chosen date period; start position and closed flag per session; sessions close after the
  inactivity time and are never changed afterwards; per-batch watch time capped at one send interval.
- 0.2.1: several Bunny libraries ("Bunny libraries" setting, keys masked); the daily task fetches every
  library and carries on if one fails; Library column in the admin report; untitled videos shown as
  "Untitled video (library <id>)", with the video GUID as tooltip and as a "Video ID" column in downloads.
- 0.2.0: permanent viewing sessions; summary rebuilt from sessions; daily Bunny snapshots; removed videos kept;
  student ID in reports; per-student view; "My video progress" for students; inactivity pause and
  hidden-tab detection; server caps watch time to real elapsed time; unused columns removed.
- 0.1.2: pauses detected even when the player doesn't report them; one timeline drag counts as one seek/rewind.
- 0.1.1: footer status comment, tracking treated as on unless explicitly disabled,
  course detection fallback via page context.
- 0.1.0: first version.
