/* Echo, the Soprano this replaces, installed a service worker at /sw.js
   that cached CSS, scripts, images and covers. A browser keeps it, and keeps
   serving from its caches, until a new /sw.js replaces it. This is that
   replacement: it empties every cache, unregisters itself, and handles no
   requests, so the browser goes back to the network for everything. Pages
   open now are left alone (a reload would stop the music); the next page
   load is the worker's last. Assets have hashed names (asset()) and need no
   worker to be cached. */
self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(
        caches.keys()
            .then(function (keys) {
                return Promise.all(keys.map(function (key) {
                    return caches.delete(key);
                }));
            })
            .then(function () {
                return self.registration.unregister();
            }),
    );
});
