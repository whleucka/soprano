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
    Advance, FLOOR, LogBudget, LogQueue, STALL_MS, crossfadeDue, fadeCurve, fadeLength, formatTime, gainFactor,
    handoffWait, levels, logFields, outgoing, preloadDue, previousAction, shortcutFor, stallVerdict, staleToken,
} from './logic.js';

const bar = document.getElementById('player');
const decks = bar ? [...bar.querySelectorAll('audio[data-deck]')] : [];
const remote = bar?.querySelector('audio[data-remote]');

if (bar && decks.length === 2 && remote) {
    start(bar, decks, remote);
}

function start(bar, decks, remote) {
    const csrf = bar.dataset.csrf || '';
    const $ = (name) => bar.querySelector(`[data-p="${name}"]`);
    const ui = {
        cover: $('cover'), album: $('album'), title: $('title'), artist: $('artist'),
        elapsed: $('elapsed'), length: $('length'), seek: $('seek'), volume: $('volume'),
        toggle: bar.querySelector('[data-act="toggle"]'), toggleLabel: $('toggle-label'),
        like: bar.querySelector('[data-act="like"]'),
        shuffle: bar.querySelector('[data-act="shuffle"]'),
        repeat: bar.querySelector('[data-act="repeat"]'), repeatLabel: $('repeat-label'),
    };

    /** A slider's filled part, which the stylesheet draws from --fill. */
    const fill = (range) => range?.style.setProperty('--fill', `${(Number(range.value) - Number(range.min)) / ((Number(range.max) - Number(range.min)) || 1) * 100}%`);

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
    /** hls.js on the remote element, for a station in a browser without native HLS. */
    let hls = null;
    /** Where a podcast episode picks up (seconds), once its length is known. */
    let resumeAt = 0;
    /** Reconnects to a station since it last played. */
    let reconnects = 0;
    /** The browser's own HLS refused a station: hls.js from then on. */
    let nativeFailed = false;
    const elements = [...decks, remote];
    const kind = () => now?.type ?? 'track';
    const isTrack = () => kind() === 'track';
    /** What names the thing playing: a play id, a station, an episode. */
    const keyOf = (n) => (n ? n.play ?? (n.type === 'radio' ? `radio:${n.station?.hash}` : `podcast:${n.episode?.id}`) : null);
    /** The hash its rows carry (data-track), and its diagnostics name. */
    const hashOf = (n) => n?.track?.hash ?? n?.station?.hash ?? n?.episode?.id ?? null;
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
        // A remembered browser was signed straight back in, on a new session
        // this page's token is not for, and was sent on past the sign-in
        // page: the page loaded again has the token, and plays.
        if (response.redirected) {
            if (new URL(response.url).pathname === '/login') {
                location.assign('/login');
            } else {
                location.reload();
            }

            throw new Error('signed out');
        }

        // Signed back in by remember-me on a request this page did not draw
        // in full: the token here is the ended session's, every post is
        // refused as forged, and play does nothing. Hydra's
        // RememberMeMiddleware reloads a page an htmx request revived; this
        // catches what it cannot. The page loaded again carries the
        // session's own.
        if (response.status === 403 && staleToken(csrf, await sessionToken())) {
            location.reload();

            throw new Error('stale page');
        }

        if (!response.ok) {
            const error = new Error(`HTTP ${response.status}`);
            error.status = response.status;
            throw error;
        }

        return response.status === 204 ? null : response.json();
    }

    /** The session's CSRF token as the server has it now; null when it cannot say. */
    async function sessionToken() {
        try {
            const response = await fetch('/login/token', {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
            });

            return response.ok ? (await response.json()).token ?? null : null;
        } catch (_) {
            return null;
        }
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
    const logs = new LogQueue();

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

        const full = logs.push(logFields(event, deck, {
            type: kind(),
            hash: offscreen ? null : hashOf(now),
            visible: document.visibilityState === 'visible',
            ctx: ctx ? ctx.state : null,
            ui: Date.now() - touched < 1000,
            note: offscreen ? ['offscreen-el', note].filter(Boolean).join(' ') : note,
            crossfade: xf !== null,
        }), Date.now());

        // A page on its way out may not get another chance.
        if (full || event === 'pagehide' || (event === 'visibility' && document.visibilityState === 'hidden')) {
            sendLogs();
        }
    }

    function sendLogs() {
        if (logs.size > 0) {
            beacon('/player/log', { batch: JSON.stringify(logs.drain(Date.now())) });
        }
    }

    setInterval(sendLogs, LogQueue.FLUSH_MS);

    /** A listener for the deck playing only: the other is buffering, fading out or idle. */
    const onCurrent = (type, handler) => elements.forEach((deck) => deck.addEventListener(type, (event) => {
        if (deck === audio) {
            handler(event);
        }
    }));

    for (const type of ['pause', 'play', 'playing', 'ended', 'stalled', 'waiting', 'suspend', 'abort', 'emptied', 'error']) {
        elements.forEach((deck) => deck.addEventListener(type, () => {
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

        if (now && keyOf(state.now) === keyOf(now)) {
            now = state.now;
            show();
            changed();

            // A station or an episode pressed again while paused. (Not a
            // track: an answer naming the same play is a retry's.)
            if (autoplay && !isTrack() && audio.paused) {
                playNow();
            }

            return;
        }

        if (state.now.type === 'radio' || state.now.type === 'podcast') {
            applyRemote(state.now, autoplay);

            return;
        }

        if (audio === remote) {
            releaseRemote();
            audio = decks[0];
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

        // A new play: home's Recently played asks for itself again. Not on
        // a page load, which restores the play it already shows.
        if (autoplay) {
            document.body.dispatchEvent(new CustomEvent('soprano:played'));
        }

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
        if (deck !== audio) {
            release(deck);
        }
    }

    function release(deck) {
        deck.pause();

        if (deck.getAttribute('src')) {
            deck.removeAttribute('src');
            deck.load();
        }

        deck.preload = 'none';
    }

    // --- Radio and podcasts -------------------------------------------------

    /** A station or an episode: the music decks stop, the remote element takes over. */
    function applyRemote(next, autoplay) {
        endFade();
        now = next;
        advance.reset(null);
        stall.reset();
        reconnects = 0;
        decks.forEach(release);
        releaseRemote();
        audio = remote;
        remote.volume = volume;
        resumeAt = now.type === 'podcast' ? Math.max(0, Number(now.stream?.resume_ms) || 0) / 1000 : 0;
        show();
        changed();
        bar.hidden = false;
        paintToggle();
        paintTime();

        // Restored on page load: shown, not fetched. A live stream would
        // only buffer audio nobody hears.
        if (autoplay) {
            playNow();
        }
    }

    const remoteLoaded = () => hls !== null || remote.getAttribute('src') !== null;

    /** Points the remote element at the stream; through hls.js where the browser has no HLS of its own. */
    async function loadRemote() {
        const stream = now?.stream;
        const key = keyOf(now);

        if (!stream?.src) {
            return;
        }

        remote.preload = 'auto';
        const native = remote.canPlayType('application/vnd.apple.mpegurl') !== '';

        // Apple's own HLS is the one to use on an iPhone, where it keeps
        // playing with the screen off. Elsewhere a browser's "maybe" is not
        // to be trusted: Chromium says it and then fails the stream (error 4),
        // so hls.js plays it wherever there is MediaSource.
        if (!stream.hls || (native && !nativeFailed && /Apple/.test(navigator.vendor ?? ''))) {
            remote.src = stream.src;

            return;
        }

        const { default: Hls } = await import('../vendor/hls.light.min.js');

        if (keyOf(now) !== key) {
            return;
        }

        if (!Hls.isSupported()) {
            remote.src = stream.src;

            return;
        }

        // No worker: it would need worker-src blob: in the CSP, and one
        // station's segments are not worth a thread. No metadata cues: their
        // <track> loads from a data: URL the CSP refuses, and nothing shows
        // a station's song titles yet.
        const player = new Hls({ enableWorker: false, enableID3MetadataCues: false, enableEmsgMetadataCues: false });
        hls = player;
        player.on(Hls.Events.ERROR, (_event, data) => {
            if (!data.fatal || hls !== player) {
                return;
            }

            plog('error', `hls ${data.type} ${data.details}`);

            if (data.type === Hls.ErrorTypes.MEDIA_ERROR) {
                player.recoverMediaError();
            } else {
                reconnect('hls');
            }
        });
        await new Promise((resolve) => {
            player.on(Hls.Events.MANIFEST_PARSED, resolve);
            player.on(Hls.Events.ERROR, (_event, data) => { if (data.fatal) { resolve(); } });
            player.loadSource(stream.src);
            player.attachMedia(remote);
        });
    }

    function releaseRemote() {
        if (hls) {
            hls.destroy();
            hls = null;
        }

        release(remote);
    }

    /**
     * A live stream that dropped: a station should never end, so an end, a
     * fatal stream error or a stall means connect again, a few times, a
     * little later each time.
     */
    function reconnect(reason) {
        if (kind() !== 'radio' || reconnects >= 5) {
            return;
        }

        reconnects++;
        const key = keyOf(now);
        plog('load-retry', `radio ${reason} try${reconnects}`);
        setTimeout(() => {
            if (keyOf(now) === key && audio === remote) {
                releaseRemote();
                playNow();
            }
        }, 1000 * 2 ** reconnects);
    }

    /** Where the listener is in the episode, so it can be picked up later (Continue listening). */
    function podcastReport(useBeacon) {
        if (kind() !== 'podcast' || audio !== remote || !(remote.currentTime > 0)) {
            return;
        }

        const body = { episode: now.episode.id, position: String(Math.round(remote.currentTime * 1000)) };

        if (Number.isFinite(remote.duration) && remote.duration > 0) {
            body.duration = String(Math.round(remote.duration * 1000));
        }

        if (useBeacon) {
            beacon('/player/podcast/progress', body);
        } else {
            post('/player/podcast/progress', body).catch(() => {});
        }
    }

    onCurrent('loadedmetadata', () => {
        if (audio === remote && resumeAt > 0 && resumeAt < remote.duration) {
            remote.currentTime = resumeAt;
        }

        resumeAt = 0;
    });
    onCurrent('playing', () => {
        if (audio === remote) {
            reconnects = 0;
        }
    });
    onCurrent('error', () => {
        if (audio !== remote || kind() !== 'radio') {
            return;
        }

        // A stream the browser cannot decode by itself: hls.js can.
        if (remote.error?.code === 4 && hls === null && !nativeFailed) {
            nativeFailed = true;
            releaseRemote();
            playNow();

            return;
        }

        reconnect('error');
    });
    onCurrent('pause', () => podcastReport(false));
    window.addEventListener('pagehide', () => podcastReport(true));
    setInterval(() => {
        if (!audio.paused) {
            podcastReport(false);
        }
    }, 15_000);

    function playNow() {
        if (audio === remote && !remoteLoaded()) {
            const key = keyOf(now);
            loadRemote()
                .then(() => {
                    if (keyOf(now) === key && audio === remote) {
                        startPlay();
                    }
                })
                .catch((error) => plog('error', `remote ${error?.message}`));

            return;
        }

        startPlay();
    }

    function startPlay() {
        audio.preload = 'auto';
        ctx?.resume().catch(() => {});
        audio.play().catch((error) => {
            plog('autoplay-blocked', error?.name);
            paintToggle();
        });
    }

    /** What the bar and the lock screen show, whatever is playing. */
    function card() {
        if (now?.type === 'radio') {
            const station = now.station ?? {};

            return { title: station.name, titleHref: `/radio#station-${station.hash}`, artist: station.location, artistHref: '/radio', albumHref: '/radio', album: 'Radio', cover: station.cover };
        }

        if (now?.type === 'podcast') {
            const episode = now.episode ?? {};
            const showHref = episode.show_hash ? `/podcasts/${episode.show_hash}` : '/podcasts';

            return { title: episode.title, titleHref: showHref, artist: episode.show, artistHref: showHref, albumHref: showHref, album: episode.show, cover: episode.cover };
        }

        const track = now?.track ?? {};

        // Never '#': htmx boosts a link when the page loads and passes over
        // one that starts with '#', and a link it passed over reloads the
        // page, which stops the music. The layout starts them at /queue too.
        return {
            title: track.title,
            titleHref: track.hash ? `/track/${track.hash}` : '/queue',
            artist: track.artist,
            artistHref: track.artist_hash ? `/artist/${track.artist_hash}` : '/queue',
            albumHref: track.album_hash ? `/album/${track.album_hash}` : '/queue',
            album: track.album,
            cover: track.cover,
        };
    }

    function show() {
        const shown = card();
        const track = now?.track ?? {};
        ui.title.textContent = shown.title ?? '';
        ui.title.href = shown.titleHref;
        ui.artist.textContent = shown.artist ?? '';
        ui.artist.href = shown.artistHref;
        ui.album.href = shown.albumHref;
        ui.cover.hidden = !shown.cover;

        if (shown.cover) {
            ui.cover.src = shown.cover;
        }

        // A station is live: no seeking, no length. Neither it nor an
        // episode has a queue around it, or a heart here.
        bar.classList.toggle('is-live', kind() === 'radio');
        ui.like.hidden = !isTrack();
        bar.querySelectorAll('[data-act="prev"], [data-act="next"]').forEach((button) => { button.disabled = !isTrack(); });

        const liked = track.liked === true;
        ui.like.setAttribute('aria-pressed', liked ? 'true' : 'false');
        ui.like.title = `${liked ? 'Unlike' : 'Like'} (L)`;
        ui.like.querySelector('i').className = `bi ${liked ? 'bi-heart-fill' : 'bi-heart'}`;
        markPlaying();
        paintModes();
        session();
    }

    /** The row of the track playing, on whatever page is in view. */
    const PLAYABLE = '[data-track][data-play], [data-track][data-queue="jump"]';

    function markPlaying() {
        const hash = hashOf(now);
        document.querySelectorAll('.is-playing[data-track]').forEach((el) => el.classList.remove('is-playing'));

        if (hash) {
            document.querySelectorAll(PLAYABLE).forEach((el) => el.classList.toggle('is-playing', el.dataset.track === hash));
        }
    }

    /** Tells the page the queue or the track changed: the queue page redraws its list. */
    function changed() {
        paintModes();
        drawNowQueue();
        document.body.dispatchEvent(new CustomEvent('soprano:queue'));
    }

    /** Shuffle and repeat on the bar, lit when on; only a track has them. */
    const REPEAT_TITLES = { off: 'Repeat off', all: 'Repeat all', one: 'Repeat one' };
    function paintModes() {
        const shuffle = queue?.shuffle === true;
        const repeat = queue?.repeat ?? 'off';

        if (ui.shuffle) {
            ui.shuffle.setAttribute('aria-pressed', shuffle ? 'true' : 'false');
            ui.shuffle.disabled = !isTrack();
        }

        if (ui.repeat) {
            ui.repeat.setAttribute('aria-pressed', repeat === 'off' ? 'false' : 'true');
            ui.repeat.title = `${REPEAT_TITLES[repeat] ?? REPEAT_TITLES.off} (R)`;
            ui.repeat.querySelector('i').className = `bi ${repeat === 'one' ? 'bi-repeat-1' : 'bi-repeat'}`;
            ui.repeat.disabled = !isTrack();

            if (ui.repeatLabel) {
                ui.repeatLabel.textContent = ui.repeat.title;
            }
        }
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
    fill(ui.volume);
    ui.volume.addEventListener('input', () => {
        fill(ui.volume);
        volume = Number(ui.volume.value) / 100;
        localStorage.setItem('soprano.volume', String(volume));
        decks.forEach((deck) => setLevels(deck));
        remote.volume = volume;
    });

    // --- Buffering the next track, and the crossfade ------------------------

    function bufferNext() {
        if (!isTrack()) {
            return;
        }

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
        if (!isTrack()) {
            return;
        }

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

        if (!isTrack()) {
            return Promise.resolve();
        }

        return move('/player/next').catch((error) => plog('error', `next ${error.message}`));
    }

    function previous() {
        touch();

        if (!isTrack()) {
            return Promise.resolve();
        }

        if (previousAction(audio.currentTime) === 'restart') {
            audio.currentTime = 0;

            return Promise.resolve();
        }

        return move('/player/prev').catch((error) => plog('error', `prev ${error.message}`));
    }

    function like() {
        const hash = now?.track?.hash;

        return hash ? likeTrack(hash) : Promise.resolve();
    }

    /**
     * Likes a track, or stops, from the bar or from a row's heart, and keeps
     * every heart for it in step: the bar's, and each row's on the page.
     */
    async function likeTrack(hash) {
        const answer = await post(`/track/${hash}/like`);

        if (!answer) {
            return;
        }

        const liked = answer.liked === true;

        if (now?.track?.hash === hash) {
            now.track.liked = liked;
            show();
        }

        document.querySelectorAll(`form[data-like-track="${CSS.escape(hash)}"] button`).forEach((button) => {
            button.setAttribute('aria-pressed', liked ? 'true' : 'false');
            button.title = liked ? 'Unlike' : 'Like';
            button.querySelector('i')?.setAttribute('class', `bi ${liked ? 'bi-heart-fill' : 'bi-heart'}`);
            const label = button.querySelector('.visually-hidden');

            if (label) {
                label.textContent = label.textContent.replace(/^(Unlike|Like) /, liked ? 'Unlike ' : 'Like ');
            }
        });

        // Home's Recently liked asks for itself again.
        document.body.dispatchEvent(new CustomEvent('soprano:liked'));
    }

    // A row's heart likes in place: no page load, the scroll kept, and the
    // bar's heart told. Caught on the way down, before htmx's boost sees the
    // form; without the player the form posts as it always did.
    document.addEventListener('submit', (event) => {
        const form = event.target.closest?.('form[data-like-track]');

        if (!form) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        likeTrack(form.dataset.likeTrack).catch((error) => plog('error', `like ${error.message}`));
    }, true);

    // --- The open view (a phone) ---------------------------------------------

    /*
     * On a phone a tap on the bar opens it to the whole screen: the cover
     * large, every control, the queue beneath. It is the same bar and the
     * same elements in another layout (player.css, .is-open), so nothing is
     * kept twice. Opening adds #now to the address, so the back button closes
     * it: htmx leaves a change of hash alone, where any other step back
     * would fetch the page again.
     */
    const phone = window.matchMedia('(max-width: 767.98px)');
    const HASH = '#now';

    const isOpen = () => bar.classList.contains('is-open');

    /** Reads only `bar`: changed() can call it before the lines here have run. */
    function drawNowQueue() {
        const list = bar.querySelector('#now-queue');

        if (list && bar.classList.contains('is-open')) {
            list.dispatchEvent(new CustomEvent('soprano:panel'));
        }
    }

    function openView() {
        if (isOpen() || bar.hidden) {
            return;
        }

        bar.classList.add('is-open');
        document.documentElement.classList.add('now-open');
        // The tap that opened it can leave a word of the title selected
        // beneath the finger, the title moved there as it opened.
        window.getSelection?.()?.removeAllRanges();
        drawNowQueue();

        if (location.hash !== HASH) {
            history.pushState(history.state, '', `${location.pathname}${location.search}${HASH}`);
        }
    }

    /** `stepBack`: undo the #now step too, as the close button does. */
    function closeView(stepBack = true) {
        if (!isOpen()) {
            return;
        }

        bar.classList.remove('is-open');
        document.documentElement.classList.remove('now-open');

        if (location.hash === HASH) {
            if (stepBack) {
                history.back();
            } else {
                history.replaceState(history.state, '', `${location.pathname}${location.search}`);
            }
        }
    }

    window.addEventListener('hashchange', () => {
        if (location.hash !== HASH) {
            closeView(false);
        }
    });

    // A #now left behind by a reload, or by a step forward, opens nothing.
    if (location.hash === HASH) {
        history.replaceState(history.state, '', `${location.pathname}${location.search}`);
    }

    phone.addEventListener?.('change', () => {
        if (!phone.matches) {
            closeView(false);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && isOpen()) {
            closeView();
        }
    });

    // On the way down, before htmx's boost sees a link: closed, a tap on what
    // is playing opens the view rather than leaving for the album; open, a
    // link leaves, and the view closes behind it.
    bar.addEventListener('click', (event) => {
        if (!phone.matches) {
            return;
        }

        const link = event.target.closest('a[href]');

        if (isOpen()) {
            if (link) {
                closeView(false);
            }

            return;
        }

        if (event.target.closest('.ls-bar-now') && !event.target.closest('[data-act]')) {
            event.preventDefault();
            event.stopPropagation();
            openView();
        }
    }, true);

    const actions = {
        toggle, next, prev: previous, like,
        collapse: () => closeView(),
        shuffle: () => queueActions.shuffle(),
        repeat: () => queueActions.repeat(),
    };
    // --- Keyboard shortcuts (logic.js, SHORTCUTS) ---------------------------

    const SEEK_STEP = 10;
    const VOLUME_STEP = 0.05;
    let unmuted = volume || 1;

    function setVolume(to) {
        if (volume > 0) {
            unmuted = volume;
        }

        ui.volume.value = String(Math.round(Math.min(1, Math.max(0, to)) * 100));
        ui.volume.dispatchEvent(new Event('input'));
    }

    const keys = {
        ...actions,
        // The sidebar's link: the panel on a wide screen, the page elsewhere.
        queue: () => document.querySelector('[data-queue-toggle]')?.click(),
        search: () => {
            const field = document.querySelector('.ls-top input[name="q"]');
            field?.focus();
            field?.select();
        },
        forward: () => seekBy(SEEK_STEP),
        back: () => seekBy(-SEEK_STEP),
        louder: () => setVolume(volume + VOLUME_STEP),
        quieter: () => setVolume(volume - VOLUME_STEP),
        mute: () => setVolume(volume > 0 ? 0 : unmuted),
        help: showShortcuts,
        leave: () => document.activeElement?.blur(),
    };

    /** The list in views/layouts/app.php; ? again, Escape or its cross closes it. */
    function showShortcuts() {
        const dialog = document.getElementById('shortcuts');

        if (!dialog) {
            return;
        }

        if (dialog.open) {
            dialog.close();
        } else {
            dialog.showModal();
        }
    }

    document.addEventListener('click', (event) => {
        if (event.target.closest?.('[data-shortcuts]')) {
            showShortcuts();
        }
    });

    /** A track only: a station has no place to seek to. */
    function seekBy(seconds) {
        if (!isTrack() || !Number.isFinite(audio.duration)) {
            return;
        }

        touch();
        audio.currentTime = Math.min(Math.max(0, audio.currentTime + seconds), Math.max(0, audio.duration - 1));
        position();
    }

    document.addEventListener('keydown', (event) => {
        const name = shortcutFor(event);

        // Nothing to act on before anything has played, but /, ? and Escape still work.
        if (!name || !keys[name] || (bar.hidden && !['search', 'help', 'leave'].includes(name))) {
            return;
        }

        event.preventDefault();
        keys[name]();
    });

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
        const fields = { index: button.dataset.index ?? '0' };

        // A row that plays its track alone says where it was found.
        if (button.dataset.source) {
            fields.source = button.dataset.source;
        }

        move(button.dataset.play, fields).catch((error) => {
            // A list the session no longer holds: the page is stale.
            if (error.status === 404 && button.dataset.play.startsWith('/player/play/list/')) {
                location.reload();

                return;
            }

            // ListenNotes off or down, an episode with no audio: say so where it was pressed.
            button.title = error.status === 503 ? 'Podcasts are unavailable just now' : 'That could not be played';
            button.classList.add('is-failed');
            plog('error', `play ${error.message}`);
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

    /*
     * A touch screen has no hover to show that the cover plays, so a tap
     * anywhere on a track row plays it, as Echo's rows did: the row's own
     * play button is pressed for it. The artist and album lines go quiet
     * (app.css); the row's menu still goes to them. The row's other
     * controls, the heart, the menu and the cross, keep their own taps.
     * Capturing, so htmx's boost never sees a tap on a line's link.
     */
    const touchOnly = window.matchMedia('(hover: none)');

    document.addEventListener('click', (event) => {
        const row = touchOnly.matches ? event.target.closest('.lib-track') : null;
        const play = row?.querySelector('.lib-track-name');

        if (!play || event.target.closest('button, form, input, label, .dropdown')) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        play.click();
    }, true);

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
        fill(ui.seek);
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
        ui.toggle.querySelector('i').className = `bi ${playing ? 'bi-pause-fill' : 'bi-play-fill'}`;
        ui.toggle.title = `${playing ? 'Pause' : 'Play'} (Space)`;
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
            fill(ui.seek);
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

        const shown = card();
        navigator.mediaSession.metadata = new MediaMetadata({
            title: shown.title ?? '',
            artist: shown.artist ?? '',
            album: shown.album ?? '',
            artwork: shown.cover ? [{ src: new URL(shown.cover, location.href).href }] : [],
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
        if (kind() === 'radio') {
            reconnect('ended');

            return;
        }

        if (kind() === 'podcast') {
            podcastReport(false);

            return;
        }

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

            if (kind() === 'radio') {
                reconnect('stall');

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
