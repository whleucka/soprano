import assert from 'node:assert/strict';
import { afterEach, beforeEach, describe, it, mock } from 'node:test';

// player.js as it ships, run against a fake page: the bar, two decks and a
// remote element, a fetch that answers as the /player routes do, and
// node's mock timers. Each test imports the module afresh, which runs it
// against that test's page.
const PLAYER = new URL('../../public/js/player/player.js', import.meta.url);
const BASE = 'http://soprano.test';
let imports = 0;

class FakeClassList {
    constructor() { this.names = new Set(); }
    add(...names) { names.forEach((n) => this.names.add(n)); }
    remove(...names) { names.forEach((n) => this.names.delete(n)); }
    toggle(name, on = !this.names.has(name)) { on ? this.names.add(name) : this.names.delete(name); return on; }
    contains(name) { return this.names.has(name); }
}

/** Enough of an element for the player: what it sets is kept, what it asks for is made. */
class FakeElement {
    constructor(dataset = {}) {
        this.dataset = { ...dataset };
        this.attributes = {};
        this.listeners = {};
        this.found = new Map();
        this.classList = new FakeClassList();
        this.style = { setProperty() {}, removeProperty() {} };
        this.hidden = false;
        this.disabled = false;
        this.textContent = '';
        this.value = '0';
        this.min = '0';
        this.max = '100';
    }

    querySelector(selector) {
        if (!this.found.has(selector)) {
            this.found.set(selector, new FakeElement());
        }

        return this.found.get(selector);
    }

    querySelectorAll() { return []; }
    closest() { return null; }
    matches() { return false; }
    contains() { return false; }
    getAttribute(name) { return this.attributes[name] ?? null; }
    setAttribute(name, value) { this.attributes[name] = String(value); }
    removeAttribute(name) { delete this.attributes[name]; }
    hasAttribute(name) { return name in this.attributes; }
    addEventListener(type, handler) { (this.listeners[type] ??= []).push(handler); }
    removeEventListener() {}
    dispatchEvent(event) { (this.listeners[event.type] ?? []).forEach((handler) => handler(event)); return true; }
    append() {}
    replaceChildren() {}
    focus() {}
}

/** An <audio> element: its source, whether it plays, and the events a test fires on it. */
class FakeAudio extends FakeElement {
    constructor(dataset) {
        super(dataset);
        this.paused = true;
        this.ended = false;
        this.error = null;
        this.currentTime = 0;
        this.duration = NaN;
        this.readyState = 0;
        this.networkState = 0;
        this.preload = 'none';
        this.volume = 1;
        this.buffered = { length: 0 };
        this.played = 0;
    }

    get src() { return this.attributes.src ? new URL(this.attributes.src, BASE).href : ''; }
    set src(value) { this.attributes.src = String(value); }
    play() { this.played++; this.paused = false; this.fire('play'); return Promise.resolve(); }
    pause() { this.paused = true; }
    load() {}
    canPlayType() { return ''; }
    fire(type) { this.dispatchEvent({ type, target: this }); }
}

/** A thing on the page a listener clicks: a play button or a row. */
function button(dataset) {
    const el = new FakeElement(dataset);
    el.closest = (selector) => (selector.includes('[data-play]') && dataset.play ? el : null);

    return el;
}

let page;

/** What fetch was asked, and what it answers: `routes` maps "METHOD /path" to an answer. */
function fakeFetch(routes) {
    const calls = [];
    const fetch = async (url, init = {}) => {
        const method = init.method ?? 'GET';
        const path = new URL(url, BASE).pathname;
        calls.push({ method, path, headers: init.headers ?? {}, body: init.body ? Object.fromEntries(new URLSearchParams(init.body)) : {} });
        const route = routes[`${method} ${path}`];
        const answer = typeof route === 'function' ? await route(calls.at(-1)) : route;

        if (answer === undefined) {
            return { ok: false, status: 404, redirected: false, url: `${BASE}${path}`, json: async () => ({}) };
        }

        const { status = 200, body = null, redirectedTo = null } = answer;

        return {
            ok: status >= 200 && status < 300,
            status,
            redirected: redirectedTo !== null,
            url: redirectedTo ? `${BASE}${redirectedTo}` : `${BASE}${path}`,
            json: async () => body,
        };
    };

    return { fetch, calls };
}

/** Lets the promises a step started settle. */
async function settle() {
    for (let i = 0; i < 10; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

async function load(routes = {}) {
    const decks = [new FakeAudio({ deck: '' }), new FakeAudio({ deck: '' })];
    const remote = new FakeAudio({ remote: '' });
    const bar = new FakeElement({ csrf: 'page-token' });
    bar.hidden = true;
    bar.querySelectorAll = (selector) => (selector === 'audio[data-deck]' ? decks : []);
    const barQuery = bar.querySelector.bind(bar);
    bar.querySelector = (selector) => (selector === 'audio[data-remote]' ? remote : barQuery(selector));

    const listeners = {};
    const document = {
        visibilityState: 'visible',
        body: new FakeElement(),
        documentElement: new FakeElement(),
        activeElement: null,
        getElementById: (id) => (id === 'player' ? bar : null),
        querySelector: () => null,
        querySelectorAll: () => [],
        addEventListener: (type, handler) => (listeners[type] ??= []).push(handler),
        removeEventListener() {},
    };
    const stored = {};
    const location = { href: `${BASE}/home`, pathname: '/home', search: '', hash: '', reloaded: 0, assigned: [], reload() { this.reloaded++; }, assign(url) { this.assigned.push(url); } };
    const window = {
        location,
        addEventListener() {},
        matchMedia: () => ({ matches: false, addEventListener() {}, addListener() {} }),
        getSelection: () => ({ toString: () => '' }),
    };
    const { fetch, calls } = fakeFetch({ 'GET /player': { body: { now: null, queue: null, crossfade: false } }, ...routes });

    Object.assign(globalThis, {
        document,
        window,
        location,
        fetch,
        localStorage: { getItem: (k) => stored[k] ?? null, setItem: (k, v) => { stored[k] = String(v); } },
    });
    Object.defineProperty(globalThis, 'navigator', { value: { userAgent: 'node', vendor: '' }, configurable: true, writable: true });

    await import(`${PLAYER.href}?case=${++imports}`);
    await settle();

    page = {
        bar,
        decks,
        remote,
        calls,
        location,
        state: () => window.SopranoPlayer.state(),
        async click(target) {
            const event = { type: 'click', target, preventDefault() {} };
            (listeners.click ?? []).forEach((handler) => handler(event));
            await settle();
        },
    };

    return page;
}

/** A track's "now playing", as NowPlaying answers it. */
function track(play, hash, title) {
    return {
        play,
        track: { hash, title, artist: 'Artist', artist_hash: 'ar', album: 'Album', album_hash: 'al', cover: null, liked: false },
        stream: { src: `/player/stream/${hash}?v=source`, variant: 'source', gain: 0 },
    };
}

const state = (now, next = null) => ({ now, queue: { position: 0, count: 2, shuffle: false, repeat: 'off', source: 'album', next }, crossfade: false });

describe('player.js', () => {
    beforeEach(() => mock.timers.enable({ apis: ['setTimeout', 'setInterval'] }));
    afterEach(() => mock.timers.reset());

    it('restores what was playing on a page load without starting it', async () => {
        const { decks, bar, state: inner } = await load({ 'GET /player': { body: state(track(7, 'aaa', 'Restored')) } });

        assert.equal(decks[0].src, `${BASE}/player/stream/aaa?v=source`);
        assert.equal(decks[0].played, 0, 'a reload must not start music by itself');
        assert.equal(bar.hidden, false);
        assert.equal(inner().now.play, 7);
        assert.equal(bar.querySelector('[data-p="title"]').textContent, 'Restored');
    });

    it('posts a play button with the page token and plays the answer', async () => {
        const { decks, calls, click } = await load({ 'POST /player/play/list/abc': { body: state(track(1, 'bbb', 'Played')) } });

        await click(button({ play: '/player/play/list/abc', index: '3' }));

        const post = calls.find((c) => c.method === 'POST');
        assert.equal(post.path, '/player/play/list/abc');
        assert.equal(post.headers['X-CSRF-Token'], 'page-token');
        assert.equal(post.body.index, '3');
        assert.equal(decks[0].src, `${BASE}/player/stream/bbb?v=source`);
        assert.equal(decks[0].played, 1);
    });

    it('applies only the answer to the last request when two cross', async () => {
        let first;
        const late = new Promise((resolve) => { first = resolve; });
        const { state: inner, click } = await load({
            'POST /player/play/one': () => late,
            'POST /player/play/two': { body: state(track(2, 'two', 'Second')) },
        });

        const slow = click(button({ play: '/player/play/one' }));
        await click(button({ play: '/player/play/two' }));
        first({ body: state(track(1, 'one', 'First')) });
        await slow;
        await settle();

        assert.equal(inner().now.play, 2);
    });

    it('moves on at the end of a track, closing the play it leaves', async () => {
        const { decks, calls, state: inner } = await load({
            'GET /player': { body: state(track(1, 'aaa', 'First'), { hash: 'bbb' }) },
            'POST /player/next': { body: state(track(2, 'bbb', 'Second')) },
        });
        const deck = decks[0];
        deck.paused = false;
        deck.currentTime = 200;
        deck.duration = 200;
        deck.ended = true;

        deck.fire('ended');
        await settle();

        const next = calls.find((c) => c.path === '/player/next');
        assert.equal(next.body.auto, '1');
        assert.equal(next.body.from, '1');
        assert.equal(inner().now.play, 2);
    });

    it('reloads a page whose token belongs to an ended session', async () => {
        const { location, click } = await load({
            'POST /player/play/x': { status: 403 },
            'GET /login/token': { body: { token: 'session-token' } },
        });

        await click(button({ play: '/player/play/x' }));

        assert.equal(location.reloaded, 1);
    });

    it('leaves a real refusal alone: the session has the token the page sent', async () => {
        const { location, click } = await load({
            'POST /player/play/x': { status: 403 },
            'GET /login/token': { body: { token: 'page-token' } },
        });

        await click(button({ play: '/player/play/x' }));

        assert.equal(location.reloaded, 0);
    });

    it('sends a signed-out listener to sign in', async () => {
        const { location, click } = await load({ 'POST /player/play/x': { redirectedTo: '/login' } });

        await click(button({ play: '/player/play/x' }));

        assert.deepEqual(location.assigned, ['/login']);
    });
});
