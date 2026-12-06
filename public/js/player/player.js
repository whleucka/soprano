/* The music player, outside the part htmx swaps (views/layouts/app.php),
   driven by the JSON the /player routes answer. Echo rebuilt the player
   with every track and hung its state on window to survive; here nothing is
   rebuilt, so the state is this module's.

   Two <audio> elements take turns (decks). The one playing is `audio`; the
   other buffers the next track near the end, and is the one moved to, so
   the next track starts from its buffer. A crossfade plays both, each
   through its own gain node.

   What it must never do is stop by itself. Echo's player did, on phones,
   in ways no console showed, and the guards below (Advance, the stall
   retry, the watchdog, the handoff's fallback, the diagnostics log) each
   answer one of those. The decisions are in logic.js, where node tests
   them. */

import {
    Advance, FLOOR, LogBudget, STALL_MS, crossfadeDue, fadeCurve, fadeLength, formatTime, gainFactor,
    handoffWait, levels, logFields, outgoing, preloadDue, previousAction, stallVerdict,
} from './logic.js';

const bar = document.getElementById('player');
const decks = bar ? [...bar.querySelectorAll('audio[data-deck]')] : [];

if (bar && decks.length === 2) {
    start(bar, decks);
}

function start(bar, decks) {
    const csrf = bar.dataset.csrf || '';
    const $ = (name) => bar.querySelector(`[data-p="${name}"]`);
    const ui = {
        cover: $('cover'), album: $('album'), title: $('title'), artist: $('artist'),
        elapsed: $('elapsed'), length: $('length'), seek: $('seek'), volume: $('volume'),
        toggle: bar.querySelector('[data-act="toggle"]'), toggleLabel: $('toggle-label'),
        like: bar.querySelector('[data-act="like"]'),
    };

    /** The deck playing; the other is `spare()`. */
    let audio = decks[0];
    const spare = () => (decks[0] === audio ? decks[1] : decks[0]);
    /** The play on `audio`, as the server answered it: {play, track, stream}. */
    let now = null;
    let queue = null;
    let crossfade = false;
    /** Answers can cross on a slow link; only the last request's is applied. */
    let asked = 0;
    let volume = readVolume();
    /** Each deck's ReplayGain multiplier. */
    const factors = new Map(decks.map((deck) => [deck, 1]));
    let ctx = null;
    /** deck => its gain node, once wired into WebAudio (for good: an element cannot be unwired). */
    const gains = new Map();
    /** The fade in progress: {out, outPlay, in, timer, wait}. */
    let xf = null;
    let seeking = false;
    /** Our own controls stamp this; a pause without it came from outside the page. */
    let touched = 0;
    const touch = () => { touched = Date.now(); };
    const absolute = (src) => (src ? new URL(src, location.href).href : null);

    // --- Requests -----------------------------------------------------------

    async function post(url, fields = {}) {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-Token': csrf },
            body: new URLSearchParams(fields),
        });

        return answer(response);
    }

    async function answer(response) {
        // A session that ended sends the sign-in page, followed to a 200.
        if (response.redirected && new URL(response.url).pathname === '/login') {
            location.assign('/login');
            throw new Error('signed out');
        }

        if (!response.ok) {
            const error = new Error(`HTTP ${response.status}`);
            error.status = response.status;
            throw error;
        }

        return response.status === 204 ? null : response.json();
    }

    /** A request that changes what plays: the outgoing play goes with it, so its end is counted. */
    async function move(url, fields = {}) {
        const ticket = ++asked;
        const state = await post(url, { ...fields, ...outgoing(now?.play, audio) });

        if (ticket === asked && state) {
            apply(state, true);
        }

        return state;
    }

    /** A change to the queue that leaves the track playing alone. */
    async function edit(url, fields = {}) {
        const state = await post(url, fields);

        if (state) {
            apply(state, false);
        }

        return state;
    }

    function beacon(url, fields) {
        const body = new URLSearchParams({ ...fields, _token: csrf });

        try {
            if (navigator.sendBeacon && navigator.sendBeacon(url, body)) {
                return;
            }

            fetch(url, { method: 'POST', body, keepalive: true, credentials: 'same-origin' }).catch(() => {});
        } catch (_) {
            // Diagnostics and progress must never throw into playback.
        }
    }

    // --- Diagnostics --------------------------------------------------------

    const budget = new LogBudget();

    /**
     * `deck` names the element the line is about. During a fade the
     * outgoing one pauses and ends by design, and reading the state off the
     * other made every fade look like a track dying (Echo), so its lines
     * say "offscreen-el" and are counted apart.
     */
    function plog(event, note = null, deck = audio) {
        const offscreen = deck !== audio;

        if (!budget.allow(offscreen ? `${event}:off` : event, Date.now())) {
            return;
        }

        beacon('/player/log', logFields(event, deck, {
            hash: offscreen ? null : (now?.track?.hash ?? null),
            visible: document.visibilityState === 'visible',
            ctx: ctx ? ctx.state : null,
            ui: Date.now() - touched < 1000,
            note: offscreen ? ['offscreen-el', note].filter(Boolean).join(' ') : note,
            crossfade: xf !== null,
        }));
    }

    /** A listener for the deck playing only: the other is buffering, fading out or idle. */
    const onCurrent = (type, handler) => decks.forEach((deck) => deck.addEventListener(type, (event) => {
        if (deck === audio) {
            handler(event);
        }
    }));

    for (const type of ['pause', 'play', 'playing', 'ended', 'stalled', 'waiting', 'suspend', 'abort', 'emptied', 'error']) {
        decks.forEach((deck) => deck.addEventListener(type, () => {
            // An idle deck being emptied is housekeeping, not news.
            if (deck !== audio && !deck.getAttribute('src')) {
                return;
            }

            plog(type, null, deck);
        }));
    }

    document.addEventListener('visibilitychange', () => plog('visibility'));
    window.addEventListener('pagehide', () => plog('pagehide'));
    document.addEventListener('freeze', () => plog('freeze'));
    document.addEventListener('resume', () => plog('resume'));
    navigator.mediaDevices?.addEventListener?.('devicechange', () => plog('devicechange'));

    // --- Loading a play -----------------------------------------------------

    /**
     * `handoff`: this answer is the one a crossfade asked for, so the
     * outgoing deck keeps playing under the new one.
     */
    function apply(state, autoplay, handoff = false) {
        queue = state.queue ?? null;
        crossfade = state.crossfade === true;

        if (crossfade) {
            decks.forEach(wire);
        }

        if (!state.now) {
            changed();

            return;
        }

        if (now && state.now.play === now.play) {
            now = state.now;
            show();
            changed();

            return;
        }

        const src = absolute(state.now.stream.src);
        const other = spare();
        const buffered = other.getAttribute('src') && other.src === src && !other.error;
        now = state.now;
        advance.reset(null);
        stall.reset();

        if (handoff && xf && gains.has(other)) {
            // The fade: the new track on the other deck, the old one left playing.
            xf.in = other;
            clearTimeout(xf.wait);
            take(other, src, buffered);
        } else {
            endFade();

            if (buffered) {
                plog('preload-adopted', `rs${other.readyState}`, other);
                const old = audio;
                take(other, src, true);
                idle(old);
            } else {
                idle(other);
                take(audio, src, false);
            }
        }

        audio.preload = autoplay ? 'auto' : 'metadata';
        show();
        changed();
        bar.hidden = false;

        if (!autoplay) {
            return;
        }

        // Started here and not on loadedmetadata: a hidden tab can put off
        // loading the source for as long as it stays hidden, and Echo's
        // player made no sound until the phone was picked up. play() starts
        // the load itself.
        playNow();
        const play = now.play;
        setTimeout(() => {
            if (now?.play === play && audio.paused && audio.currentTime === 0) {
                plog('start-stalled', `rs${audio.readyState}`);
            }
        }, 6000);
    }

    /** Makes `deck` the one playing, with this play's source and gain. */
    function take(deck, src, buffered) {
        audio = deck;
        factors.set(deck, gainFactor(now.stream?.gain));

        if (!buffered) {
            deck.src = src;
        }

        // A deck fading in starts silent; the curve brings it up.
        setLevels(deck, xf?.in === deck);
        paintToggle();
        paintTime();
    }

    /** Stops a deck and lets go of its source, so nothing keeps fetching it. */
    function idle(deck) {
        if (deck === audio) {
            return;
        }

        deck.pause();

        if (deck.getAttribute('src')) {
            deck.removeAttribute('src');
            deck.load();
        }

        deck.preload = 'none';
    }

    function playNow() {
        audio.preload = 'auto';
        ctx?.resume().catch(() => {});
        audio.play().catch((error) => {
            plog('autoplay-blocked', error?.name);
            paintToggle();
        });
    }

    function show() {
        const track = now?.track ?? {};
        ui.title.textContent = track.title ?? '';
        ui.title.href = track.hash ? `/track/${track.hash}` : '#';
        ui.artist.textContent = track.artist ?? '';
        ui.artist.href = track.artist_hash ? `/artist/${track.artist_hash}` : '#';
        ui.album.href = track.album_hash ? `/album/${track.album_hash}` : '#';
        ui.cover.hidden = !track.cover;

        if (track.cover) {
            ui.cover.src = track.cover;
        }

        const liked = track.liked === true;
        ui.like.setAttribute('aria-pressed', liked ? 'true' : 'false');
        ui.like.title = liked ? 'Unlike' : 'Like';
        ui.like.querySelector('i').className = `bi ${liked ? 'bi-heart-fill' : 'bi-heart'}`;
        markPlaying();
        session();
    }

    /** The row of the track playing, on whatever page is in view. */
    const PLAYABLE = '[data-track][data-play], [data-track][data-queue="jump"]';

    function markPlaying() {
        const hash = now?.track?.hash;
        document.querySelectorAll('.is-playing[data-track]').forEach((el) => el.classList.remove('is-playing'));

        if (hash) {
            document.querySelectorAll(PLAYABLE).forEach((el) => el.classList.toggle('is-playing', el.dataset.track === hash));
        }
    }

    /** Tells the page the queue or the track changed: the queue page redraws its list. */
    function changed() {
        document.body.dispatchEvent(new CustomEvent('soprano:queue'));
    }

    // --- Volume, ReplayGain and the gain nodes ------------------------------

    function readVolume() {
        const saved = parseFloat(localStorage.getItem('soprano.volume') ?? '1');

        return Number.isFinite(saved) ? Math.min(1, Math.max(0, saved)) : 1;
    }

    /** `silent`: a deck about to fade in holds at the floor until the curve starts. */
    function setLevels(deck, silent = false) {
        const factor = factors.get(deck) ?? 1;
        const level = levels(volume, factor, gains.has(deck));

        if (level.graph) {
            wire(deck);
        }

        const gain = gains.get(deck);
        deck.volume = gain ? volume : level.element;

        if (!gain) {
            return;
        }

        // A deck in a fade belongs to its curves.
        const fading = xf !== null && (xf.out === deck || xf.in === deck);

        if (silent || !fading) {
            gain.gain.cancelScheduledValues(ctx.currentTime);
            gain.gain.setValueAtTime(silent ? FLOOR : level.node, ctx.currentTime);
        }
    }

    /**
     * Routes a deck through WebAudio, for a ReplayGain boost (which the
     * element's volume cannot give) or the crossfade (which needs both
     * decks on gain nodes). Only then: an element routed through a
     * suspended AudioContext plays silent, which phones do on their own.
     */
    function wire(deck) {
        if (gains.has(deck)) {
            return gains.get(deck);
        }

        const Context = window.AudioContext || window.webkitAudioContext;

        if (!Context) {
            return null;
        }

        try {
            if (!ctx) {
                ctx = new Context();
                let last = ctx.state;
                ctx.addEventListener('statechange', () => {
                    if (ctx.state !== last) {
                        last = ctx.state;
                        plog('ctxstate');
                    }
                });
            }

            const source = ctx.createMediaElementSource(deck);
            const gain = ctx.createGain();
            gain.gain.value = levels(volume, factors.get(deck) ?? 1, true).node;
            source.connect(gain);
            gain.connect(ctx.destination);
            gains.set(deck, gain);
            deck.volume = volume;

            return gain;
        } catch (error) {
            console.warn('[player] no WebAudio gain', error);

            return null;
        }
    }

    // A context starts suspended until a gesture, and plays the element
    // silent meanwhile: resume on the first gesture anywhere.
    for (const type of ['click', 'keydown', 'touchstart']) {
        document.addEventListener(type, () => {
            if (ctx?.state === 'suspended') {
                ctx.resume().catch(() => {});
            }
        }, { capture: true, passive: true });
    }

    ui.volume.value = String(Math.round(volume * 100));
    ui.volume.addEventListener('input', () => {
        volume = Number(ui.volume.value) / 100;
        localStorage.setItem('soprano.volume', String(volume));
        decks.forEach((deck) => setLevels(deck));
    });

    // --- Buffering the next track, and the crossfade ------------------------

    function bufferNext() {
        const other = spare();

        // Mid-fade both decks are taken.
        if (xf) {
            return;
        }

        const url = preloadDue({
            duration: audio.duration,
            currentTime: audio.currentTime,
            next: absolute(queue?.next?.src),
            current: audio.src,
            loaded: other.getAttribute('src') ? other.src : null,
        });

        if (url) {
            other.preload = 'auto';
            other.src = url;
            other.load();
        }
    }

    function maybeFade() {
        const due = crossfadeDue({
            enabled: crossfade,
            wired: gains.has(decks[0]) && gains.has(decks[1]),
            running: ctx?.state === 'running',
            hasNext: queue?.next != null,
            fading: xf !== null,
            paused: audio.paused,
            duration: audio.duration,
            currentTime: audio.currentTime,
        });

        if (!due || !now) {
            return;
        }

        const remaining = audio.duration - audio.currentTime;
        xf = { out: audio, outPlay: now.play, in: null, timer: null, wait: null };
        // The early move to the next track: the same request the end would
        // send, so the server counts this play as finished and a later
        // retry gets the same answer.
        advance.request(now.play, 'crossfade');
        // If the next track never arrives, the fade is called off with a
        // second of this one left, and its own end moves on the ordinary way.
        const fade = xf;
        fade.wait = setTimeout(() => {
            if (xf === fade && fade.in === null) {
                plog('crossfade-stalled', null, fade.out);
                xf = null;
            }
        }, handoffWait(remaining));
    }

    /** Runs the curves once the incoming deck is actually playing. */
    function ramp() {
        if (!xf || !xf.in || xf.timer || audio !== xf.in) {
            return;
        }

        const out = xf.out;
        const remaining = Number.isFinite(out.duration) ? out.duration - out.currentTime : undefined;
        const length = fadeLength(remaining);
        const t0 = ctx.currentTime;
        schedule(gains.get(xf.in).gain, fadeCurve(levels(volume, factors.get(xf.in) ?? 1, true).node, true), t0, length);
        schedule(gains.get(out).gain, fadeCurve(gains.get(out).gain.value, false), t0, length);
        const fade = xf;
        fade.timer = setTimeout(() => {
            if (xf === fade) {
                endFade();
            }
        }, Math.ceil(length * 1000) + 100);
    }

    // Straight segments rather than setValueCurveAtTime: a value curve still
    // running makes the cancel-and-set that ends a fade early throw, and the
    // incoming track would be stranded at whatever level the curve had got to.
    function schedule(param, points, t0, length) {
        param.cancelScheduledValues(t0);
        param.setValueAtTime(points[0][1], t0);

        for (const [x, value] of points.slice(1)) {
            param.linearRampToValueAtTime(value, t0 + length * x);
        }
    }

    /** Ends a fade, early or on time: the outgoing deck stops, the incoming one sits at its level. */
    function endFade() {
        const fade = xf;

        if (!fade) {
            return;
        }

        xf = null;
        clearTimeout(fade.timer);
        clearTimeout(fade.wait);

        if (fade.out !== audio) {
            idle(fade.out);
        }

        decks.forEach((deck) => setLevels(deck));
    }

    decks.forEach((deck) => deck.addEventListener('ended', () => {
        if (xf && deck === xf.out && deck !== audio) {
            endFade();
        }
    }));
    decks.forEach((deck) => deck.addEventListener('playing', () => {
        if (xf && deck === xf.in) {
            ramp();
        }
    }));
    // The tail of a fade keeps sounding on the other deck: a pause means both.
    onCurrent('pause', () => {
        if (xf && xf.in === audio) {
            endFade();
        }
    });

    onCurrent('timeupdate', () => {
        bufferNext();
        maybeFade();
    });

    // --- Controls -----------------------------------------------------------

    function toggle() {
        touch();

        if (!now) {
            return;
        }

        if (audio.paused) {
            playNow();
        } else {
            audio.pause();
        }
    }

    function next() {
        touch();

        return move('/player/next').catch((error) => plog('error', `next ${error.message}`));
    }

    function previous() {
        touch();

        if (previousAction(audio.currentTime) === 'restart') {
            audio.currentTime = 0;

            return Promise.resolve();
        }

        return move('/player/prev').catch((error) => plog('error', `prev ${error.message}`));
    }

    async function like() {
        const hash = now?.track?.hash;

        if (!hash) {
            return;
        }

        const answer = await post(`/track/${hash}/like`);

        if (now?.track?.hash === hash && answer) {
            now.track.liked = answer.liked === true;
            show();
        }
    }

    const actions = { toggle, next, prev: previous, like };
    bar.addEventListener('click', (event) => {
        const button = event.target.closest('[data-act]');

        if (button && actions[button.dataset.act]) {
            actions[button.dataset.act]();
        }
    });

    // Every play button on every page: the page is swapped under us, so the
    // listener sits on the document.
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-play]');

        if (!button || !button.dataset.play) {
            return;
        }

        event.preventDefault();
        touch();
        // A gesture is what lets a context out of suspension; spend it now.
        ctx?.resume().catch(() => {});
        move(button.dataset.play, { index: button.dataset.index ?? '0' }).catch((error) => {
            // A list the session no longer holds: the page is stale.
            if (error.status === 404) {
                location.reload();
            }
        });
    });

    // The queue: the queue page's buttons, and "Play next" / "Add to queue"
    // on every track row.
    const queueActions = {
        jump: (button) => move('/player/jump', { index: button.dataset.index }),
        remove: (button) => edit('/player/queue/remove', { track: button.dataset.track }),
        shuffle: () => edit('/player/shuffle'),
        repeat: () => edit('/player/repeat'),
        clear: () => edit('/player/queue/clear'),
        add: async (button) => {
            const state = await post('/player/queue/add', { track: button.dataset.track, next: button.dataset.next ?? '0' });

            if (!state) {
                return;
            }

            if (!state.now || !now) {
                // Nothing was playing: what was added is the queue, so play it.
                await move('/player/jump', { index: String(state.queue?.position ?? 0) });
            } else if (now && audio.ended && state.queue?.next) {
                // Sitting at the end of the queue: carry on into what was added.
                apply(state, false);
                advance.request(now.play, 'added', true);
            } else {
                apply(state, false);
            }

            done(button);
        },
    };

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-queue]');

        if (!button || !queueActions[button.dataset.queue]) {
            return;
        }

        event.preventDefault();
        touch();
        ctx?.resume().catch(() => {});
        button.disabled = true;
        Promise.resolve(queueActions[button.dataset.queue](button))
            .catch((error) => plog('error', `queue ${button.dataset.queue} ${error.message}`))
            .finally(() => { button.disabled = false; });
    });

    /** A moment's tick on the button that was pressed: the queue is not on screen to show it. */
    function done(button) {
        const icon = button.querySelector('i');

        if (!icon) {
            return;
        }

        const was = icon.className;
        icon.className = 'bi bi-check-lg';
        setTimeout(() => { icon.className = was; }, 1500);
    }

    document.addEventListener('htmx:after:swap', markPlaying);

    ui.seek.addEventListener('input', () => {
        seeking = true;
        ui.elapsed.textContent = formatTime((Number(ui.seek.value) / 1000) * (audio.duration || 0));
    });
    ui.seek.addEventListener('change', () => {
        seeking = false;
        touch();

        if (Number.isFinite(audio.duration)) {
            audio.currentTime = (Number(ui.seek.value) / 1000) * audio.duration;
        }
    });

    function paintToggle() {
        const playing = !audio.paused;
        ui.toggle.querySelector('i').className = `bi ${playing ? 'bi-pause-circle-fill' : 'bi-play-circle-fill'}`;
        ui.toggle.title = playing ? 'Pause' : 'Play';
        ui.toggleLabel.textContent = playing ? 'Pause' : 'Play';
        bar.classList.toggle('is-playing', playing);

        if ('mediaSession' in navigator) {
            navigator.mediaSession.playbackState = playing ? 'playing' : 'paused';
        }
    }

    function paintTime() {
        const duration = Number.isFinite(audio.duration) ? audio.duration : 0;
        ui.length.textContent = formatTime(duration);

        if (!seeking) {
            ui.elapsed.textContent = formatTime(audio.currentTime);
            ui.seek.value = duration > 0 ? String(Math.round((audio.currentTime / duration) * 1000)) : '0';
        }
    }

    onCurrent('play', paintToggle);
    onCurrent('pause', paintToggle);
    onCurrent('timeupdate', paintTime);
    onCurrent('durationchange', paintTime);

    // --- Lock screen, car, headset ------------------------------------------

    function session() {
        if (!('mediaSession' in navigator) || !now) {
            return;
        }

        const track = now.track ?? {};
        navigator.mediaSession.metadata = new MediaMetadata({
            title: track.title ?? '',
            artist: track.artist ?? '',
            album: track.album ?? '',
            artwork: track.cover ? [{ src: new URL(track.cover, location.href).href }] : [],
        });
    }

    function position() {
        if (!('mediaSession' in navigator) || !Number.isFinite(audio.duration) || audio.duration <= 0) {
            return;
        }

        try {
            navigator.mediaSession.setPositionState({
                duration: audio.duration,
                playbackRate: audio.playbackRate,
                position: Math.min(audio.currentTime, audio.duration),
            });
        } catch (_) {
            // Some browsers refuse a position while the duration settles.
        }
    }

    if ('mediaSession' in navigator) {
        const handlers = {
            play: () => { touch(); if (now) { playNow(); } },
            pause: () => { touch(); audio.pause(); },
            nexttrack: next,
            previoustrack: previous,
            seekto: (details) => { touch(); audio.currentTime = details.seekTime; position(); },
        };

        for (const [name, handler] of Object.entries(handlers)) {
            try {
                navigator.mediaSession.setActionHandler(name, handler);
            } catch (_) {
                // An action this browser does not offer.
            }
        }
    }

    for (const type of ['loadedmetadata', 'playing', 'seeked', 'ratechange']) {
        onCurrent(type, position);
    }

    // --- Counting the play --------------------------------------------------

    /** How far this play got; the server works out a skip from it. */
    function report(useBeacon, ended = false) {
        const fields = outgoing(now?.play, audio);

        if (!fields.from || audio.currentTime <= 0) {
            return;
        }

        const url = `/player/plays/${fields.from}/progress`;
        const body = { position: fields.position, ...(fields.duration ? { duration: fields.duration } : {}), ...(ended ? { ended: '1' } : {}) };

        if (useBeacon) {
            beacon(url, body);
        } else {
            post(url, body).catch(() => {});
        }
    }

    onCurrent('pause', () => {
        if (!audio.ended) {
            report(false);
        }
    });
    window.addEventListener('pagehide', () => report(true));
    setInterval(() => {
        if (!audio.paused) {
            report(false);
        }
    }, 30_000);

    // --- Moving on at the end of a track ------------------------------------

    /** Sitting on a finished play the queue never left: an advance that went missing. */
    function stuck(play) {
        return play !== null && now?.play === play && audio.ended === true && !audio.error && queue?.next != null;
    }

    const advance = new Advance({
        send: (play) => {
            const ticket = ++asked;
            const deck = audio;

            return post('/player/next', { auto: '1', ...outgoing(play, deck) }).then((state) => {
                if (ticket === asked && state) {
                    apply(state, true, xf !== null && xf.outPlay === play);
                }
            });
        },
        timers: { set: (fn, ms) => setTimeout(fn, ms), clear: (id) => clearTimeout(id) },
        stuck,
        log: plog,
    });

    onCurrent('ended', () => {
        if (queue?.next != null && now) {
            advance.request(now.play, 'ended');
        } else {
            // The end of the queue: nothing to move to, so the end is told here.
            report(false, true);
        }
    });

    // A page the phone froze can come back without a visibility change
    // (Echo: 27 silent minutes), so every way back asks.
    const recover = (reason) => now && advance.recover(now.play, reason);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            recover('visible');
        }
    });
    document.addEventListener('resume', () => recover('resume'));
    window.addEventListener('pageshow', () => recover('pageshow'));
    window.addEventListener('focus', () => recover('focus'));

    // --- Stalls -------------------------------------------------------------

    // A request that died on a weak link without an error: the element waits
    // on it for ever. Load it again from where it was.
    const stall = {
        timer: null,
        tries: 0,
        at: 0,
        resumeAt: 0,
        deck: null,
        reset() {
            clearTimeout(this.timer);
            this.timer = null;
            this.tries = 0;
            this.resumeAt = 0;
        },
        arm() {
            if (this.timer || audio.paused) {
                return;
            }

            this.deck = audio;
            this.at = audio.currentTime;
            this.timer = setTimeout(() => this.check(), STALL_MS);
        },
        check() {
            this.timer = null;

            if (this.deck !== audio || xf) {
                return;
            }

            const verdict = stallVerdict({
                paused: audio.paused,
                error: audio.error,
                readyState: audio.readyState,
                currentTime: audio.currentTime,
                armedAt: this.at,
                tries: this.tries,
            });

            if (verdict !== 'retry') {
                return;
            }

            this.tries++;
            plog('load-retry', `try${this.tries} rs${audio.readyState}`);

            if (audio.currentTime > 0) {
                this.resumeAt = audio.currentTime;
            }

            audio.load();
            playNow();
            this.arm();
        },
    };

    onCurrent('waiting', () => stall.arm());
    onCurrent('stalled', () => stall.arm());
    onCurrent('playing', () => {
        clearTimeout(stall.timer);
        stall.timer = null;
        stall.tries = 0;
    });
    onCurrent('loadedmetadata', () => {
        if (stall.resumeAt > 0 && stall.resumeAt < audio.duration) {
            audio.currentTime = stall.resumeAt;
        }

        stall.resumeAt = 0;
    });

    // The watchdog: no event fires for a playhead that stopped moving while
    // the element says it plays, nor for an advance that never happened.
    let lastPosition = null;
    let lastDeck = null;
    setInterval(() => {
        if (audio.paused) {
            lastPosition = null;

            if (now) {
                advance.recover(now.play, 'stuck');
            }

            return;
        }

        if (lastDeck === audio && lastPosition !== null && Math.abs(audio.currentTime - lastPosition) < 0.05) {
            plog('stall-detected');
        }

        lastDeck = audio;
        lastPosition = audio.currentTime;
    }, 5000);

    // --- On load ------------------------------------------------------------

    // What was playing before this page load, ready on the bar but not
    // started: a reload must not start music by itself.
    fetch('/player', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(answer)
        .then((state) => {
            if (state && asked === 0) {
                apply(state, false);
            }
        })
        .catch(() => {});

    window.SopranoPlayer = { plog, state: () => ({ now, queue, crossfade, fading: xf !== null, deck: decks.indexOf(audio) }) };
}
