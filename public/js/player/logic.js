/* The player's decisions, kept apart from the page so node can test them
   (tests/js/player-logic.test.mjs). Nothing here touches the DOM, the
   network or a clock of its own: what it needs is passed in. */

/** ReplayGain in dB to a gain multiplier, held to a range that cannot deafen anyone. */
export function gainFactor(db) {
    const value = Number(db);

    if (!Number.isFinite(value)) {
        return 1;
    }

    return Math.pow(10, Math.min(12, Math.max(-24, value)) / 20);
}

/** 75 is "1:15"; an hour and more is "1:02:03". */
export function formatTime(seconds) {
    const total = Number.isFinite(seconds) && seconds > 0 ? Math.floor(seconds) : 0;
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');

    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

/**
 * What the server is told about the play being left when another starts:
 * the play's id and how far it got, in milliseconds. The server decides
 * from these whether it was a skip (TrackPlayRepository::finish).
 */
export function outgoing(play, media) {
    if (!Number.isInteger(play) || play <= 0) {
        return {};
    }

    const fields = { from: String(play), position: String(Math.round(Math.max(0, media.currentTime || 0) * 1000)) };

    if (Number.isFinite(media.duration) && media.duration > 0) {
        fields.duration = String(Math.round(media.duration * 1000));
    }

    return fields;
}

/**
 * A refused request names a page drawn for a session that has ended: the
 * session's token, fetched fresh, is not the one the page carries. A 403
 * is also what an authorization refusal answers, which a reload would not
 * mend; and one that cannot be checked (offline, no token) reloads nothing.
 */
export function staleToken(page, session) {
    return typeof session === 'string' && session !== '' && session !== page;
}

/** Previous goes back a track only near a track's start; later it starts the track again. */
export const RESTART_AFTER_SEC = 3;

export function previousAction(currentTime) {
    return (currentTime || 0) > RESTART_AFTER_SEC ? 'restart' : 'previous';
}

/**
 * The move to the next track at a natural end, which must happen once and
 * must happen. On a phone asleep in a pocket, the 'ended' event or the
 * request can go missing, and the player sat on a finished track until
 * someone looked (Echo, 27 silent minutes). So a request that has not
 * brought a new play within RETRY_MS is sent again, up to MAX_TRIES. The
 * server answers a repeat naming the same outgoing play with the answer the
 * first got (Player::move), so a retry can never skip a track.
 *
 * `send()` makes the request and returns a promise; `timers` is
 * {set(fn, ms), clear(id)}; `stuck()` says whether the player still sits on
 * the finished play.
 */
export class Advance {
    static RETRY_MS = 4000;

    static MAX_TRIES = 3;

    constructor({ send, timers, stuck, log = () => {} }) {
        this.send = send;
        this.timers = timers;
        this.stuck = stuck;
        this.log = log;
        this.reset(null);
    }

    reset(play) {
        if (this.timer) {
            this.timers.clear(this.timer);
        }

        this.play = play;
        this.tries = 0;
        this.timer = null;
        this.inflight = false;
        this.waited = false;
    }

    /** Moves on from `play`; `fresh` starts a new budget (the listener came back). */
    request(play, reason, fresh = false) {
        if (fresh || this.play !== play) {
            this.reset(play);
        }

        if (this.tries >= Advance.MAX_TRIES) {
            return false;
        }

        this.tries++;
        this.inflight = true;
        this.waited = false;

        if (this.tries > 1) {
            this.log('advance-retry', reason);
        }

        Promise.resolve()
            .then(() => this.send(play))
            .catch(() => {})
            .finally(() => { this.inflight = false; });

        if (this.timer) {
            this.timers.clear(this.timer);
        }

        this.timer = this.timers.set(() => this.check(), Advance.RETRY_MS);

        return true;
    }

    /** Whether the move asked for happened; if not, ask again. */
    check() {
        this.timer = null;

        if (!this.stuck(this.play)) {
            this.reset(null);

            return;
        }

        // Still on its way: a slow phone, not a lost request. A second one now
        // would only race it.
        if (this.inflight && !this.waited) {
            this.waited = true;
            this.timer = this.timers.set(() => this.check(), Advance.RETRY_MS);

            return;
        }

        this.request(this.play, 'no-response');
    }

    /** Coming back to the page, or the watchdog's tick: start one if nothing is in hand. */
    recover(play, reason) {
        if (this.inflight || this.timer || !this.stuck(play)) {
            return false;
        }

        this.log('advance-recovered', reason);

        return this.request(play, reason, true);
    }
}

/**
 * A stream that went quiet without an error: on a weak mobile link the
 * request can die and the element waits on it for ever (Echo: a track that
 * made no sound until the page was reloaded). If it should be playing and
 * has neither moved nor buffered in STALL_MS, it is loaded again, up to
 * MAX_TRIES per stall.
 */
export const STALL_MS = 8000;

export const STALL_MAX_TRIES = 3;

export function stallVerdict({ paused, error, readyState, currentTime, armedAt, tries }) {
    if (paused || error) {
        return 'ok';
    }

    if (readyState >= 3 || currentTime !== armedAt) {
        return 'ok';
    }

    return tries >= STALL_MAX_TRIES ? 'give-up' : 'retry';
}

/**
 * Caps on the diagnostics log: it must never become what breaks playback,
 * so a stuck loop cannot flood it. Bursts of one event collapse to one.
 */
/**
 * Diagnostics wait here and travel together: every change of track is half a
 * dozen media events, and a request each spent the app's rate limit on a few
 * skips (P6e). The player sends when `push` says the queue is full, every
 * FLUSH_MS, and when the page is hidden or left.
 */
/**
 * The player's keyboard shortcuts (P6e): the action a key asks for, or null.
 * Never while typing, so a field keeps every key; never with Ctrl, Alt or
 * Cmd, so the browser's own shortcuts stay its own. Space on a focused
 * button or link presses that, as it always does.
 */
export const SHORTCUTS = {
    ' ': 'toggle',
    k: 'toggle',
    n: 'next',
    p: 'prev',
    l: 'like',
    s: 'shuffle',
    r: 'repeat',
    q: 'queue',
    '/': 'search',
    '?': 'help',
    ArrowRight: 'forward',
    ArrowLeft: 'back',
    ArrowUp: 'louder',
    ArrowDown: 'quieter',
    m: 'mute',
};

export function shortcutFor({ key, ctrlKey = false, altKey = false, metaKey = false, target = null } = {}) {
    if (ctrlKey || altKey || metaKey || typeof key !== 'string') {
        return null;
    }

    const tag = String(target?.tagName ?? '').toUpperCase();

    // Escape leaves a search box (/ is the way in), so the keys are the
    // player's again. What was typed stays.
    if (key === 'Escape' && tag === 'INPUT' && String(target?.type ?? '').toLowerCase() === 'search') {
        return 'leave';
    }

    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target?.isContentEditable) {
        return null;
    }

    if (key === ' ' && (tag === 'BUTTON' || tag === 'A' || tag === 'SUMMARY')) {
        return null;
    }

    return SHORTCUTS[key.length === 1 ? key.toLowerCase() : key] ?? null;
}

export class LogQueue {
    static MAX = 20;

    static FLUSH_MS = 10_000;

    constructor() {
        this.items = [];
    }

    /** Queues one event's fields; true when the queue is full and should go. */
    push(fields, now) {
        this.items.push({ fields, at: now });

        return this.items.length >= LogQueue.MAX;
    }

    /** Everything queued, each with how long ago it happened (`ag`), and empties the queue. */
    drain(now) {
        const out = this.items.map(({ fields, at }) => ({ ...fields, ag: String(Math.max(0, now - at)) }));
        this.items = [];

        return out;
    }

    get size() {
        return this.items.length;
    }
}

export class LogBudget {
    static MAX = 300;

    static GAP_MS = 400;

    constructor() {
        this.sent = 0;
        this.last = new Map();
    }

    allow(key, now) {
        if (this.sent >= LogBudget.MAX) {
            return false;
        }

        const previous = this.last.get(key);

        if (previous !== undefined && now - previous < LogBudget.GAP_MS) {
            return false;
        }

        this.last.set(key, now);
        this.sent++;

        return true;
    }
}

/**
 * One diagnostics line, in ClientLog's short field names: the event, the
 * element's state, and whether the listener's own hand was on the controls
 * in the last second (a pause without it came from outside the page).
 */
export function logFields(event, media, { type = 'track', hash = null, visible = true, ctx = null, ui = false, note = null, crossfade = false } = {}) {
    const fields = { e: event, ty: type, vis: visible ? '1' : '0' };

    if (hash) {
        fields.h = hash;
    }

    if (media) {
        if (Number.isFinite(media.currentTime)) {
            fields.t = String(Math.round(media.currentTime * 1000));
        }

        if (Number.isFinite(media.duration) && media.duration > 0) {
            fields.d = String(Math.round(media.duration * 1000));
        }

        fields.pa = media.paused ? '1' : '0';
        fields.rs = String(media.readyState ?? 0);
        fields.ns = String(media.networkState ?? 0);
        fields.mu = media.muted ? '1' : '0';
        fields.vo = String(Math.round((Number.isFinite(media.volume) ? media.volume : 1) * 100));

        if (media.error) {
            fields.ec = String(media.error.code);
        }
    }

    if (ctx) {
        fields.ctx = ctx;
    }

    if (ui) {
        fields.ui = '1';
    }

    if (crossfade) {
        fields.xf = '1';
    }

    if (note) {
        fields.n = String(note).slice(0, 120);
    }

    return fields;
}

/**
 * Where the volume and the ReplayGain go. A cut (most ReplayGain is one)
 * rides on the element's own volume, so the audio never needs WebAudio: a
 * media element routed through an AudioContext plays silent whenever the
 * context is suspended, which phones do on their own. Only a boost, which
 * the element cannot give, wires the graph, and once wired an element stays
 * wired, so from then on the gain node carries the ReplayGain.
 */
export function levels(volume, factor, graphed) {
    const v = Math.min(1, Math.max(0, Number.isFinite(volume) ? volume : 1));
    const f = Number.isFinite(factor) && factor > 0 ? factor : 1;

    if (graphed || f > 1) {
        return { element: v, node: f, graph: true };
    }

    return { element: v * f, node: 1, graph: false };
}

/*
 * Buffering the next track, and the crossfade into it (P6c).
 *
 * The player has two <audio> elements that take turns. Near a track's end
 * the idle one loads the next track, so the move to it does not wait on a
 * cold load: on a phone with slow round trips a load could outlast the
 * whole crossfade, the outgoing track ran out, and Android froze the silent
 * page (Echo). Hence PRELOAD_SEC, well clear of the fade.
 */
export const PRELOAD_SEC = 45;

export const CROSSFADE_SEC = 6;

/** A fade needs real audio either side of it. */
export const CROSSFADE_MIN_TRACK = 2 * CROSSFADE_SEC;

/** How many straight segments draw each half of the curve: past audible stepping. */
export const CURVE_STEPS = 24;

/** The URL to buffer now, or null: the next track's, inside PRELOAD_SEC of the end, not already there. */
export function preloadDue({ duration, currentTime, next, current, loaded }) {
    if (!next || !Number.isFinite(duration) || duration <= 0) {
        return null;
    }

    if (duration - currentTime > PRELOAD_SEC) {
        return null;
    }

    // Repeat one: the same file is already on the element.
    if (next === current || next === loaded) {
        return null;
    }

    return next;
}

/** Whether to start the fade now. */
export function crossfadeDue({ enabled, wired, running, hasNext, fading, paused, duration, currentTime }) {
    if (!enabled || !wired || !running || !hasNext || fading || paused) {
        return false;
    }

    if (!Number.isFinite(duration) || duration < CROSSFADE_MIN_TRACK) {
        return false;
    }

    const remaining = duration - currentTime;

    return remaining > 0 && remaining <= CROSSFADE_SEC;
}

/**
 * How long the next track gets to arrive once the fade has asked for it.
 * The outgoing track must keep a second of its tail, so that if nothing
 * comes its own end still moves the queue the ordinary way.
 */
export function handoffWait(remainingSec) {
    const ms = Number.isFinite(remainingSec) ? (remainingSec - 1) * 1000 : 3000;

    return Math.max(500, Math.min(3000, ms));
}

/** The fade runs over what is left of the outgoing track, so it reaches silence as that ends. */
export function fadeLength(remainingSec) {
    const left = Number.isFinite(remainingSec) ? remainingSec : CROSSFADE_SEC;

    return Math.max(0.1, Math.min(CROSSFADE_SEC, left));
}

/**
 * One half of an equal-power fade, as points [share of the fade, gain].
 * sin and cos keep in² + out² at 1 throughout, so the level holds steady
 * across the handoff; two straight ramps dip by about 6 dB in the middle,
 * which is heard as one track stopping and another starting (Echo).
 * Never quite zero: an exponential ramp, or a browser, may refuse it.
 */
export const FLOOR = 0.0001;

export function fadeCurve(peak, fadeIn, steps = CURVE_STEPS) {
    const top = Math.max(Number.isFinite(peak) ? peak : 1, FLOOR);
    const points = [[0, fadeIn ? FLOOR : top]];

    for (let i = 1; i <= steps; i++) {
        const x = i / steps;
        const k = fadeIn ? Math.sin((x * Math.PI) / 2) : Math.cos((x * Math.PI) / 2);
        points.push([x, Math.max(top * k, FLOOR)]);
    }

    return points;
}
