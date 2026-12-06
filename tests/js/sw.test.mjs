import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import assert from 'node:assert/strict';
import { it } from 'node:test';

// public/sw.js retires Echo's service worker: it must empty every cache and
// unregister, and must not take over requests.
const SCRIPT = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../public/sw.js'), 'utf8');

it('empties the caches, unregisters, and handles no requests', async () => {
    const listeners = {};
    const deleted = [];
    let skipped = false;
    let unregistered = false;
    const self = {
        addEventListener: (name, handler) => { listeners[name] = handler; },
        skipWaiting: () => { skipped = true; },
        registration: { unregister: async () => { unregistered = true; return true; } },
    };
    const caches = {
        keys: async () => ['soprano-static-2026-11-25', 'soprano-covers'],
        delete: async (key) => { deleted.push(key); return true; },
    };

    new Function('self', 'caches', SCRIPT)(self, caches);

    assert.deepEqual(Object.keys(listeners).sort(), ['activate', 'install']);
    listeners.install({});
    assert.equal(skipped, true);

    let work;
    listeners.activate({ waitUntil: (promise) => { work = promise; } });
    await work;

    assert.deepEqual(deleted, ['soprano-static-2026-11-25', 'soprano-covers']);
    assert.equal(unregistered, true);
});
