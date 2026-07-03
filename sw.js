/* Service worker для Mustfilm Portfolio Editor (PWA) */
const CACHE = 'mf-editor-v4';
const ASSETS = ['./', './index.html', './manifest.webmanifest', './icon-192.png', './icon-512.png'];

self.addEventListener('install', function(e){
  e.waitUntil(caches.open(CACHE).then(function(c){ return c.addAll(ASSETS); }).then(function(){ return self.skipWaiting(); }));
});

self.addEventListener('activate', function(e){
  e.waitUntil(
    caches.keys().then(function(keys){
      return Promise.all(keys.filter(function(k){ return k !== CACHE; }).map(function(k){ return caches.delete(k); }));
    }).then(function(){ return self.clients.claim(); })
  );
});

self.addEventListener('fetch', function(e){
  var req = e.request;
  var url = new URL(req.url);

  // Запросы к GitHub (API, raw, pages) всегда идут в сеть — их не кэшируем
  if (url.hostname.indexOf('github') >= 0) return;

  // Страницу отдаём «сеть-сначала», чтобы новые версии подхватывались; офлайн — из кэша
  if (req.mode === 'navigate' || url.pathname.endsWith('/') || url.pathname.endsWith('.html')) {
    e.respondWith(
      fetch(req).then(function(r){
        var copy = r.clone();
        caches.open(CACHE).then(function(c){ c.put(req, copy); });
        return r;
      }).catch(function(){ return caches.match(req).then(function(r){ return r || caches.match('./'); }); })
    );
    return;
  }

  // Иконки/манифест — «кэш-сначала»
  e.respondWith(caches.match(req).then(function(r){ return r || fetch(req); }));
});
