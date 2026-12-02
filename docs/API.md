# Video analytics portal API

A read-only JSON interface to the Bunny Stream video analytics in Moodle (plugin `local_bunnyanalytics`).
It returns the same numbers as the "Video analytics" report pages in Moodle.

- Base URL: `https://<moodle-site>/local/bunnyanalytics/api.php`
- Method: `GET` only
- Response: always JSON (`Content-Type: application/json; charset=utf-8`), never cached (`Cache-Control: no-store`)
- Times: Unix timestamps in seconds (UTC)
- Durations: seconds

## 1. Enabling the API (Moodle administrator)

1. Go to *Site administration → Plugins → Local plugins → Bunny Stream video analytics*, section **Portal API**.
2. Tick **Enable portal API**.
3. Click **Generate new token** and confirm. Copy the 48-character token shown and give it to the
   portal team through a secure channel. Generating a new token makes the old one stop working at once.
4. Optional: fill in **Allowed IP addresses** (one address or range per line, e.g. `192.0.2.10` or
   `192.0.2.0/24`). Requests from any other address are refused. If Moodle runs behind a load balancer
   or reverse proxy, make sure Moodle sees the real client address (*Site administration → Server →
   HTTP → Logged IP address source* and the reverse proxy settings), otherwise use the proxy's address.
5. Save changes. The **Portal API** section shows the time of the last successful and the last rejected
   call (updated at most once a minute).

## 2. Authentication

Send the token with every request, in one of these ways (first one recommended):

| Method | Example |
|---|---|
| `Authorization` header | `Authorization: Bearer 3fJk...9xQ` |
| `X-Api-Token` header | `X-Api-Token: 3fJk...9xQ` |
| `token` URL parameter | `api.php?token=3fJk...9xQ&action=courses` |

Prefer a header: tokens in URLs end up in web-server logs, proxy logs and browser history.
The URL parameter is convenient for testing in a browser.

```bash
curl -H "Authorization: Bearer $TOKEN" "https://moodle.example.edu/local/bunnyanalytics/api.php?action=courses"
```

## 3. Errors

Errors are JSON with the HTTP status repeated in `code`:

```json
{"error": "Invalid or missing token.", "code": 401}
```

| HTTP status | When |
|---|---|
| 400 | Missing or invalid parameter, unknown action, `page` and `sinceid` used together |
| 401 | Token missing or wrong |
| 403 | API disabled, no token configured in Moodle, or IP address not allowed |
| 404 | Unknown course (`courseid`) |
| 405 | Request method other than `GET` |
| 500 | Unexpected error (no details are given; check Moodle's logs) |

While Moodle is in maintenance mode or being upgraded, Moodle itself answers with an error.

## 4. Actions

Common rules:

- Student ID (`studentid`) is the Moodle user's **ID number**, or the **username** if the ID number is empty.
- Only students enrolled in the course are counted. Viewings by teachers, managers and site
  administrators are stored in Moodle but never returned or counted.
- `null` means "not available": e.g. `timewatched` is `null` for sessions recorded before plugin
  version 0.2.0, when time watched was not yet measured.
- Nothing else is returned: no e-mail addresses, no Bunny API keys, no other user fields.

### 4.1 `courses`

Courses that have viewing data.

Parameters: none.

```
GET api.php?action=courses
```

```json
{
  "action": "courses",
  "count": 1,
  "courses": [
    {
      "id": 12,
      "shortname": "MATH101",
      "fullname": "Discrete Mathematics",
      "students": 84,
      "sessions": 1532,
      "lastviewed": 1764412800
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `id` | Moodle course ID |
| `shortname`, `fullname` | Course names |
| `students` | Students currently enrolled |
| `sessions` | Viewing sessions by students, all time (including sessions still in progress) |
| `lastviewed` | End time of the latest viewing session, or `null` |

### 4.2 `videos`

Videos known to the plugin.

| Parameter | Required | Meaning |
|---|---|---|
| `courseid` | no | Only videos that have viewing sessions in this course |

```
GET api.php?action=videos&courseid=12
```

```json
{
  "action": "videos",
  "courseid": 12,
  "count": 1,
  "videos": [
    {
      "libraryid": 123456,
      "videoid": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
      "title": "Lecture 03 Sets",
      "originaltitle": "Lecture_03_Sets_FINAL.mp4",
      "length": 1845
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `libraryid` | Bunny Stream library ID, or `null` if unknown |
| `videoid` | Bunny video ID (GUID) |
| `title` | Clean title as shown in Moodle (no file extension, no underscores, no trailing "Final"); "Untitled video (library …)" if Bunny has no title yet |
| `originaltitle` | Title exactly as in Bunny, or `null` if Bunny has no title |
| `length` | Video length in seconds, or `null` if unknown |

### 4.3 `sessions`

The session log: one row per **finished** viewing session. A session is one visit to a page in which
the student played the video. It ends when the page is closed or reloaded, or after the video was
paused or the student was inactive for longer than the inactivity time set in Moodle. A finished
session is never changed again.

| Parameter | Required | Meaning |
|---|---|---|
| `courseid` | no | Only this course |
| `studentid` | no | Only this student (ID number, or username) |
| `videoid` | no | Only this video (GUID) |
| `from`, `to` | no | Only sessions that **started** between these Unix times (inclusive) |
| `perpage` | no | Rows per request, 1–500, default 100 |
| `page` | no | Page number, starting at 0 (page mode) |
| `sinceid` | no | Only sessions with an id higher than this (sync mode, see section 5) |

Use either `page` or `sinceid`, not both. Rows are sorted by `id`, oldest first.

```
GET api.php?action=sessions&courseid=12&from=1764547200&to=1765151999&perpage=2&page=0
```

```json
{
  "action": "sessions",
  "count": 2,
  "perpage": 2,
  "page": 0,
  "total": 37,
  "sessions": [
    {
      "id": 5021,
      "courseid": 12,
      "studentid": "S2024017",
      "studentname": "Amina Hassan",
      "videoid": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
      "title": "Lecture 03 Sets",
      "start": 1764583200,
      "end": 1764584390,
      "timewatched": 1104,
      "coverage": 92.4,
      "pauses": 3,
      "rewinds": 1,
      "replays": 0,
      "endedbecause": "closed"
    },
    {
      "id": 5022,
      "courseid": 12,
      "studentid": "S2024031",
      "studentname": "Omar Ali",
      "videoid": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
      "title": "Lecture 03 Sets",
      "start": 1764590000,
      "end": 1764590610,
      "timewatched": 588,
      "coverage": 31.9,
      "pauses": 0,
      "rewinds": 0,
      "replays": 0,
      "endedbecause": "idle"
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `id` | Session ID (increasing; use it for syncing) |
| `courseid` | Moodle course ID |
| `studentid`, `studentname` | Student ID (ID number or username) and full name |
| `videoid`, `title` | Bunny video ID and clean title |
| `start`, `end` | Session start and end (last update) |
| `timewatched` | Seconds of active viewing (playing, visible tab, student active); `null` for sessions before plugin version 0.2.0 |
| `coverage` | Percentage of the video watched in this session, each part counted once; `null` if the video length is unknown |
| `pauses`, `rewinds`, `replays` | Counts in this session (rewind = jump back of more than 5 seconds; replay = playing again after the end) |
| `endedbecause` | `paused`, `idle` (inactive, paused automatically), `hidden` (browser tab hidden), `closed` (page closed or reloaded), `ended` (video ended), `imported` (recorded before 0.2.0), or `null` if unknown |

Page mode also returns `page` and `total` (number of matching sessions). Sync mode returns
`sinceid`, `nextsinceid` and `more` instead (see below).

### 4.4 `summary`

Totals for one course, exactly as on the **Summary** tab in Moodle: calculated from the viewing sessions
that **started** in the period (including sessions still in progress).

| Parameter | Required | Meaning |
|---|---|---|
| `courseid` | yes | The course |
| `from`, `to` | no | Period as Unix times (inclusive); all time if omitted |

```
GET api.php?action=summary&courseid=12&from=1764547200&to=1765151999
```

```json
{
  "action": "summary",
  "courseid": 12,
  "from": 1764547200,
  "to": 1765151999,
  "enrolled": 84,
  "videos": [
    {
      "videoid": "6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b",
      "title": "Lecture 03 Sets",
      "studentsstarted": 61,
      "studentscompleted": 44,
      "averagecoverage": 78.3,
      "averagetimewatched": 1310,
      "lastviewed": 1765140000
    }
  ],
  "students": [
    {
      "studentid": "S2024017",
      "studentname": "Amina Hassan",
      "videosstarted": 5,
      "videoscompleted": 4,
      "totaltimewatched": 6120,
      "sessions": 9,
      "lastviewed": 1765139000
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `enrolled` | Students currently enrolled (the "x / enrolled" in Moodle) |
| `studentsstarted`, `studentscompleted` | Enrolled students who started / completed the video in the period |
| `averagecoverage` | Average coverage over students who started (each student's sessions combined, each part counted once) |
| `averagetimewatched` | Average seconds of time watched over students who started and whose time was recorded; `null` if none |
| `videosstarted`, `videoscompleted` | Per student: videos started / completed in the period |
| `totaltimewatched` | Per student: seconds of time watched; `null` if only sessions from before 0.2.0 |
| `lastviewed` | End time of the latest session in the period |

A video counts as completed when its coverage reaches the completion threshold set in Moodle (default 90%).

## 5. Syncing new sessions with `sinceid`

To keep a copy of all viewing sessions in the portal, without missing any and without fetching
everything again:

1. Start with `sinceid=0` (or the highest session `id` you already have).
2. Call `api.php?action=sessions&sinceid=<sinceid>&perpage=500`.
3. Store the returned sessions, using `id` as the unique key. Their numbers never change once returned.
   (Only `endedbecause` can still be filled in later for a session that was returned with `null`,
   because it went silent rather than being closed; re-read such sessions with the `sessions` filters
   if you need that value.)
4. Set `sinceid` to the returned `nextsinceid`.
5. If `more` is `true`, repeat from step 2 straight away; otherwise wait (e.g. 15 minutes) and repeat.

```
GET api.php?action=sessions&sinceid=5022&perpage=500
```

```json
{
  "action": "sessions",
  "count": 0,
  "perpage": 500,
  "sinceid": 5022,
  "nextsinceid": 5022,
  "more": false,
  "sessions": []
}
```

Why this never misses a session: sessions are numbered when they **start**, but they appear in the API
only when they **finish**, and a long viewing can finish after newer, shorter ones. In sync mode the API
therefore stops just before the oldest session that is still in progress, and continues from there once
it has finished. A session counts as finished when it has ended, or when it has had no update for longer
than the inactivity time plus one minute (60 minutes if the inactivity pause is switched off), so a
closed browser can never hold the sync back for long.

`courseid`, `studentid`, `videoid`, `from` and `to` can be combined with `sinceid`, for example to sync one
course only.
