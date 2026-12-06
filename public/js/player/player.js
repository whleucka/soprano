/* The music player: one <audio> for the life of the page, outside the part
   htmx swaps (views/layouts/app.php), driven by the JSON the /player routes
   answer. Echo rebuilt the player with every track and hung its state on
   window to survive; here nothing is rebuilt, so the state is this module's.

   What it must never do is stop by itself. Echo's player did, on phones,
   in ways no console showed, and the guards below (Advance, the stall
   retry, the watchdog, the diagnostics log) each answer one of those. The
   decisions are in logic.js, where node tests them. */

import {
    Advance, LogBudget, STALL_MS, formatTime, gainFactor, levels, logFields,
    outgoing, previousAction, stallVerdict,
} from './logic.js';

const bar = document.getElementById('player');
const audio = document.getElementById('audio');

if (bar && audio) {
    start(bar, audio);
}

function start(bar, audio) {
    const csrf = bar.dataset.csrf || '';
    const $ = (name) => bar.querySelector(`[data-p="${name}"]`);
    const ui = {
        cover: $('cover'), album: $('album'), title: $('title'), artist: $('artist'),
        elapsed: $('elapsed'), length: $('length'), seek: $('seek'), volume: $('volume'),
        toggle: bar.querySelector('[data-act="toggle"]'), toggleLabel: $('toggle-label'),
        like: bar.querySelector('[data-act="like"]'),
    };

    /** The play on the element, as the server answered it: {play, track, stream}. */
    let now = null;
    let queue = null;
    /** Answers can cross on a slow link; only the last request's is applied. */
    let asked = 0;
    let volume = readVolume();
    let factor = 1;
    let graph = null;
    let seeking = false;
    /** Our own controls stamp this; a pause without it came from outside the page. */
    let touched = 0;
    const touch = () => { touched = Date.now(); };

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

    function plog(event, note = null) {
        if (!budget.allow(event, Date.now())) {
            return;
        }

        beacon('/player/log', logFields(event, audio, {
            hash: now?.track?.hash ?? null,
            visible: document.visibilityState === 'visible',
            ctx: graph ? graph.ctx.state : null,
            ui: Date.now() - touched < 1000,
            note,
        }));
    }

    for (const type of ['pause', 'play', 'playing', 'ended', 'stalled', 'waiting', 'suspend', 'abort', 'emptied', 'error']) {
        audio.addEventListener(type, () => plog(type));
    }

    document.addEventListener('visibilitychange', () => plog('visibility'));
    window.addEventListener('pagehide', () => plog('pagehide'));
    document.addEventListener('freeze', () => plog('freeze'));
    document.addEventListener('resume', () => plog('resume'));
    navigator.mediaDevices?.addEventListener?.('devicechange', () => plog('devicechange'));

    // --- Loading a play -----------------------------------------------------

    function apply(state, autoplay) {
        queue = state.queue ?? null;

        if (!state.now) {
            return;
        }

        if (now && state.now.play === now.play) {
            now = state.now;
            show();

            return;
        }

        now = state.now;
        advance.reset(null);
        stall.reset();
        factor = gainFactor(now.stream?.gain);
        applyLevels();
        // A track restored on page load is shown, not fetched: only its
        // length, until someone presses play.
        audio.preload = autoplay ? 'auto' : 'metadata';
        audio.src = now.stream.src;
        show();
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

    function playNow() {
        audio.preload = 'auto';
        graph?.ctx.resume().catch(() => {});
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
        document.querySelectorAll('[data-track].is-playing').forEach((el) => el.classList.remove('is-playing'));
        markPlaying();
        session();
    }

    /** The row of the track playing, on whatever page is in view. */
    function markPlaying() {
        const hash = now?.track?.hash;

        if (hash) {
            document.querySelectorAll(`[data-track="${CSS.escape(hash)}"]`).forEach((el) => el.classList.add('is-playing'));
        }
    }

    // --- Volume and ReplayGain ----------------------------------------------

    function readVolume() {
        const saved = parseFloat(localStorage.getItem('soprano.volume') ?? '1');

        return Number.isFinite(saved) ? Math.min(1, Math.max(0, saved)) : 1;
    }

    function applyLevels() {
        const level = levels(volume, factor, graph !== null);

        if (level.graph && graph === null) {
            graph = wire();
        }

        audio.volume = graph === null ? level.element : volume;

        if (graph) {
            graph.gain.gain.value = level.node;
        }
    }

    function wire() {
        const Context = window.AudioContext || window.webkitAudioContext;

        if (!Context) {
            return null;
        }

        try {
            const ctx = new Context();
            const source = ctx.createMediaElementSource(audio);
            const gain = ctx.createGain();
            source.connect(gain);
            gain.connect(ctx.destination);
            let last = ctx.state;
            ctx.addEventListener('statechange', () => {
                if (ctx.state !== last) {
                    last = ctx.state;
                    plog('ctxstate');
                }
            });

            return { ctx, gain };
        } catch (error) {
            console.warn('[player] no WebAudio gain', error);

            return null;
        }
    }

    // A context starts suspended until a gesture, and plays the element
    // silent meanwhile: resume on the first gesture anywhere.
    for (const type of ['click', 'keydown', 'touchstart']) {
        document.addEventListener(type, () => {
            if (graph?.ctx.state === 'suspended') {
                graph.ctx.resume().catch(() => {});
            }
        }, { capture: true, passive: true });
    }

    ui.volume.value = String(Math.round(volume * 100));
    ui.volume.addEventListener('input', () => {
        volume = Number(ui.volume.value) / 100;
        localStorage.setItem('soprano.volume', String(volume));
        applyLevels();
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
        graph?.ctx.resume().catch(() => {});
        move(button.dataset.play, { index: button.dataset.index ?? '0' }).catch((error) => {
            // A list the session no longer holds: the page is stale.
            if (error.status === 404) {
                location.reload();
            }
        });
    });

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

    audio.addEventListener('play', paintToggle);
    audio.addEventListener('pause', paintToggle);
    audio.addEventListener('timeupdate', paintTime);
    audio.addEventListener('durationchange', paintTime);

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
        audio.addEventListener(type, position);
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

    audio.addEventListener('pause', () => {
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

            return post('/player/next', { auto: '1', ...outgoing(play, audio) }).then((state) => {
                if (ticket === asked && state) {
                    apply(state, true);
                }
            });
        },
        timers: { set: (fn, ms) => setTimeout(fn, ms), clear: (id) => clearTimeout(id) },
        stuck,
        log: plog,
    });

    audio.addEventListener('ended', () => {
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

            this.at = audio.currentTime;
            this.timer = setTimeout(() => this.check(), STALL_MS);
        },
        check() {
            this.timer = null;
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

    audio.addEventListener('waiting', () => stall.arm());
    audio.addEventListener('stalled', () => stall.arm());
    audio.addEventListener('playing', () => {
        clearTimeout(stall.timer);
        stall.timer = null;
        stall.tries = 0;
    });
    audio.addEventListener('loadedmetadata', () => {
        if (stall.resumeAt > 0 && stall.resumeAt < audio.duration) {
            audio.currentTime = stall.resumeAt;
        }

        stall.resumeAt = 0;
    });

    // The watchdog: no event fires for a playhead that stopped moving while
    // the element says it plays, nor for an advance that never happened.
    let lastPosition = null;
    setInterval(() => {
        if (audio.paused) {
            lastPosition = null;

            if (now) {
                advance.recover(now.play, 'stuck');
            }

            return;
        }

        if (lastPosition !== null && Math.abs(audio.currentTime - lastPosition) < 0.05) {
            plog('stall-detected');
        }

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

    window.SopranoPlayer = { plog, state: () => ({ now, queue }) };
}
