/* Mitteilungen der Seite. Kein Zwischenspeicher, nur Push. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });
self.addEventListener('push', function (e) {
  var d = {}; try { d = e.data.json(); } catch (x) {}
  e.waitUntil(self.clients.matchAll({ type: 'window' }).then(function (l) {
    l.forEach(function (c) { c.postMessage({ push: 1 }); });
    if (d.u && d.u.indexOf('admin') < 0 && l.some(function (c) { return c.focused && c.url.indexOf('/api/') < 0; })) return;   // Seite ist offen und sichtbar
    return self.registration.showNotification(d.t || 'Anonyme Anzeigen', { body: d.b || '', tag: d.g || 'aa', renotify: true, icon: 'icon-192.png', badge: 'badge.png', data: { u: d.u || './' } });
  }));
});
self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var u = new URL(e.notification.data.u, self.registration.scope).href, adm = u.indexOf('/api/') > 0;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (l) {
    var c = l.filter(function (x) { return (x.url.indexOf('/api/') > 0) === adm; })[0];
    if (c && !adm) { c.postMessage({ open: u.split('#')[1] || '' }); return c.focus(); }
    return self.clients.openWindow(u);
  }));
});
