/* Редактор переехал на https://mustfilm.ru/admin (03.12.2026).
   Этот service worker удаляет старый офлайн-кэш и снимает сам себя,
   чтобы на телефоне не открывалась устаревшая копия. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys()
    .then(function (ks) { return Promise.all(ks.map(function (k) { return caches.delete(k); })); })
    .then(function () { return self.registration.unregister(); })
    .then(function () { return self.clients.matchAll(); })
    .then(function (cs) { cs.forEach(function (c) { c.navigate(c.url); }); }));
});
