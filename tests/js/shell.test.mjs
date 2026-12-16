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

/** A navigation link: in the sidebar, or in the phone's tab bar. */
class FakeLink {
    constructor(href, tab = false) {
        this.href = href;
        this.tab = tab;
        this.attributes = {};
    }

    closest(selector) {
        return selector === '.ls-tabs' && this.tab ? {} : null;
    }

    setAttribute(name, value) { this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
}

let listeners;
let assigned;
let scrolled;
let shell;
let links;
let win;
let panel;
let toggles;
let stored;
let bodyListeners;
let isWide;
let appError;
let main;
let box;
let doc;
let toTop;

/** The sidebar's Queue link, which toggles the panel on a wide screen. */
class FakeToggle {
    constructor() {
        this.attributes = {};
    }

    closest(selector) {
        return selector === '[data-queue-toggle]' ? this : null;
    }

    setAttribute(name, value) { this.attributes[name] = value; }
    removeAttribute(name) { delete this.attributes[name]; }
}

function load(keepStorage = false) {
    isWide ??= true;
    listeners = {};
    assigned = [];
    scrolled = 0;
    appError = { cleared: 0, replaceChildren() { this.cleared++; } };
    links = [];
    main = new FakeElement('main');
    main.scrollTop = 0;
    main.classList = { contains: (name) => name === 'ls-main' };
    main.attributes = {};
    main.focused = 0;
    main.scrollTo = (options) => { main.scrolledTo = options; };
    main.setAttribute = (name, value) => { main.attributes[name] = value; };
    main.focus = () => { main.focused++; };
    toTop = {
        shown: false,
        classList: { toggle: (name, on) => { if (name === 'is-shown') toTop.shown = on; } },
        closest: (selector) => (selector === '[data-to-top]' ? toTop : null),
    };
    box = { value: '', focused: 0, focus() { this.focused++; doc.activeElement = this; } };
    toggles = [];
    stored = keepStorage ? stored : {};
    bodyListeners = {};
    panel = { hidden: true, drawn: 0, dispatchEvent(event) { if (event.type === 'soprano:panel') this.drawn++; } };
    win = {
        location: { assign: (url) => assigned.push(url), pathname: '/home', href: 'http://soprano.test/home' },
        scrollTo: (options) => { scrolled++; win.scrolledTo = options; },
        scrollY: 0,
        innerHeight: 800,
        requestAnimationFrame: (fn) => fn(),
        addEventListener: () => {},
        matchMedia: () => ({ get matches() { return isWide; }, addEventListener: () => {} }),
        localStorage: { getItem: (k) => stored[k] ?? null, setItem: (k, v) => { stored[k] = String(v); } },
    };
    const document = doc = {
        readyState: 'complete',
        activeElement: null,
        addEventListener: (name, handler) => (listeners[name] ??= []).push(handler),
        querySelectorAll: (selector) => (selector.includes('data-queue-toggle') ? toggles : links),
        querySelector: (selector) => ({ '.ls-main': main, '.ls-search input[name="q"]': box, '[data-to-top]': toTop })[selector] ?? null,
        getElementById: (id) => ({ 'queue-panel': panel, 'app-error': appError })[id] ?? null,
        body: { addEventListener: (name, handler) => (bodyListeners[name] ??= []).push(handler) },
    };
    new Function('window', 'document', 'Element', 'URL', 'CustomEvent', 'setTimeout', SCRIPT)(win, document, FakeElement, URL, class { constructor(type) { this.type = type; } }, () => {});
    shell = win.SopranoShell;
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

    it('leaves a failed page fetch to htmx, so its error shows and the player plays on', () => {
        const prevented = fire('htmx:before:swap', page({ text: '<div id="app-error">Not found</div>', response: { status: 404, raw: { url: 'http://soprano.test/album/nope' } } }));

        assert.equal(prevented, false);
        assert.deepEqual(assigned, []);
    });

    it('keeps the address on the page still showing when a link is refused', () => {
        const update = (status) => {
            let prevented = false;
            (listeners['htmx:before:history:update'] ?? []).forEach((handler) => handler({ detail: { response: { status } }, preventDefault: () => { prevented = true; } }));

            return prevented;
        };

        assert.equal(update(404), true);
        assert.equal(update(200), false);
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

    it('gives back and forward the place the page panel was scrolled to', () => {
        main.scrollTop = 640;
        (listeners.scroll ?? []).forEach((handler) => handler({ target: main }));

        main.scrollTop = 0;
        fire('htmx:after:swap', page({ request: { method: 'GET', action: '/home', headers: { 'HX-History-Restore-Request': 'true' } } }));
        assert.equal(main.scrollTop, 640);

        win.location.href = 'http://soprano.test/album/abc';
        main.scrollTop = 0;
        fire('htmx:after:swap', page({ request: { method: 'GET', action: '/album/abc', headers: { 'HX-History-Restore-Request': 'true' } } }));
        assert.equal(main.scrollTop, 0);
    });

    it('clears the last refusal when a page arrives, and keeps the page when one is refused', () => {
        fire('htmx:after:swap', page());
        assert.equal(appError.cleared, 1);

        fire('htmx:after:swap', page({ response: { status: 404, raw: { url: 'http://soprano.test/album/nope' } } }));
        assert.equal(appError.cleared, 1);
        assert.equal(scrolled, 1);
    });
});

describe('the current page in the navigation', () => {
    beforeEach(load);

    const at = (path) => {
        win.location.pathname = path;
        win.location.href = 'http://soprano.test' + path;
    };
    const current = (link) => link.attributes['aria-current'] === 'page';

    it('marks the link to the page in view, and only it', () => {
        links = [new FakeLink('/home'), new FakeLink('/queue'), new FakeLink('/queue', true)];
        at('/queue');
        shell.markCurrent();

        assert.deepEqual(links.map(current), [false, true, true]);
    });

    it('lets a tab stand for its section, and a sidebar link only for its page', () => {
        const sidebar = new FakeLink('/playlists');
        const tab = new FakeLink('/playlists', true);
        links = [sidebar, tab];
        at('/playlists/liked');
        shell.markCurrent();

        assert.equal(current(sidebar), false);
        assert.equal(current(tab), true);
    });

    it('moves the mark when the address changes', () => {
        const home = new FakeLink('/home');
        const radio = new FakeLink('/radio');
        links = [home, radio];
        shell.markCurrent();
        at('/radio');
        fire('htmx:after:history:push', {});

        assert.equal(current(home), false);
        assert.equal(current(radio), true);
    });
});

describe('the queue panel beside the page', () => {
    beforeEach(() => {
        isWide = true;
        load();
    });

    const click = (target) => {
        let prevented = false;
        const event = { target, preventDefault: () => { prevented = true; }, stopPropagation: () => {} };
        (listeners.click ?? []).forEach((handler) => handler(event));

        return prevented;
    };

    it('is open on a wide screen, drawn as it opens, and its link says so', () => {
        const link = new FakeToggle();
        toggles = [link];
        shell.placePanel();

        assert.equal(panel.hidden, false);
        assert.equal(panel.drawn, 1);
        assert.equal(link.attributes['aria-expanded'], 'true');
    });

    it('closes and opens from the link, and remembers', () => {
        const link = new FakeToggle();
        toggles = [link];
        shell.placePanel();

        assert.equal(click(link), true, 'the link does not go to the queue page');
        assert.equal(panel.hidden, true);
        assert.equal(stored['soprano.queuePanel'], 'closed');
        assert.equal(link.attributes['aria-expanded'], 'false');

        click(link);
        assert.equal(panel.hidden, false);
        assert.equal(stored['soprano.queuePanel'], 'open');
        assert.equal(panel.drawn, 2);
    });

    it('stays closed on the next page when it was closed', () => {
        stored['soprano.queuePanel'] = 'closed';
        load(true);
        shell.placePanel();

        assert.equal(panel.hidden, true);
        assert.equal(panel.drawn, 0);
    });

    it('draws itself again after a change to the queue, only while open', () => {
        shell.placePanel();
        (bodyListeners['soprano:queue'] ?? []).forEach((handler) => handler());
        assert.equal(panel.drawn, 2);

        click(new FakeToggle());
        (bodyListeners['soprano:queue'] ?? []).forEach((handler) => handler());
        assert.equal(panel.drawn, 2);
    });

    it('leaves a narrow screen and the queue page to the page', () => {
        isWide = false;
        load();
        shell.placePanel();
        assert.equal(panel.hidden, true);
        assert.equal(click(new FakeToggle()), false, 'the link goes to the queue page');

        isWide = true;
        load();
        win.location.pathname = '/queue';
        shell.placePanel();
        assert.equal(panel.hidden, true);
    });
});

describe('the top bar\'s search box', () => {
    beforeEach(load);

    /** The address changes to $path, as a boosted link or back and forward leave it. */
    function goTo(path) {
        doc.activeElement = null;
        win.location.href = 'http://soprano.test' + path;
        win.location.pathname = new URL(win.location.href).pathname;
        (listeners['htmx:after:history:push'] ?? []).forEach((handler) => handler({}));
    }

    it('shows the query on its results, to change in place', () => {
        goTo('/search?q=road+trip');

        assert.equal(box.value, 'road trip');
        assert.equal(box.focused, 0, 'results do not pull the keyboard up');
    });

    it('takes the cursor on Search with nothing searched, and is emptied elsewhere', () => {
        goTo('/search?q=halifax');
        goTo('/search');

        assert.equal(box.value, '');
        assert.equal(box.focused, 1);

        box.value = 'typed, then left';
        goTo('/album/abc');
        assert.equal(box.value, '');
    });

    it('leaves alone what someone is typing, and a page settling again', () => {
        goTo('/search?q=first');
        box.value = 'firs';
        doc.activeElement = box;
        (listeners['htmx:after:settle'] ?? []).forEach((handler) => handler({}));
        assert.equal(box.value, 'firs');

        doc.activeElement = null;
        shell.syncSearch();
        assert.equal(box.value, 'firs', 'the same address is not drawn again');
    });
});

describe('shell.js back to top', () => {
    beforeEach(() => load());

    function scroll(target) {
        (listeners.scroll ?? []).forEach((handler) => handler({ target }));
    }

    it('shows once the panel has scrolled past a screen, and hides back near the top', () => {
        main.scrollTop = 400;
        scroll(main);
        assert.equal(toTop.shown, false);

        main.scrollTop = 1200;
        scroll(main);
        assert.equal(toTop.shown, true);

        main.scrollTop = 100;
        scroll(main);
        assert.equal(toTop.shown, false);
    });

    it('shows when the window scrolls, as a phone does', () => {
        win.scrollY = 1600;
        scroll(doc);
        assert.equal(toTop.shown, true);
    });

    it('takes the panel and the window to the top, and the keyboard to the page', () => {
        (listeners.click ?? []).forEach((handler) => handler({ target: toTop, preventDefault() {}, stopPropagation() {} }));

        assert.equal(main.scrolledTo.top, 0);
        assert.equal(win.scrolledTo.top, 0);
        assert.equal(main.attributes.tabindex, '-1');
        assert.equal(main.focused, 1);
    });

    it('leaves other clicks alone', () => {
        (listeners.click ?? []).forEach((handler) => handler({ target: { closest: () => null } }));

        assert.equal(main.scrolledTo, undefined);
        assert.equal(main.focused, 0);
    });
});
