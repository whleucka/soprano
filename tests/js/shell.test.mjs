import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, resolve } from 'node:path';
import assert from 'node:assert/strict';
import { beforeEach, describe, it } from 'node:test';

// shell.js as it ships, loaded into a fake page for each test.
const SCRIPT = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../public/js/shell.js'), 'utf8');

class FakeElement {
    constructor(id) {
        this.id = id;
    }
}

let listeners;
let assigned;
let scrolled;
let shell;

function load() {
    listeners = {};
    assigned = [];
    scrolled = 0;
    const window = {
        location: { assign: (url) => assigned.push(url) },
        scrollTo: () => scrolled++,
    };
    const document = {
        addEventListener: (name, handler) => (listeners[name] ??= []).push(handler),
    };
    new Function('window', 'document', 'Element', SCRIPT)(window, document, FakeElement);
    shell = window.SopranoShell;
}

function fire(name, ctx) {
    let prevented = false;
    const event = { detail: { ctx }, preventDefault: () => { prevented = true; } };
    (listeners[name] ?? []).forEach((handler) => handler(event));

    return prevented;
}

function page(overrides = {}) {
    return {
        select: '#view',
        target: new FakeElement('view'),
        text: '<html><body><div id="view">A page</div></body></html>',
        request: { method: 'GET', action: '/album/abc', headers: {} },
        response: { status: 200, raw: { url: 'http://soprano.test/album/abc' } },
        ...overrides,
    };
}

describe('shell.js', () => {
    beforeEach(load);

    it('lets a page with a #view swap in', () => {
        assert.equal(fire('htmx:before:swap', page()), false);
        assert.deepEqual(assigned, []);
    });

    it('goes to a page without a #view instead of emptying the screen', () => {
        const prevented = fire('htmx:before:swap', page({
            text: '<html><body><form action="/login">Sign in</form></body></html>',
            response: { status: 200, raw: { url: 'http://soprano.test/login' } },
        }));

        assert.equal(prevented, true);
        assert.deepEqual(assigned, ['http://soprano.test/login']);
    });

    it('loads a failed page fetch as a page, to show its error', () => {
        fire('htmx:before:swap', page({ text: '<div id="app-error">Not found</div>', response: { status: 404, raw: { url: 'http://soprano.test/album/nope' } } }));

        assert.deepEqual(assigned, ['http://soprano.test/album/nope']);
    });

    it('leaves a refused form post to htmx, rather than fetching its address again', () => {
        const prevented = fire('htmx:before:swap', page({
            text: '<div id="app-error">Forbidden</div>',
            request: { method: 'POST', action: '/playlists', headers: {} },
            response: { status: 403, raw: { url: 'http://soprano.test/playlists' } },
        }));

        assert.equal(prevented, false);
        assert.deepEqual(assigned, []);
    });

    it('leaves swaps into anything but #view alone', () => {
        assert.equal(fire('htmx:before:swap', page({ select: undefined, target: new FakeElement('admin-frame'), text: '<p>partial</p>' })), false);
        assert.equal(shell.intoView({ target: '#view' }), true);
        assert.equal(shell.intoView(undefined), false);
    });

    it('starts a new page at its top, and leaves back and forward where the browser puts them', () => {
        fire('htmx:after:swap', page());
        assert.equal(scrolled, 1);

        fire('htmx:after:swap', page({ request: { method: 'GET', action: '/home', headers: { 'HX-History-Restore-Request': 'true' } } }));
        assert.equal(scrolled, 1);
    });
});
