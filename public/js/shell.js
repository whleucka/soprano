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
       page: the sign-in page after the session ran out, the admin, an error
       page. Taking its #view would empty the screen, so the browser goes there
       instead, as it would have without htmx. A refused POST keeps htmx's own
       handling: its error lands in #app-error, and fetching the address again
       as a GET would be a different request. */
    function leaveFor(ctx) {
        if (!intoView(ctx) || typeof ctx.text !== 'string' || /\bid="view"/.test(ctx.text)) {
            return null;
        }

        const method = String(ctx.request?.method ?? 'GET').toUpperCase();
        const status = Number(ctx.response?.status ?? 200);

        if (method !== 'GET' && status >= 400) {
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

    /* A new page starts at its top, as a page load does; back and forward
       leave the browser's own scroll alone. */
    document.addEventListener('htmx:after:swap', function (event) {
        const ctx = event.detail?.ctx;

        if (intoView(ctx) && !restoring(ctx)) {
            window.scrollTo(0, 0);
        }
    });

    window.SopranoShell = { intoView, leaveFor };
})();
