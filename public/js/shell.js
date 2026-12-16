/* The listener's shell, beside htmx's boost (views/layouts/app.php): what a
   page swap needs that htmx does not do by itself. */
(function () {
    'use strict';

    /* Whether this request is a page swap into #view: a boosted link or form,
       or back and forward (htmx re-fetches and takes the page's #view). */
    function intoView(ctx) {
        const target = ctx?.target;

        return ctx?.select === '#view'
            || target === '#view'
            || (target instanceof Element && target.id === 'view');
    }

    function restoring(ctx) {
        return ctx?.request?.headers?.['HX-History-Restore-Request'] === 'true';
    }

    /* An answer with no #view comes from somewhere that is not a listener's
       page: the sign-in page after the session ran out, or the admin. Taking
       its #view would empty the screen, so the browser goes there instead, as
       it would have without htmx. A refusal (a link to an album that is gone, a
       form turned down) is not a page to go to: its error lands in #app-error,
       the reader stays where they were, and the music plays on. Going there
       would load a bare error page and stop the player. */
    function leaveFor(ctx) {
        if (!intoView(ctx) || typeof ctx.text !== 'string' || /\bid="view"/.test(ctx.text)) {
            return null;
        }

        if (Number(ctx.response?.status ?? 200) >= 400) {
            return null;
        }

        return ctx.response?.raw?.url || ctx.request?.action || null;
    }

    document.addEventListener('htmx:before:swap', function (event) {
        const url = leaveFor(event.detail?.ctx);

        if (url) {
            event.preventDefault();
            window.location.assign(url);
        }
    });

    /* A refused link leaves the address on the page still showing: the
       address of something that is not there would load a bare error page on
       reload. */
    document.addEventListener('htmx:before:history:update', function (event) {
        if (Number(event.detail?.response?.status ?? 200) >= 400) {
            event.preventDefault();
        }
    });

    /* A new page starts at its top, as a page load does; back and forward
       leave the browser's own scroll alone. Last page's refusal goes with it. */
    document.addEventListener('htmx:after:swap', function (event) {
        const ctx = event.detail?.ctx;

        if (!intoView(ctx) || Number(ctx.response?.status ?? 200) >= 400) {
            return;
        }

        document.getElementById('app-error')?.replaceChildren();

        if (!restoring(ctx)) {
            window.scrollTo(0, 0);
            return;
        }

        const main = document.querySelector('.ls-main');
        const top = places.get(window.location.href);

        if (main && top) {
            main.scrollTop = top;
        }
    });

    /* Where each page's panel was scrolled to, by its address. Past a phone
       the page scrolls in .ls-main (player.css), not the window, so the
       browser's own restoring on back and forward has nothing to hold. Each
       swap brings a new .ls-main, so a new page starts at its top by itself. */
    const places = new Map();

    document.addEventListener('scroll', function (event) {
        if (event.target instanceof Element && event.target.classList.contains('ls-main')) {
            places.set(window.location.href, event.target.scrollTop);
        }
    }, true);

    /* Back to the top of a long page (views/layouts/app.php), shown once the
       page has scrolled past a screen of itself. Whichever scrolls, the
       window on a phone or the panel past one, goes back. Each swap brings a
       new button, hidden, as a new page starts at its top. */
    function scrolledBy() {
        const main = document.querySelector('.ls-main');

        return Math.max(window.scrollY || 0, main ? main.scrollTop : 0);
    }

    function placeToTop() {
        const button = document.querySelector('[data-to-top]');

        if (button) {
            button.classList.toggle('is-shown', scrolledBy() > (window.innerHeight || 0));
        }
    }

    /* Once a frame at most: scroll fires far more often than that. */
    let toTopQueued = false;
    const nextFrame = window.requestAnimationFrame
        ? window.requestAnimationFrame.bind(window)
        : function (fn) { setTimeout(fn, 16); };

    document.addEventListener('scroll', function () {
        if (!toTopQueued) {
            toTopQueued = true;
            nextFrame(function () {
                toTopQueued = false;
                placeToTop();
            });
        }
    }, true);

    document.addEventListener('click', function (event) {
        const button = event.target.closest ? event.target.closest('[data-to-top]') : null;

        if (!button) {
            return;
        }

        const still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const behavior = still ? 'auto' : 'smooth';
        const main = document.querySelector('.ls-main');

        main?.scrollTo({ top: 0, behavior });
        window.scrollTo({ top: 0, behavior });

        /* The button hides as the page reaches its top, and focus would fall
           to the body: it goes to the page instead, so the keyboard carries
           on from its start. */
        if (main) {
            main.setAttribute('tabindex', '-1');
            main.focus({ preventScroll: true });
        }
    });

    /* The page's own link in the sidebar and the tab bar. The navigation is
       drawn with each page, but a template does not know its address, so it
       is marked here, on load and whenever the address changes. A tab stands
       for its whole section (/playlists for /playlists/liked); a sidebar link
       only for its page, since New playlist is /playlists too. */
    function markCurrent() {
        const here = window.location.pathname.replace(/\/+$/, '') || '/';

        document.querySelectorAll('.ls-link[href], .ls-tabs a[href]').forEach(function (link) {
            const path = new URL(link.href, window.location.href).pathname.replace(/\/+$/, '');
            const section = link.closest('.ls-tabs') !== null && here.startsWith(path + '/');

            if (path === here || section) {
                link.setAttribute('aria-current', 'page');
            } else {
                link.removeAttribute('aria-current');
            }
        });
    }

    ['htmx:after:history:push', 'htmx:after:history:replace', 'htmx:after:history:update', 'htmx:after:settle'].forEach(function (name) {
        document.addEventListener(name, markCurrent);
    });
    window.addEventListener('popstate', function () { setTimeout(markCurrent, 0); });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', markCurrent);
    } else {
        markCurrent();
    }

    /* The top bar's search box is the only one (views/layouts/app.php). It
       is drawn once and kept across page swaps, so it is told the page:
       results show their query in it, to change in place; Search with
       nothing searched (the sidebar's link, the phone's tab) puts the cursor
       in it; any other page empties it. Only when the address changes, and
       never under someone typing. */
    let searched = null;

    function syncSearch() {
        const box = document.querySelector('.ls-search input[name="q"]');
        const url = new URL(window.location.href);

        if (box === null || url.href === searched || document.activeElement === box) {
            return;
        }

        searched = url.href;
        const onSearch = url.pathname.replace(/\/+$/, '') === '/search';
        box.value = onSearch ? (url.searchParams.get('q') ?? '') : '';

        if (onSearch && box.value === '') {
            box.focus();
        }
    }

    ['htmx:after:history:push', 'htmx:after:history:replace', 'htmx:after:history:update', 'htmx:after:settle'].forEach(function (name) {
        document.addEventListener(name, syncSearch);
    });
    window.addEventListener('popstate', function () { setTimeout(syncSearch, 0); });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncSearch);
    } else {
        syncSearch();
    }

    /* The queue panel beside the page (views/layouts/app.php), on a screen
       wide enough for it. The sidebar's Queue link opens and closes it there;
       anywhere narrower the link goes to the queue page, as it always did.
       Open unless the listener closed it, and remembered. */
    const panel = document.getElementById('queue-panel');
    const wide = window.matchMedia ? window.matchMedia('(min-width: 1200px)') : { matches: false, addEventListener: function () {} };
    const KEY = 'soprano.queuePanel';

    let wanted = true;

    try {
        wanted = window.localStorage.getItem(KEY) !== 'closed';
    } catch (_) {
        // A private window keeps no setting: open, and toggled for this visit.
    }

    function panelShown() {
        return panel !== null && !panel.hidden;
    }

    function drawPanel() {
        if (panelShown()) {
            panel.dispatchEvent(new CustomEvent('soprano:panel'));
        }
    }

    /* Shows or hides the panel as wanted, marks the link, and draws the panel
       when it has just come into view. Not beside the queue page itself. */
    function placePanel() {
        if (panel === null) {
            return;
        }

        const was = panelShown();
        const show = wide.matches && wanted && window.location.pathname !== '/queue';
        panel.hidden = !show;

        document.querySelectorAll('[data-queue-toggle]').forEach(function (link) {
            if (wide.matches) {
                link.setAttribute('aria-expanded', show ? 'true' : 'false');
            } else {
                link.removeAttribute('aria-expanded');
            }
        });

        if (show && !was) {
            drawPanel();
        }
    }

    /* Caught on the way down, before htmx's boost sees the link. */
    document.addEventListener('click', function (event) {
        const link = event.target.closest ? event.target.closest('[data-queue-toggle]') : null;

        if (!link || panel === null || !wide.matches || window.location.pathname === '/queue') {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        wanted = !panelShown();

        try {
            window.localStorage.setItem(KEY, wanted ? 'open' : 'closed');
        } catch (_) {
            // Kept for this visit only.
        }

        placePanel();
    }, true);

    if (document.body) {
        document.body.addEventListener('soprano:queue', drawPanel);
    }

    wide.addEventListener('change', placePanel);
    ['htmx:after:history:push', 'htmx:after:history:replace', 'htmx:after:history:update', 'htmx:after:settle'].forEach(function (name) {
        document.addEventListener(name, function (event) {
            /* The panel's own swap settles too; that is no reason to draw it again. */
            if (event.target !== panel) {
                placePanel();
            }
        });
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { setTimeout(placePanel, 0); });
    } else {
        setTimeout(placePanel, 0);
    }

    window.SopranoShell = { intoView, leaveFor, markCurrent, placePanel, placeToTop, syncSearch };
})();
