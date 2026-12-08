import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    Advance, LogBudget, LogQueue, STALL_MAX_TRIES, shortcutFor, formatTime, gainFactor, levels, logFields,
    outgoing, previousAction, stallVerdict, staleToken,
} from '../../public/js/player/logic.js';

/** Timers the test runs by hand. */
function clock() {
    let id = 0;
    const pending = new Map();

    return {
        set: (fn, ms) => { pending.set(++id, fn); return id; },
        clear: (key) => pending.delete(key),
        fire() {
            const due = [...pending.entries()];
            pending.clear();
            due.forEach(([, fn]) => fn());
        },
        get size() { return pending.size; },
    };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));

test('a ReplayGain becomes a multiplier, held to a safe range', () => {
    assert.equal(gainFactor(0), 1);
    assert.ok(Math.abs(gainFactor(-6) - 0.501) < 0.001);
    assert.equal(gainFactor(40), gainFactor(12));
    assert.equal(gainFactor(-90), gainFactor(-24));
    assert.equal(gainFactor('nope'), 1);
    assert.equal(gainFactor(undefined), 1);
});

test('a cut rides on the element; only a boost wires the graph, and it stays wired', () => {
    assert.deepEqual(levels(0.5, 0.5, false), { element: 0.25, node: 1, graph: false });
    assert.deepEqual(levels(0.5, 2, false), { element: 0.5, node: 2, graph: true });
    assert.deepEqual(levels(0.5, 0.5, true), { element: 0.5, node: 0.5, graph: true });
    assert.deepEqual(levels(7, NaN, false), { element: 1, node: 1, graph: false });
});

test('times read as the clock does', () => {
    assert.equal(formatTime(0), '0:00');
    assert.equal(formatTime(75.9), '1:15');
    assert.equal(formatTime(3723), '1:02:03');
    assert.equal(formatTime(NaN), '0:00');
    assert.equal(formatTime(Infinity), '0:00');
});

test('the play being left is told with how far it got, in milliseconds', () => {
    assert.deepEqual(outgoing(42, { currentTime: 61.2346, duration: 200.5 }), { from: '42', position: '61235', duration: '200500' });
    assert.deepEqual(outgoing(42, { currentTime: 3, duration: NaN }), { from: '42', position: '3000' });
    assert.deepEqual(outgoing(null, { currentTime: 3, duration: 9 }), {});
    assert.deepEqual(outgoing(0, { currentTime: 3, duration: 9 }), {});
});

test('previous restarts a track under way and goes back near its start', () => {
    assert.equal(previousAction(0.5), 'previous');
    assert.equal(previousAction(3), 'previous');
    assert.equal(previousAction(3.1), 'restart');
});

test('an advance that brings a new play is asked once', async () => {
    const timers = clock();
    const sent = [];
    let current = 7;
    const advance = new Advance({ send: (play) => { sent.push(play); current = 8; }, timers, stuck: (play) => current === play });

    assert.equal(advance.request(7, 'ended'), true);
    await settle();
    timers.fire();

    assert.deepEqual(sent, [7]);
    assert.equal(timers.size, 0);
});

test('a lost advance is asked again, up to the limit, and logged', async () => {
    const timers = clock();
    const sent = [];
    const logged = [];
    const advance = new Advance({ send: (play) => { sent.push(play); }, timers, stuck: () => true, log: (e) => logged.push(e) });

    advance.request(7, 'ended');

    for (let i = 0; i < 6; i++) {
        await settle();
        timers.fire();
    }

    assert.equal(sent.length, Advance.MAX_TRIES);
    assert.deepEqual(logged, ['advance-retry', 'advance-retry']);
});

test('a slow answer is waited for once before it is raced', async () => {
    const timers = clock();
    let sent = 0;
    const advance = new Advance({ send: () => { sent++; return new Promise(() => {}); }, timers, stuck: () => true });

    advance.request(7, 'ended');
    await settle();
    timers.fire(); // still in flight: wait another window
    assert.equal(sent, 1);
    timers.fire(); // never came back: ask again
    await settle();
    assert.equal(sent, 2);
});

test('coming back to the page recovers a stuck play with a fresh budget, and never doubles one in hand', async () => {
    const timers = clock();
    let sent = 0;
    const logged = [];
    const advance = new Advance({ send: () => { sent++; }, timers, stuck: () => true, log: (e, r) => logged.push(`${e}:${r}`) });

    advance.request(7, 'ended');
    assert.equal(advance.recover(7, 'visible'), false); // one is out there

    for (let i = 0; i < 6; i++) {
        await settle();
        timers.fire();
    }

    assert.equal(sent, Advance.MAX_TRIES);
    assert.equal(advance.recover(7, 'visible'), true);
    await settle();
    assert.equal(sent, Advance.MAX_TRIES + 1);
    assert.ok(logged.includes('advance-recovered:visible'));
});

test('nothing is recovered from a play that is not stuck', () => {
    const advance = new Advance({ send: () => assert.fail('sent'), timers: clock(), stuck: () => false });

    assert.equal(advance.recover(7, 'focus'), false);
});

test('a stall is retried only while playback wants to run and nothing moves', () => {
    const base = { paused: false, error: null, readyState: 2, currentTime: 10, armedAt: 10, tries: 0 };

    assert.equal(stallVerdict(base), 'retry');
    assert.equal(stallVerdict({ ...base, paused: true }), 'ok');
    assert.equal(stallVerdict({ ...base, error: { code: 2 } }), 'ok');
    assert.equal(stallVerdict({ ...base, readyState: 3 }), 'ok');
    assert.equal(stallVerdict({ ...base, currentTime: 10.4 }), 'ok');
    assert.equal(stallVerdict({ ...base, tries: STALL_MAX_TRIES }), 'give-up');
});

test('the diagnostics log is capped and collapses bursts', () => {
    const budget = new LogBudget();

    assert.equal(budget.allow('pause', 0), true);
    assert.equal(budget.allow('pause', 100), false);
    assert.equal(budget.allow('play', 100), true);
    assert.equal(budget.allow('pause', 500), true);

    let sent = 3;

    for (let t = 1000; sent < LogBudget.MAX; t += 1000) {
        assert.equal(budget.allow('waiting', t), true);
        sent++;
    }

    assert.equal(budget.allow('error', 10_000_000), false);
});

test('a log line carries the element state in the short names the server reads', () => {
    const media = { currentTime: 1.5, duration: 200, paused: true, readyState: 4, networkState: 1, muted: false, volume: 0.8, error: { code: 3 } };

    assert.deepEqual(logFields('pause', media, { hash: 'abc', visible: false, ctx: 'running', ui: true, note: 'x'.repeat(200) }), {
        e: 'pause', ty: 'track', vis: '0', h: 'abc', t: '1500', d: '200000', pa: '1', rs: '4', ns: '1', mu: '0', vo: '80', ec: '3',
        ctx: 'running', ui: '1', n: 'x'.repeat(120),
    });
    assert.deepEqual(logFields('visibility', null), { e: 'visibility', ty: 'track', vis: '1' });
});

import {
    CROSSFADE_MIN_TRACK, CROSSFADE_SEC, FLOOR, PRELOAD_SEC, crossfadeDue, fadeCurve, fadeLength, handoffWait, preloadDue,
} from '../../public/js/player/logic.js';

test('the next track is buffered inside the last stretch, once, and not for repeat one', () => {
    const at = { duration: 200, current: 'http://x/a', loaded: null, next: 'http://x/b' };

    assert.equal(preloadDue({ ...at, currentTime: 200 - PRELOAD_SEC - 1 }), null);
    assert.equal(preloadDue({ ...at, currentTime: 200 - PRELOAD_SEC }), 'http://x/b');
    assert.equal(preloadDue({ ...at, currentTime: 190, loaded: 'http://x/b' }), null);
    assert.equal(preloadDue({ ...at, currentTime: 190, next: 'http://x/a' }), null);
    assert.equal(preloadDue({ ...at, currentTime: 190, next: null }), null);
    assert.equal(preloadDue({ ...at, currentTime: 0, duration: NaN }), null);
});

test('a fade starts in the last seconds of a long enough track, with everything in place', () => {
    const ready = { enabled: true, wired: true, running: true, hasNext: true, fading: false, paused: false, duration: 200, currentTime: 200 - CROSSFADE_SEC + 0.5 };

    assert.equal(crossfadeDue(ready), true);
    assert.equal(crossfadeDue({ ...ready, currentTime: 200 - CROSSFADE_SEC - 1 }), false);
    assert.equal(crossfadeDue({ ...ready, currentTime: 200 }), false);

    for (const off of ['enabled', 'wired', 'running', 'hasNext']) {
        assert.equal(crossfadeDue({ ...ready, [off]: false }), false, off);
    }

    assert.equal(crossfadeDue({ ...ready, fading: true }), false);
    assert.equal(crossfadeDue({ ...ready, paused: true }), false);
    assert.equal(crossfadeDue({ ...ready, duration: CROSSFADE_MIN_TRACK - 1, currentTime: CROSSFADE_MIN_TRACK - 2 }), false);
});

test('the handoff leaves the outgoing track a second of tail to fall back on', () => {
    assert.equal(handoffWait(6), 3000);
    assert.equal(handoffWait(2.5), 1500);
    assert.equal(handoffWait(1), 500);
    assert.equal(handoffWait(NaN), 3000);
    assert.equal(fadeLength(10), CROSSFADE_SEC);
    assert.equal(fadeLength(4.2), 4.2);
    assert.equal(fadeLength(0), 0.1);
});

test('the fade keeps the power steady: in² + out² holds at the peak²', () => {
    const fadeIn = fadeCurve(1, true);
    const fadeOut = fadeCurve(1, false);

    assert.equal(fadeIn.length, fadeOut.length);
    assert.deepEqual(fadeIn[0], [0, FLOOR]);
    assert.deepEqual(fadeOut[0], [0, 1]);
    assert.equal(fadeIn.at(-1)[1], 1);
    assert.equal(fadeOut.at(-1)[1], FLOOR);

    for (let i = 1; i < fadeIn.length - 1; i++) {
        const power = fadeIn[i][1] ** 2 + fadeOut[i][1] ** 2;
        assert.ok(Math.abs(power - 1) < 1e-6, `step ${i}: ${power}`);
    }

    // Each side tops out at its own ReplayGain, not at 1.
    assert.ok(Math.abs(fadeCurve(0.5, true).at(-1)[1] - 0.5) < 1e-9);
});

test('diagnostics wait and go together, each saying how long ago it happened', () => {
    const queue = new LogQueue();

    assert.equal(queue.push({ e: 'abort' }, 1_000), false);
    assert.equal(queue.push({ e: 'playing' }, 1_400), false);
    assert.equal(queue.size, 2);

    assert.deepEqual(queue.drain(5_000), [{ e: 'abort', ag: '4000' }, { e: 'playing', ag: '3600' }]);
    assert.equal(queue.size, 0);
    assert.deepEqual(queue.drain(6_000), []);
});

test('a full queue asks to be sent', () => {
    const queue = new LogQueue();
    let full = false;

    for (let i = 0; i < LogQueue.MAX; i++) {
        full = queue.push({ e: 'waiting' }, i);
    }

    assert.equal(full, true);
});

test('a key names the player action it stands for', () => {
    assert.equal(shortcutFor({ key: ' ' }), 'toggle');
    assert.equal(shortcutFor({ key: 'N' }), 'next');
    assert.equal(shortcutFor({ key: 'l' }), 'like');
    assert.equal(shortcutFor({ key: 'ArrowRight' }), 'forward');
    assert.equal(shortcutFor({ key: '/' }), 'search');
    assert.equal(shortcutFor({ key: '?' }), 'help');
    assert.equal(shortcutFor({ key: 'x' }), null);
});

test('Escape leaves a search box, and only a search box', () => {
    assert.equal(shortcutFor({ key: 'Escape', target: { tagName: 'INPUT', type: 'search' } }), 'leave');
    assert.equal(shortcutFor({ key: 'Escape', target: { tagName: 'INPUT', type: 'text' } }), null);
    assert.equal(shortcutFor({ key: 'Escape', target: { tagName: 'TEXTAREA' } }), null);
    assert.equal(shortcutFor({ key: 'Escape' }), null);
});

test('a shortcut gives way to typing, to the browser, and to a focused button', () => {
    assert.equal(shortcutFor({ key: 'n', target: { tagName: 'input' } }), null);
    assert.equal(shortcutFor({ key: 'n', target: { tagName: 'TEXTAREA' } }), null);
    assert.equal(shortcutFor({ key: 'n', target: { tagName: 'DIV', isContentEditable: true } }), null);
    assert.equal(shortcutFor({ key: 'r', ctrlKey: true }), null);
    assert.equal(shortcutFor({ key: 'l', metaKey: true }), null);
    assert.equal(shortcutFor({ key: ' ', target: { tagName: 'BUTTON' } }), null);
    assert.equal(shortcutFor({ key: 'n', target: { tagName: 'BUTTON' } }), 'next');
});

test('a refusal reloads the page only when its token is not the session\'s', () => {
    assert.equal(staleToken('old', 'new'), true);
    // The same token: a real refusal (not allowed), which a reload would not mend.
    assert.equal(staleToken('same', 'same'), false);
    // Offline, or no answer: nothing to go on, so no reload.
    assert.equal(staleToken('old', null), false);
    assert.equal(staleToken('old', ''), false);
    assert.equal(staleToken('old', undefined), false);
});
