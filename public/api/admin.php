<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$key = (string)($_POST['key'] ?? $_GET['key'] ?? '');
// Einmal angemeldet, bleibt dieses Geraet 30 Tage angemeldet. Gilt nur zum Ansehen: jede Aktion braucht weiter den Schluessel aus dem Formular.
if ($key === '' && $_SERVER['REQUEST_METHOD'] === 'GET' && adm_check((string)($_COOKIE['adm'] ?? ''))) $key = (string)cfg('admin_key');
if (!hash_equals((string)cfg('admin_key'), $key)) { http_response_code(403); header('Content-Type: text/html; charset=utf-8'); ?>
<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>Admin</title>
<body style="font-family:sans-serif;max-width:420px;margin:60px auto"><form method=post><h3>Admin</h3><input type=password name=key placeholder="Admin-Schluessel" style="width:100%;padding:10px"><br><br><button style="padding:10px 18px">Anmelden</button></form></body>
<?php exit; }
setcookie('adm', adm_sign('login', 30 * 86400), ['expires'=>time() + 30 * 86400, 'path'=>'/', 'httponly'=>true, 'samesite'=>'Strict', 'secure'=>!empty($_SERVER['HTTPS'])]);
ensure_adphotos();
if (isset($_GET['adphoto'])) {
  $ph = q('SELECT data, thumb FROM adphotos WHERE id=?', [(int)$_GET['adphoto']])->fetch();
  if (!$ph) { http_response_code(404); exit('Foto nicht da.'); }
  header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); echo base64_decode(!empty($_GET['t']) ? $ph['thumb'] : $ph['data']); exit;
}
if (isset($_GET['evid'])) {
  ensure_evid(); $ph = q('SELECT data, thumb FROM evid WHERE id=? AND data IS NOT NULL', [(int)$_GET['evid']])->fetch();
  if (!$ph) { http_response_code(404); exit('Beweis nicht mehr da.'); }
  header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store'); echo base64_decode(!empty($_GET['t']) ? $ph['thumb'] : $ph['data']); exit;
}
if (isset($_GET['photo'])) {
  $ph = q('SELECT data FROM photos WHERE id=?', [(int)$_GET['photo']])->fetch();
  if (!$ph) { http_response_code(404); exit('Foto nicht mehr da (nach 90 Tagen geloescht).'); }
  header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); echo base64_decode($ph['data']); exit;
}
$act = $_POST['do'] ?? '';
if ($act === 'push_on' || $act === 'push_off') {   // Mitteilungen fuer dieses Geraet
  $ok = true; if ($act === 'push_on') $ok = push_save('admin', 0, $_POST); else push_drop('admin', (string)($_POST['endpoint'] ?? ''));
  header('Content-Type: application/json'); echo json_encode(['ok'=>$ok]); exit;
}
if ($act) {
  $id = (int)($_POST['id'] ?? 0);
  if ($act === 'hide') trust_reset($id);
  if ($act === 'trust' || $act === 'untrust') { ensure_trust(); q('UPDATE users SET trust=? WHERE id=(SELECT user_id FROM ads WHERE id=?)', [$act === 'trust' ? trust_n() : 0, $id]); }
  if ($act === 'hide') q("UPDATE ads SET status='hidden' WHERE id=?", [$id]);
  if ($act === 'restore') approve_ad($id, (int)($_POST['maxp'] ?? 0));   // nur freigeben, was auf der Seite zu sehen war
  if ($act === 'seen') snap_save($id);
  if ($act === 'deal_ok' || $act === 'deal_no') { ensure_deals(); q('UPDATE deals SET sus=? WHERE id=? AND sus=1', [$act === 'deal_ok' ? 0 : 2, $id]); }
  $why = trim(preg_replace('/\s+/u', ' ', implode('. ', array_filter([(string)($_POST['why'] ?? ''), (string)($_POST['why2'] ?? '')]))));
  $why = mb_substr($why, 0, 290);
  if ($act === 'fix') return_ad($id, $why);
  if ($act === 'delete') tell_owner($id, 'ad_del', $why);
  if ($act === 'evdel') { ensure_evid(); q('DELETE FROM evid WHERE ad_id=? AND until>0', [$id]); }
  if ($act === 'evkeep') { ev_close($id, true); q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]); }
  $sus = $act === 'delete' || $act === 'ban' ? (string)q('SELECT sus FROM ads WHERE id=?', [$id])->fetchColumn() : '';
  if ($act === 'delphoto') q('DELETE FROM adphotos WHERE id=?', [(int)($_POST['pid'] ?? 0)]);
  if ($act === 'delete') { if (n_rep($id) || $sus !== '') { ev_save($id, 'Vom Admin gelöscht', [], true); ev_close($id, true); } trust_reset($id); q('DELETE FROM adphotos WHERE ad_id=?', [$id]); q("UPDATE ads SET status='del' WHERE id=?", [$id]); q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]); }
  if ($act === 'ban') {
    trust_reset($id);
    $ad = q('SELECT user_id, ip_hash FROM ads WHERE id=?', [$id])->fetch();
    if ($ad) {
      $days = max(1, (int)($_POST['days'] ?? 30));
      q('INSERT INTO bans (type,value,until,reason,created) VALUES (?,?,?,?,?)', ['user', (string)$ad['user_id'], time()+86400*$days, 'Admin', time()]);
      if (!empty($_POST['ip']) && $ad['ip_hash']) q('INSERT INTO bans (type,value,until,reason,created) VALUES (?,?,?,?,?)', ['ip', $ad['ip_hash'], time()+86400*(int)cfg('ip_ban_days', 7), 'Admin', time()]);
      ev_save($id, 'Nutzer gesperrt', [], true); ev_close($id, true);
      if (!empty($_POST['alle'])) foreach (q("SELECT id FROM ads WHERE user_id=? AND id<>? AND (sus<>'' OR id IN (SELECT ad_id FROM reports WHERE status='open'))", [$ad['user_id'], $id])->fetchAll(PDO::FETCH_COLUMN) as $o) { ev_save((int)$o, 'Nutzer gesperrt', [], true); ev_close((int)$o, true); q("UPDATE reports SET status='closed' WHERE ad_id=?", [$o]); }
      q('DELETE FROM adphotos WHERE ad_id=?', [$id]); q("UPDATE ads SET status='del' WHERE id=?", [$id]);
      if (!empty($_POST['alle'])) q('DELETE FROM adphotos WHERE ad_id IN (SELECT id FROM ads WHERE user_id=?)', [$ad['user_id']]);
      if (!empty($_POST['alle'])) q("UPDATE ads SET status='del' WHERE user_id=?", [$ad['user_id']]);
      q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]);
    }
  }
  if ($act === 'unban') q('DELETE FROM bans WHERE id=?', [(int)($_POST['id'] ?? 0)]);
  header('Location: admin.php?key='.urlencode($key)); exit;
}
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$st = [
  'Aktive Anzeigen'=>q("SELECT COUNT(*) FROM ads WHERE status='ok' AND expires>?", [time()])->fetchColumn(),
  'Nutzer (Browser mit Anzeige, Chat oder E-Mail)'=>q('SELECT COUNT(*) FROM users WHERE (verified=1 OR id IN (SELECT user_id FROM ads) OR id IN (SELECT sender_id FROM messages))')->fetchColumn(),
  'Mit E-Mail'=>q('SELECT COUNT(*) FROM users WHERE verified=1')->fetchColumn(),
  'Chats'=>q('SELECT COUNT(*) FROM threads')->fetchColumn(),
  'Nachrichten'=>q('SELECT COUNT(*) FROM messages')->fetchColumn(),
  'Neue Anzeigen (24 h)'=>q('SELECT COUNT(*) FROM ads WHERE created>?', [time()-86400])->fetchColumn(),
  'davon neu (24 h)'=>q('SELECT COUNT(*) FROM users WHERE (verified=1 OR id IN (SELECT user_id FROM ads) OR id IN (SELECT sender_id FROM messages)) AND created>?', [time()-86400])->fetchColumn(),
];
$open = q("SELECT a.*, (SELECT COUNT(*) FROM reports r WHERE r.ad_id=a.id AND r.status='open') AS n FROM ads a WHERE a.id IN (SELECT ad_id FROM reports WHERE status='open') OR (a.status='hidden' AND a.note='') OR (a.status='ok' AND a.id IN (SELECT ad_id FROM adphotos WHERE ok=0)) ORDER BY (SELECT COUNT(*) FROM reports r2 WHERE r2.ad_id=a.id AND r2.status='open') DESC, (SELECT COUNT(*) FROM adphotos p WHERE p.ad_id=a.id) > 0 DESC, a.id DESC LIMIT 100")->fetchAll();
$new = q("SELECT * FROM ads WHERE status='ok' ORDER BY id DESC LIMIT 30")->fetchAll();
ensure_deals(); $oid = array_column($open, 'id'); $uns = array_filter(q("SELECT * FROM ads WHERE status='ok' AND unseen=1 AND expires>? ORDER BY id DESC LIMIT 100", [time()])->fetchAll(), fn($a) => !in_array($a['id'], $oid)); $oid = array_merge($oid, array_column($uns, 'id')); $chg = array_filter(q("SELECT * FROM ads WHERE status='ok' AND chg>0 ORDER BY chg DESC LIMIT 60")->fetchAll(), fn($a) => !in_array($a['id'], $oid) && ($c = ad_changes($a)) && $c[2]);
$ret = q("SELECT * FROM ads WHERE status='hidden' AND note<>'' ORDER BY id DESC LIMIT 50")->fetchAll();
$whyf = '<div style="margin:6px 0"><select name=why style="padding:8px;max-width:100%"><option value="">Grund wählen …</option>'.implode('', array_map(fn($w) => '<option>'.$h($w).'</option>', WHY)).'</select> <input name=why2 maxlength=200 placeholder="oder eigener Text" style="padding:8px;width:230px;max-width:100%"></div><button name=do value=fix style="background:#e37400;color:#fff;border:0;border-radius:6px;padding:8px 14px;font-weight:600">✎ Zurückgeben, bitte ändern</button>';
$diff = function($a) use ($h) { $c = ad_changes($a); return (!empty($a['sus']) ? '<div style="background:#fff3cd;border-left:4px solid #e37400;padding:6px 10px;margin:8px 0"><b>⚠ Verdacht auf Verbotenes:</b> „'.$h($a['sus']).'“</div>' : '').($c && $c[0] ? '<div style="background:#fff4f4;border-left:4px solid #d00;padding:6px 10px;margin:8px 0"><b>Geändert:</b><br>'.implode('<br>', $c[0]).'</div>' : ''); };
$maxp = fn($id) => '<input type=hidden name=maxp value="'.(int)q('SELECT MAX(id) FROM adphotos WHERE ad_id=?', [$id])->fetchColumn().'">';
$tr = function($uid) { ensure_trust(); $u = q('SELECT verified, trust FROM users WHERE id=?', [$uid])->fetch(); if (!$u) return '';
  if (trusted((int)$uid)) return ' · <span style="color:#1e8e3e"><b>★ Vertraut</b></span> <button name=do value=untrust>Vertrauen entziehen</button>';
  return ' · <small>'.min((int)$u['trust'], trust_n()).' von '.trust_n().' freigegeben'.((int)$u['verified'] ? '' : ', E-Mail nicht bestätigt').'</small>'.((int)$u['verified'] ? ' <button name=do value=trust>Vertrauen</button>' : ''); };
$pics = function($a) use ($key, $h) {
  $adId = (int)$a['id']; $c = ad_changes($a); $n = ''; $o = ''; $no = 0;
  foreach (q('SELECT id, ok FROM adphotos WHERE ad_id=? ORDER BY pos, id', [$adId])->fetchAll() as $i => $p) {
    $pid = (int)$p['id']; $neu = $c && in_array($pid, $c[1], true); $u = 'admin.php?key='.urlencode($key).'&adphoto='.$pid;
    $t = '<form method=post style="display:inline-block;margin:3px"><input type=hidden name=key value="'.$h($key).'"><input type=hidden name=pid value="'.$pid.'"><a target=_blank href="'.$u.'"><img src="'.$u.'&t=1" style="height:110px;border-radius:6px;display:block'.($neu ? ';outline:4px solid #d00' : '').'"></a>'.($neu ? '<b style="color:#d00">NEU</b> ' : '').($i === 0 ? '<small>Hauptfoto</small> ' : '').'<button name=do value=delphoto>Foto löschen</button></form>';
    if ($c && $c[1] && !$neu) { $o .= $t; $no++; } else $n .= $t;
  }
  $w = '<div style="display:flex;flex-wrap:wrap;gap:4px;margin:8px 0">';
  return ($n ? $w.$n.'</div>' : '').($o ? '<details><summary>'.$no.' Foto(s) unverändert</summary>'.$w.$o.'</div></details>' : '');
};
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>Admin</title>
<style>body{font-family:sans-serif;max-width:760px;margin:20px auto;padding:0 12px}.c{border:1px solid #ccc;border-radius:8px;padding:10px;margin:10px 0}small{color:#666}button{padding:6px 10px;margin:2px}.s span{display:inline-block;margin:4px 12px 4px 0}</style>
<body><h2>Admin</h2><div class=c id=pbox style="display:none"><b>🔔 Mitteilungen auf diesem Gerät</b><br><small id=pst></small><br><button id=pbt style="background:#0f766e;color:#fff;border:0;border-radius:6px;padding:9px 16px;font-weight:600;margin-top:6px"></button></div>
<script>(function(){
var K=<?=json_encode($key)?>,P=<?=json_encode(b64u(vapid()[1]))?>,$=function(i){return document.getElementById(i)};
if(!('serviceWorker' in navigator)||!('PushManager' in window)||!window.Notification)return;
function raw(s){s=atob(s.replace(/-/g,'+').replace(/_/g,'/')+'==='.slice((s.length+3)%4));return Uint8Array.from(s,function(c){return c.charCodeAt(0)})}
function b(x){return btoa(String.fromCharCode.apply(null,new Uint8Array(x))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'')}
function send(d,o){var f=new FormData();f.append('key',K);f.append('do',d);for(var k in o)f.append(k,o[k]);return fetch('admin.php',{method:'POST',body:f}).then(function(r){return r.json()})}
function on(){try{return localStorage.getItem('apush')==='1'&&Notification.permission==='granted'}catch(e){return false}}
function save(v){try{localStorage.setItem('apush',v)}catch(e){}}
function show(){$('pbox').style.display='block';$('pst').textContent=on()?'Eingeschaltet. Du bekommst Mitteilungen statt E-Mails.':Notification.permission==='denied'?'Im Browser gesperrt. Tippe links neben der Adresse auf das Symbol und erlaube Benachrichtigungen.':'Aus. Du bekommst E-Mails.';$('pbt').textContent=on()?'Ausschalten':'Einschalten';$('pbt').style.display=Notification.permission==='denied'?'none':''}
function sub(){return navigator.serviceWorker.register('../sw.js',{scope:'../'}).then(function(){return navigator.serviceWorker.getRegistration('../')}).then(function(r){return new Promise(function(ok){if(r.active)return ok(r);var w=r.installing||r.waiting;w.addEventListener('statechange',function(){if(w.state==='activated')ok(r)})})}).then(function(r){return r.pushManager.subscribe({userVisibleOnly:true,applicationServerKey:raw(P)})}).then(function(s){return send('push_on',{endpoint:s.endpoint,p256dh:b(s.getKey('p256dh')),auth:b(s.getKey('auth')),lang:'de'})})}
$('pbt').onclick=function(){
 if(on()){navigator.serviceWorker.getRegistration('../').then(function(r){return r&&r.pushManager.getSubscription()}).then(function(s){if(s)return send('push_off',{endpoint:s.endpoint})}).then(function(){save('0');show()});return}
 Notification.requestPermission().then(function(p){if(p!=='granted'){show();return}return sub().then(function(r){save(r.ok?'1':'0');show()})}).catch(function(e){$('pst').textContent='Geht in diesem Browser nicht ('+e.name+').'})};
show();if(on())sub().catch(function(){});
})()</script><?php try { echo health_html(); } catch (Throwable $e) { error_log('ampel: '.$e->getMessage()); } ?><div class=s><?php foreach ($st as $k=>$v) echo '<span><b>'.(int)$v.'</b> '.$h($k).'</span>'; ?></div>
<div class=c id=weg style="display:none;background:#fff8e1;border-color:#e0a800">Diese Anzeige ist hier nicht mehr offen: schon erledigt, vom Nutzer gelöscht oder abgelaufen.</div>
<script>function wegP(){var m=/^#(a\d+)$/.exec(location.hash);document.getElementById('weg').style.display=m&&!document.getElementById(m[1])?'block':'none'}addEventListener('DOMContentLoaded',wegP);addEventListener('hashchange',wegP)</script>
<?php if (($kn = ai_note()) !== ''): ?><div class=c style="background:#fff8e1;border-color:#e0a800"><?=$h($kn)?></div><?php endif; ?>
<h3>Zu prüfen (Gemeldete zuerst)</h3>
<?php if (!$open) echo '<p>'.(($nl = count($uns) + count($chg)) ? 'Hier wartet nichts. Darunter '.($nl === 1 ? 'steht 1 Anzeige, die' : 'stehen '.$nl.' Anzeigen, die').' schon online '.($nl === 1 ? 'ist' : 'sind').' und die du dir noch ansehen sollst.' : '✓ Alles erledigt.').'</p>'; foreach ($open as $a): ?>
<div class=c id="a<?=(int)$a['id']?>"<?=(int)$a['n'] ? ' style="border:3px solid #facc15;background:#fffbea"' : ''?>><?=(int)$a['n'] ? '<div style="font-weight:700;margin-bottom:4px"><img src="../warn.png" width=26 height=26 alt="" style="vertical-align:middle"> GEMELDET'.((int)$a['n'] > 1 ? ' ('.(int)$a['n'].'×)' : '').(($hd = auto_hidden((int)$a['id'])) ? ', automatisch ausgeblendet<br><small>seit '.date('d.m. H:i', $hd).'. Nichts Schlimmes? Unten auf Wiederherstellen tippen.</small>' : '').'</div>' : ''?><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?><?=!empty($a['sub']) ? ' / '.$h(SUBS[$a['cat']][$a['sub']] ?? $a['sub']) : ''?> (<?=$h($a['kind'] ?? '')?>) · <?=$h($a['city'])?><?=price_txt($a) !== '' ? ' · <b>'.$h(price_txt($a)).'</b>' : ''?> · <?=$a['status'] === 'ok' ? '<b style="color:#1e8e3e">online</b>' : ($a['status'] === 'del' ? 'vom Nutzer gelöscht' : (auto_hidden((int)$a['id']) ? '<b style="color:#c00">ausgeblendet</b>' : 'noch nicht sichtbar'))?> · Meldungen: <?=(int)$a['n']?><br><?=$h($a['text'])?>
<?=$a['status'] === 'del' ? '<div style="color:#b91c1c;font-weight:600;margin-top:6px">Der Nutzer hat diese Anzeige gelöscht.</div>' : ''?><?=$diff($a)?><?=$pics($a)?><?=ev_html((int)$a['id'], $key)?>
<?php foreach (q("SELECT reason, evidence FROM reports WHERE ad_id=? AND status='open'", [$a['id']])->fetchAll() as $r): ?>
<br><small>Grund: <?=$h($r['reason'])?><?php if ($r['evidence']) echo '<br>Beleg: '.preg_replace_callback('/\[Foto #(\d+)\]/', fn($m) => '<a target=_blank href="admin.php?key='.urlencode($key).'&photo='.$m[1].'">[Foto #'.$m[1].']</a>', nl2br($h($r['evidence']))); ?></small><?php endforeach; ?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><div style='margin:4px 0'>Verkäufer<?=$tr((int)$a['user_id'])?></div>
<?=$maxp((int)$a['id'])?><button name=do value=restore style="background:#1e8e3e;color:#fff;border:0;border-radius:6px;padding:8px 16px;font-weight:600"><?=auto_hidden((int)$a['id']) ? '↩ Wiederherstellen' : ($a['status'] === 'del' ? '✓ Harmlos, Beweise löschen' : '✓ Erlauben')?></button><?php if ($a['status'] === 'del'): ?> <button name=do value=evkeep style="background:#1a56c4;color:#fff;border:0;border-radius:6px;padding:8px 14px;font-weight:600">🔒 Verstoß, <?=(int)cfg('evid_days', 90)?> Tage aufheben</button><?php else: ?><?=$whyf?><button name=do value=delete>Löschen</button><?php endif; ?>
<button name=do value=ban onclick="return confirm('Den NUTZER 30 Tage sperren?')">Nutzer sperren (30 Tage)</button><label><input type=checkbox name=alle value=1> alle Anzeigen löschen</label> <label><input type=checkbox name=ip value=1> auch IP</label></form></div>
<?php endforeach; ?>
<?php ensure_deals(); $dl = q("SELECT d.*, a.text, a.nick FROM deals d LEFT JOIN ads a ON a.id=d.ad_id WHERE d.sus=1 ORDER BY d.id DESC LIMIT 50")->fetchAll(); if ($dl): ?><h3>Bewertungen prüfen</h3><p><small>Verkäufer und Käufer hatten denselben Internetanschluss. Das kann Betrug sein, aber auch Zufall (gleiches WLAN, Mobilfunk). Zählt erst, wenn du es erlaubst.</small></p><?php foreach ($dl as $d): $ds = deal_stat((int)$d['seller_id'], $d['kind']); ?>
<div class=c><b><?=$h($d['nick'])?></b> · <?=$d['kind'] === 'echt' ? 'Echt' : ((int)$d['ans'] === 1 ? '👍' : '👎')?> · <small><?=date('d.m. H:i', (int)$d['ans_at'])?> · hat bisher <?=$ds['n']?></small><br><?=$h(mb_substr((string)$d['text'], 0, 80))?><form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$d['id']?>"><button name=do value=deal_ok>✓ Zählen</button><button name=do value=deal_no>✕ Nicht zählen</button></form></div>
<?php endforeach; endif; ?>
<?php if ($uns): ?><h3>Neu und schon online (<?=count($uns)?>)</h3><p><small>Ohne Foto oder von vertrauten Verkäufern, deshalb gleich sichtbar. Ansehen und auf „✓ In Ordnung“ tippen, dann verschwindet die Anzeige hier. Auf der Seite bleibt sie.</small></p><?php foreach ($uns as $a): ?>
<div class=c id="a<?=(int)$a['id']?>"><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?> · <?=$h($a['city'])?><?=price_txt($a) !== '' ? ' · <b>'.$h(price_txt($a)).'</b>' : ''?> · <small><?=date('d.m. H:i', (int)$a['created'])?></small><br><?=nl2br($h($a['text']))?>
<?=$diff($a)?><?=$pics($a)?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><button name=do value=seen style="background:#1e8e3e;color:#fff;border:0;border-radius:6px;padding:8px 16px;font-weight:600">✓ In Ordnung</button><?=$whyf?><button name=do value=delete>Löschen</button></form></div>
<?php endforeach; endif; ?>
<?php if ($chg): ?><h3>Geändert, bereits online</h3><?php foreach ($chg as $a): ?>
<div class=c id="a<?=(int)$a['id']?>"><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?> · <?=$h($a['city'])?> · <small><?=date('d.m. H:i', (int)$a['chg'])?></small><br><?=$h($a['text'])?>
<?=$diff($a)?><?=$pics($a)?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><button name=do value=seen style="background:#1e8e3e;color:#fff;border:0;border-radius:6px;padding:8px 16px;font-weight:600">✓ In Ordnung</button><?=$whyf?><button name=do value=delete>Löschen</button></form></div>
<?php endforeach; endif; ?>
<?php if ($ret): ?><h3>Zurückgegeben, wartet auf den Nutzer</h3><?php foreach ($ret as $a): ?>
<div class=c><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?> · <?=$h($a['city'])?><br><?=$h($a['text'])?><br><b>Grund:</b> <?=$h($a['note'])?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><?=$maxp((int)$a['id'])?><button name=do value=restore>Doch erlauben</button><button name=do value=delete>Löschen</button></form></div>
<?php endforeach; endif; ?>
<?php ensure_evid(); $evl = q('SELECT ad_id, MAX(until) AS u, MAX(created) AS c FROM evid WHERE until>? GROUP BY ad_id ORDER BY c DESC LIMIT 100', [time()])->fetchAll(); if ($evl): ?><h3>Aufgehobene Beweise (<?=count($evl)?>)</h3><p><small>Danach werden sie von selbst gelöscht. Brauchst du sie länger, zum Beispiel für die Polizei, speichere sie vorher auf deinem Gerät.</small></p><?php foreach ($evl as $e): ?>
<details class=c><summary>Anzeige <?=(int)$e['ad_id']?> · bis <?=date('d.m.Y', (int)$e['u'])?></summary><?=ev_html((int)$e['ad_id'], $key)?><form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$e['ad_id']?>"><button name=do value=evdel onclick="return confirm('Beweise endgültig löschen?')">Jetzt löschen</button></form></details>
<?php endforeach; endif; ?>
<h3>Gesperrt</h3>
<?php $bl = q('SELECT * FROM bans WHERE until>? ORDER BY id DESC LIMIT 50', [time()])->fetchAll(); if (!$bl) echo '<p>Niemand gesperrt.</p>'; foreach ($bl as $b): ?>
<div class=c>Typ: <?=$h($b['type'])?> · bis <?=date('d.m.Y H:i', (int)$b['until'])?> · <?=$h($b['reason'])?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$b['id']?>"><button name=do value=unban>Entsperren</button></form></div>
<?php endforeach; ?>
<h3>Neueste Anzeigen</h3>
<?php foreach ($new as $a): ?>
<div class=c><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?><?=!empty($a['sub']) ? ' / '.$h(SUBS[$a['cat']][$a['sub']] ?? $a['sub']) : ''?> · <?=$h($a['city'])?><?=price_txt($a) !== '' ? ' · <b>'.$h(price_txt($a)).'</b>' : ''?><br><?=$h($a['text'])?>
<?=$diff($a)?><?=$pics($a)?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><div style='margin:4px 0'>Verkäufer<?=$tr((int)$a['user_id'])?></div><?=$whyf?><button name=do value=delete>Löschen</button><button name=do value=ban onclick="return confirm('Den NUTZER 30 Tage sperren?')">Nutzer sperren</button><label><input type=checkbox name=alle value=1> alle Anzeigen löschen</label></form></div>
<?php endforeach; ?><button id=up onclick="window.scrollTo(0,0)" style="display:none;position:fixed;right:14px;bottom:20px;width:46px;height:46px;border-radius:23px;border:0;background:#0f766e;color:#fff;font-size:22px;box-shadow:0 3px 12px rgba(0,0,0,.3)">↑</button><script>addEventListener('scroll',function(){document.getElementById('up').style.display=scrollY>150?'block':'none'},{passive:true})</script></body>
