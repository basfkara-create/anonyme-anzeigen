/* Mitteilungen der Seite. Kein Zwischenspeicher, nur Push. */
self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });
function opt(d) {
  var o = { body: d.b || '', tag: d.g || 'aa', renotify: true, icon: 'icon-192.png', badge: 'badge.png', data: { u: d.u || './', k: d.k || '', g: d.g || 'aa', r: d.r ? d : null } };
  if (d.r) { o.icon = 'warn.png'; o.badge = 'badge-warn.png'; o.vibrate = [400, 150, 400, 150, 400]; }   /* Beschwerde */
  if (d.i) o.image = d.i;
  if (d.k) { o.requireInteraction = true; o.actions = d.r ? [{ action: 'no', title: d.r > 1 ? '✕ Bleibt weg' : '✕ Ausblenden' }, { action: 'ok', title: d.r > 1 ? '↩ Wiederherstellen' : '✓ In Ordnung' }] : [{ action: 'ok', title: '✓ Erlauben' }, d.n ? { action: 'no', title: '✕ Ablehnen' } : { action: 'see', title: 'Ansehen' }]; }
  return o;
}
/* Knopf in der Admin-Mitteilung: erledigt es, ohne die Seite zu oeffnen */
function act(n, what) {
  var d = n.data;
  function say(t, b, ok) { return self.registration.showNotification(t, { body: b, tag: d.g, silent: true, icon: 'icon-192.png', badge: 'badge.png', data: { u: d.u, k: '', g: d.g } }).then(function () { return ok ? new Promise(function (r) { setTimeout(r, 4000); }).then(function () { return self.registration.getNotifications({ tag: d.g }); }).then(function (l) { l.forEach(function (x) { if (!x.data.k) x.close(); }); }) : 0; }); }
  return fetch('api/index.php?a=adm_act', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ k: d.k, 'do': what }) }).then(function (r) { return r.json(); })
    .then(function (r) { return r.ok ? say(r.msg, n.body.split('\n').pop().slice(0, 80), true) : say('Nicht erledigt', r.error || '', false); })
    .catch(function () { return say('Nicht erledigt', 'Keine Verbindung. Antippen zum Ansehen.', false); });
}
self.addEventListener('push', function (e) {
  var d = {}; try { d = e.data.json(); } catch (x) {}
  e.waitUntil(self.clients.matchAll({ type: 'window' }).then(function (l) {
    l.forEach(function (c) { c.postMessage({ push: 1 }); });
    if (d.u && d.u.indexOf('admin') < 0 && l.some(function (c) { return c.focused && c.url.indexOf('/api/') < 0; })) return;   // Seite ist offen und sichtbar
    return self.registration.showNotification(d.t || 'Anonyme Anzeigen', opt(d)).then(function () {
      if (d.r || !d.u || d.u.indexOf('admin') < 0) return;
      /* offene Beschwerden lautlos noch einmal zeigen, damit sie oben bleiben */
      return self.registration.getNotifications().then(function (l) {
        return Promise.all(l.filter(function (n) { return n.data && n.data.r; }).map(function (n) { var o = opt(n.data.r); o.renotify = false; o.silent = true; delete o.vibrate; return self.registration.showNotification(n.data.r.t, o); }));
      });
    });
  }));
});
self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  if (e.action === 'ok' || e.action === 'no') { e.waitUntil(act(e.notification, e.action)); return; }
  var u = new URL(e.notification.data.u, self.registration.scope).href, adm = u.indexOf('/api/') > 0;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (l) {
    var c = l.filter(function (x) { return (x.url.indexOf('/api/') > 0) === adm; })[0];
    if (c && !adm) { c.postMessage({ open: u.split('#')[1] || '' }); return c.focus(); }
    return self.clients.openWindow(u);
  }));
});
