// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

/**
 * Listens to Bunny Stream players on the page and reports what the student does to Moodle.
 *
 * Watch time only counts while the video is really playing (its time moves forward), the tab is
 * visible and the student has been active recently.
 *
 * One session = one viewing visit, with its own random id. Pauses, rewinds and replays during the visit
 * stay in that session. It ends when the page is closed or reloaded, or when the video has been paused
 * (or the student inactive) for longer than the inactivity setting. The next play then starts a new session.
 *
 * @module     local_bunnyanalytics/tracker
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/* global M */

const IFRAME_RE = /mediadelivery\.net\/(?:embed|play)\/(\d+)\/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/i;
const SEGMENT_GAP = 3; // A jump bigger than this (seconds) is a seek, not normal playback.
const REWIND_MIN = 5; // Jumping back more than this counts as a rewind.
const MAX_QUEUE = 200;
const SCRUB_WINDOW = 1200; // Jumps closer together than this (ms) are one drag of the timeline.
const STALL_MS = 2500; // Time not moving for this long while playing counts as a pause.
const MAX_TICK = 2; // Never count more than this many seconds between two time updates.
const ACTIVITY_THROTTLE = 1000; // Handle page activity at most once per this many ms.
const PLAYER_ACTIVITY_EVENTS = ['seeked', 'volumechange', 'ratechange', 'mute', 'unmute', 'fullscreenchange'];

let config = null;
let playerjsPromise = null;
let lastActivity = Date.now();
let lastActivityHandled = 0;
const trackers = [];

const round1 = (n) => Math.round(Number(n) * 10) / 10;
const randomId = () => Math.random().toString(36).slice(2, 12) + Date.now().toString(36);
const isVisible = () => document.visibilityState !== 'hidden';

/**
 * Loads Bunny's player.js through RequireJS (a plain script tag would clash with Moodle's AMD loader).
 *
 * @returns {Promise<Object>}
 */
const loadPlayerJs = () => {
    if (!playerjsPromise) {
        playerjsPromise = new Promise((resolve, reject) => {
            if (window.playerjs) {
                resolve(window.playerjs);
                return;
            }
            window.require([config.playerjsurl], (mod) => resolve(mod || window.playerjs), reject);
        });
    }
    return playerjsPromise;
};

/**
 * Reports a batch Moodle did not save in the browser console, so a tracking problem can be diagnosed
 * (Moodle answers HTTP 200 with {error: true, exception: {...}} when a web service call fails).
 *
 * @param {Response} response
 * @returns {Promise}
 */
const checkReply = (response) => response.json().then((result) => {
    const reply = Array.isArray(result) ? result[0] : result;
    if (reply && reply.error) {
        const reason = (reply.exception && (reply.exception.message || reply.exception.errorcode)) || reply.error;
        window.console.warn('local_bunnyanalytics: viewing progress was not saved: ' + reason);
    }
    return reply;
});

/**
 * Sends a batch to the Moodle web service. keepalive lets it finish even if the page is closing.
 *
 * @param {Object} args
 */
const send = (args) => {
    const url = M.cfg.wwwroot + '/lib/ajax/service.php?sesskey=' + encodeURIComponent(M.cfg.sesskey) +
        '&info=local_bunnyanalytics_log_events';
    const body = JSON.stringify([{index: 0, methodname: 'local_bunnyanalytics_log_events', args}]);
    try {
        fetch(url, {
            method: 'POST',
            body,
            keepalive: true,
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/json'},
        }).then(checkReply).catch((e) => {
            window.console.warn('local_bunnyanalytics: viewing progress could not be sent: ' + e);
        });
    } catch (e) {
        // Tracking must never break the page.
    }
};

/**
 * The student did something: on the Moodle page, or in a player.
 */
const noteActivity = () => {
    lastActivity = Date.now();
    trackers.forEach((t) => t.onActivity());
};

/**
 * Page activity (mouse, keys, touch, scroll), throttled because mousemove fires constantly.
 */
const onPageActivity = () => {
    const now = Date.now();
    if (now - lastActivityHandled < ACTIVITY_THROTTLE) {
        lastActivity = now;
        return;
    }
    lastActivityHandled = now;
    noteActivity();
};

class VideoTracker {
    /**
     * @param {HTMLIFrameElement} iframe
     * @param {Object} playerjs
     * @param {string} libraryid
     * @param {string} videoguid
     */
    constructor(iframe, playerjs, libraryid, videoguid) {
        this.iframe = iframe;
        this.libraryid = parseInt(libraryid, 10);
        this.videoguid = videoguid.toLowerCase();
        this.queue = [];
        this.lastPos = 0;
        this.duration = 0;
        this.ended = false;
        this.justReplayed = false;
        this.hasPos = false;
        this.playing = false;
        this.lastTick = 0;
        this.lastAdvance = 0;
        this.scrub = null;
        this.lastSent = Date.now();
        this.lastStop = 'paused'; // Why playback last stopped: 'paused' or 'ended'.
        this.stoppedAt = Date.now(); // When playback last stopped.
        this.idle = false; // Paused by us for inactivity, waiting for the student.
        this.idleStopped = false; // The player really stopped after our pause() call.
        this.message = null;
        this.startSession();

        // The Player must exist before the iframe loads, or it misses the "ready" handshake.
        // So we create it first, then reload the iframe. A unique src param also avoids
        // player.js mixing up two players of the same video on one page.
        this.player = new playerjs.Player(iframe);
        const url = new URL(iframe.src, window.location.href);
        url.searchParams.set('ba', this.sessionid);
        iframe.src = url.toString();

        this.player.on('ready', () => this.bind());
    }

    /**
     * Starts a fresh viewing session (new id, nothing counted yet).
     */
    startSession() {
        this.sessionid = randomId();
        this.started = false; // Becomes true when playback starts; only then is anything sent.
        this.sessionEnded = false;
        this.segments = [];
        this.segStart = null;
        this.active = 0;
        this.sentReason = '';
    }

    bind() {
        const p = this.player;
        p.getDuration((d) => {
            this.duration = Number(d) || this.duration;
        });
        // Bunny's player does not always send play/pause, so these events and the time
        // updates both feed the same playing/paused state, and each change is counted once.
        p.on('play', () => {
            noteActivity();
            if (this.idle) {
                this.resumeFromIdle();
            }
            this.markPlaying();
        });
        p.on('pause', () => {
            if (this.idle) {
                // Our own inactivity pause, not the student's.
                this.idleStopped = true;
                return;
            }
            noteActivity();
            this.markPaused();
        });
        p.on('ended', () => {
            this.finishScrub();
            this.closeSegment(false);
            if (this.playing) {
                this.stoppedAt = Date.now();
            }
            this.playing = false;
            this.lastStop = 'ended';
            if (!this.ended) {
                this.ended = true;
                this.push('ended', this.duration || this.lastPos);
            }
            this.flush();
        });
        p.on('timeupdate', (data) => this.onTime(data || {}));
        PLAYER_ACTIVITY_EVENTS.forEach((name) => {
            try {
                p.on(name, noteActivity);
            } catch (e) {
                // Not every player build supports every event.
            }
        });

        this.stallTimer = setInterval(() => this.check(), 1000);
    }

    /**
     * Runs every second: unreported pauses, inactivity, and sessions paused for too long.
     */
    check() {
        const now = Date.now();
        // Detects pauses the player didn't report: time stopped moving while we thought it was playing.
        if (this.playing && now - this.lastAdvance > STALL_MS) {
            this.markPaused();
        }
        if (this.idle && !this.idleStopped && now - this.lastAdvance > STALL_MS) {
            this.idleStopped = true;
        }
        const idlems = (config.idletimeout || 0) * 60000;
        if (idlems > 0 && this.playing && !this.idle && now - lastActivity > idlems) {
            this.goIdle();
        }
        // Paused (or at the end) for longer than the inactivity time: this viewing is over.
        if (idlems > 0 && !this.playing && !this.idle && this.started && !this.sessionEnded
                && now - this.stoppedAt > idlems) {
            this.endSession(this.lastStop);
        }
    }

    /**
     * Called on any student activity.
     */
    onActivity() {
        // If the player ignored our pause and is still playing, the student is back: count again.
        if (this.idle && !this.idleStopped && Date.now() - this.lastAdvance < STALL_MS) {
            this.resumeFromIdle();
        }
    }

    /**
     * No activity for too long: end the session, pause the video and ask if they are still watching.
     */
    goIdle() {
        this.endSession('idle');
        this.playing = false;
        this.idle = true;
        this.idleStopped = false;
        try {
            this.player.pause();
        } catch (e) {
            // The player may not support pause(); we just stop counting then.
        }
        this.showMessage();
    }

    resumeFromIdle() {
        this.idle = false;
        this.idleStopped = false;
        this.hideMessage();
        lastActivity = Date.now();
        if (this.sessionEnded) {
            this.startSession();
        }
    }

    /**
     * Ends the current session for good; the next play starts a new one.
     *
     * @param {string} reason
     */
    endSession(reason) {
        this.finishScrub();
        this.closeSegment(false);
        this.flush(reason, true);
        this.sessionEnded = true;
    }

    showMessage() {
        if (!this.message) {
            this.message = document.createElement('div');
            this.message.className = 'alert alert-info mt-2 local-bunnyanalytics-idle';
            this.message.setAttribute('role', 'status');
            this.message.tabIndex = -1;
            this.message.textContent = (config.strings && config.strings.idle) || '';
            // Responsive embeds position the iframe absolutely inside a wrapper: put the message below the wrapper.
            let anchor = this.iframe;
            if (window.getComputedStyle(anchor).position === 'absolute' && anchor.parentElement) {
                anchor = anchor.parentElement;
            }
            anchor.insertAdjacentElement('afterend', this.message);
        }
        this.message.hidden = false;
        // Moving focus out of the iframe means the student's next click in the player fires a window
        // blur, which we can see (clicks inside the cross-origin iframe are otherwise invisible).
        try {
            this.message.focus({preventScroll: true});
        } catch (e) {
            // Ignore.
        }
    }

    hideMessage() {
        if (this.message) {
            this.message.hidden = true;
        }
    }

    markPlaying() {
        if (this.playing) {
            return;
        }
        if (this.sessionEnded) {
            // The previous viewing is over: this play starts a new session (from the start, not a replay).
            this.startSession();
            this.ended = false;
        }
        this.playing = true;
        this.started = true;
        this.lastAdvance = Date.now();
        lastActivity = Date.now(); // Starting playback is the student acting.
        if (this.ended) {
            this.ended = false;
            this.justReplayed = true;
            this.push('replay', 0);
            this.push('play', 0);
        } else {
            this.push('play', this.lastPos);
        }
    }

    markPaused() {
        if (!this.playing) {
            return;
        }
        this.playing = false;
        this.stoppedAt = Date.now();
        this.finishScrub();
        this.closeSegment(false);
        // Stopping at the very end is the video finishing, not a pause.
        if (this.duration && this.lastPos >= this.duration - 1) {
            this.lastStop = 'ended';
            if (!this.ended) {
                this.ended = true;
                this.push('ended', this.duration);
            }
            this.flush();
            return;
        }
        this.lastStop = 'paused';
        this.push('pause', this.lastPos);
        this.flush();
    }

    /**
     * Records the jump, merging rapid jumps (dragging the timeline) into one action.
     *
     * @param {number} from
     * @param {number} to
     */
    noteJump(from, to) {
        const now = Date.now();
        if (this.scrub && now - this.scrub.at < SCRUB_WINDOW) {
            this.scrub.to = to;
            this.scrub.at = now;
        } else {
            this.finishScrub();
            this.scrub = {from, to, at: now};
        }
        clearTimeout(this.scrubTimer);
        this.scrubTimer = setTimeout(() => this.finishScrub(), SCRUB_WINDOW);
    }

    finishScrub() {
        clearTimeout(this.scrubTimer);
        if (!this.scrub) {
            return;
        }
        const {from, to} = this.scrub;
        this.scrub = null;
        const delta = to - from;
        if (delta < -REWIND_MIN) {
            this.push('rewind', to);
        } else if (delta > SEGMENT_GAP) {
            this.push('seek', to);
        }
    }

    /**
     * @param {{seconds: number, duration: number}} data
     */
    onTime(data) {
        const t = Number(data.seconds) || 0;
        if (data.duration) {
            this.duration = Number(data.duration);
        }
        const now = Date.now();
        const elapsed = this.lastTick ? (now - this.lastTick) / 1000 : 0;
        this.lastTick = now;
        const delta = t - this.lastPos;
        const jumped = this.hasPos && (delta < -1 || delta > SEGMENT_GAP);
        const visible = isVisible();

        if (jumped) {
            // Close the old range; a new one starts where they landed once playback moves on.
            this.closeSegment(false);
            // Going back to 0 after the end is a replay, not a rewind.
            if (!this.justReplayed && !(this.ended && t < 2)) {
                this.noteJump(this.lastPos, t);
                noteActivity();
            }
        } else if (delta > 0.05 && elapsed > 0 && delta < elapsed * 2.5 + 0.3) {
            // Time moving forward at roughly real speed means the video is playing.
            this.lastAdvance = now;
            if (this.idle && this.idleStopped) {
                // The player stopped after our pause and now plays again: the student pressed play.
                this.resumeFromIdle();
            }
            if (!this.idle) {
                this.markPlaying();
                if (visible) {
                    if (this.segStart === null) {
                        this.segStart = this.lastPos;
                    }
                    this.active += Math.min(elapsed, MAX_TICK);
                }
            }
        }
        if (!visible) {
            this.closeSegment(false);
        }
        this.hasPos = true;
        this.justReplayed = false;
        this.lastPos = t;

        if (now - this.lastSent > config.flushinterval * 1000) {
            this.closeSegment(true);
            this.flush();
        }
    }

    addSegment(start, end) {
        if (end - start > 0.5) {
            this.segments.push({start: round1(start), end: round1(end)});
        }
    }

    /**
     * @param {boolean} keepOpen continue the current range from here (still playing)
     */
    closeSegment(keepOpen) {
        if (this.segStart === null) {
            return;
        }
        this.addSegment(this.segStart, this.lastPos);
        this.segStart = keepOpen ? this.lastPos : null;
    }

    push(type, position) {
        if (this.queue.length < MAX_QUEUE) {
            this.queue.push({type, position: round1(position || 0), time: Math.floor(Date.now() / 1000)});
        }
    }

    /**
     * Why the session is not being counted right now ('' while playing in a visible tab).
     *
     * @returns {string}
     */
    currentReason() {
        if (!this.playing) {
            return this.lastStop;
        }
        return isVisible() ? '' : 'hidden';
    }

    /**
     * Sends what is pending for this session.
     *
     * @param {string} [reason] why the session stops; defaults to the current state
     * @param {boolean} [final] the session ends with this batch (always sent)
     */
    flush(reason, final = false) {
        this.lastSent = Date.now();
        if (this.sessionEnded) {
            return;
        }
        if (reason === undefined) {
            reason = this.currentReason();
        }
        if (!this.started) {
            return; // Nothing played yet in this session; keep any events for when it does.
        }
        if (!final && !this.queue.length && !this.segments.length && this.active < 0.5 && reason === this.sentReason) {
            return;
        }
        send({
            courseid: config.courseid,
            cmid: config.cmid,
            libraryid: this.libraryid,
            videoguid: this.videoguid,
            sessionid: this.sessionid,
            duration: round1(this.duration),
            position: round1(this.lastPos),
            activeseconds: round1(this.active),
            endreason: reason,
            final,
            events: this.queue.splice(0),
            segments: this.segments.splice(0),
        });
        this.active = 0;
        this.sentReason = reason;
    }

    /**
     * Tab hidden: stop counting now and send what is pending.
     */
    onHidden() {
        this.finishScrub();
        this.closeSegment(false);
        this.flush();
    }

    /**
     * Page is being closed or reloaded: the session ends here.
     */
    onLeave() {
        if (!this.started || this.sessionEnded) {
            return;
        }
        this.endSession('closed');
        // If the browser restores this page from its back/forward cache, playing again starts a new session.
        this.playing = false;
    }
}

/**
 * Finds Bunny iframes not yet tracked and attaches a tracker to each.
 *
 * @param {Object} playerjs
 */
const attach = (playerjs) => {
    document.querySelectorAll('iframe').forEach((iframe) => {
        if (iframe.dataset.bunnyTracked) {
            return;
        }
        const match = IFRAME_RE.exec(iframe.getAttribute('src') || '');
        if (!match) {
            return;
        }
        iframe.dataset.bunnyTracked = '1';
        trackers.push(new VideoTracker(iframe, playerjs, match[1], match[2]));
    });
};

const hasBunnyIframe = () => Array.from(document.querySelectorAll('iframe'))
    .some((f) => !f.dataset.bunnyTracked && IFRAME_RE.test(f.getAttribute('src') || ''));

/**
 * Entry point, called from the plugin's footer hook.
 *
 * @param {Object} cfg {courseid, cmid, playerjsurl, flushinterval, idletimeout, strings}
 */
export const init = (cfg) => {
    if (config) {
        return;
    }
    config = cfg;
    lastActivity = Date.now();

    const start = () => loadPlayerJs().then((playerjs) => {
        attach(playerjs);
        return playerjs;
    }).catch(() => null);

    if (hasBunnyIframe()) {
        start();
    }

    // Videos added later (collapsed sections, Book chapters loaded dynamically, etc.).
    new MutationObserver(() => {
        if (hasBunnyIframe()) {
            start();
        }
    }).observe(document.body, {childList: true, subtree: true});

    // Activity on the Moodle page. Clicks inside the player can't be seen (cross-origin iframe),
    // but the first click into it moves focus there, which blurs this window.
    ['mousemove', 'mousedown', 'keydown', 'touchstart', 'wheel'].forEach((name) => {
        document.addEventListener(name, onPageActivity, {passive: true, capture: true});
    });
    window.addEventListener('scroll', onPageActivity, {passive: true, capture: true});
    window.addEventListener('blur', () => {
        setTimeout(() => {
            if (document.activeElement && document.activeElement.tagName === 'IFRAME') {
                noteActivity();
            }
        }, 0);
    });

    // Hidden tab: stop counting immediately and send what is pending. Coming back counts as activity.
    document.addEventListener('visibilitychange', () => {
        if (isVisible()) {
            noteActivity();
        } else {
            trackers.forEach((t) => t.onHidden());
        }
    });
    window.addEventListener('pagehide', () => trackers.forEach((t) => t.onLeave()));
};
