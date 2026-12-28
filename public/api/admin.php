<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$key = (string)($_POST['key'] ?? $_GET['key'] ?? '');
if (!hash_equals((string)cfg('admin_key'), $key)) { http_response_code(403); header('Content-Type: text/html; charset=utf-8'); ?>
<!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>Admin</title>
<body style="font-family:sans-serif;max-width:420px;margin:60px auto"><form method=post><h3>Admin</h3><input type=password name=key placeholder="Admin-Schluessel" style="width:100%;padding:10px"><br><br><button style="padding:10px 18px">Anmelden</button></form></body>
<?php exit; }
ensure_adphotos();
if (isset($_GET['adphoto'])) {
  $ph = q('SELECT data, thumb FROM adphotos WHERE id=?', [(int)$_GET['adphoto']])->fetch();
  if (!$ph) { http_response_code(404); exit('Foto nicht da.'); }
  header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); echo base64_decode(!empty($_GET['t']) ? $ph['thumb'] : $ph['data']); exit;
}
if (isset($_GET['photo'])) {
  $ph = q('SELECT data FROM photos WHERE id=?', [(int)$_GET['photo']])->fetch();
  if (!$ph) { http_response_code(404); exit('Foto nicht mehr da (nach 90 Tagen geloescht).'); }
  header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff'); echo base64_decode($ph['data']); exit;
}
$act = $_POST['do'] ?? '';
if ($act) {
  $id = (int)($_POST['id'] ?? 0);
  if ($act === 'hide') trust_reset($id);
  if ($act === 'trust' || $act === 'untrust') { ensure_trust(); q('UPDATE users SET trust=? WHERE id=(SELECT user_id FROM ads WHERE id=?)', [$act === 'trust' ? trust_n() : 0, $id]); }
  if ($act === 'hide') q("UPDATE ads SET status='hidden' WHERE id=?", [$id]);
  if ($act === 'restore') { $was = q('SELECT user_id, status FROM ads WHERE id=?', [$id])->fetch(); if ($was && $was['status'] === 'hidden') trust_approved($id); if ($was && $was['status'] === 'hidden') q('INSERT INTO sysmsg (user_id,code,ref,created) VALUES (?,?,?,?)', [$was['user_id'], 'ad_ok', $id, time()]); q("UPDATE ads SET status='ok' WHERE id=?", [$id]); q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]); }
  if ($act === 'delphoto') q('DELETE FROM adphotos WHERE id=?', [(int)($_POST['pid'] ?? 0)]);
  if ($act === 'delete') { trust_reset($id); q('DELETE FROM adphotos WHERE ad_id=?', [$id]); q("UPDATE ads SET status='del' WHERE id=?", [$id]); q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]); }
  if ($act === 'ban') {
    trust_reset($id);
    $ad = q('SELECT user_id, ip_hash FROM ads WHERE id=?', [$id])->fetch();
    if ($ad) {
      $days = max(1, (int)($_POST['days'] ?? 30));
      q('INSERT INTO bans (type,value,until,reason,created) VALUES (?,?,?,?,?)', ['user', (string)$ad['user_id'], time()+86400*$days, 'Admin', time()]);
      if (!empty($_POST['ip']) && $ad['ip_hash']) q('INSERT INTO bans (type,value,until,reason,created) VALUES (?,?,?,?,?)', ['ip', $ad['ip_hash'], time()+86400*(int)cfg('ip_ban_days', 7), 'Admin', time()]);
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
  'Nutzer'=>q('SELECT COUNT(*) FROM users')->fetchColumn(),
  'Mit E-Mail'=>q('SELECT COUNT(*) FROM users WHERE verified=1')->fetchColumn(),
  'Chats'=>q('SELECT COUNT(*) FROM threads')->fetchColumn(),
  'Nachrichten'=>q('SELECT COUNT(*) FROM messages')->fetchColumn(),
  'Neue Anzeigen (24 h)'=>q('SELECT COUNT(*) FROM ads WHERE created>?', [time()-86400])->fetchColumn(),
  'Neue Nutzer (24 h)'=>q('SELECT COUNT(*) FROM users WHERE created>?', [time()-86400])->fetchColumn(),
];
$open = q("SELECT a.*, (SELECT COUNT(*) FROM reports r WHERE r.ad_id=a.id AND r.status='open') AS n FROM ads a WHERE a.id IN (SELECT ad_id FROM reports WHERE status='open') OR a.status='hidden' ORDER BY (SELECT COUNT(*) FROM adphotos p WHERE p.ad_id=a.id) > 0 DESC, a.id DESC LIMIT 100")->fetchAll();
$new = q("SELECT * FROM ads WHERE status='ok' ORDER BY id DESC LIMIT 30")->fetchAll();
$tr = function($uid) { ensure_trust(); $u = q('SELECT verified, trust FROM users WHERE id=?', [$uid])->fetch(); if (!$u) return '';
  if (trusted((int)$uid)) return ' · <span style="color:#1e8e3e"><b>★ Vertraut</b></span> <button name=do value=untrust>Vertrauen entziehen</button>';
  return ' · <small>'.min((int)$u['trust'], trust_n()).' von '.trust_n().' freigegeben'.((int)$u['verified'] ? '' : ', E-Mail nicht bestätigt').'</small>'.((int)$u['verified'] ? ' <button name=do value=trust>Vertrauen</button>' : ''); };
$pics = function($adId) use ($key, $h) {
  $o = ''; foreach (q('SELECT id FROM adphotos WHERE ad_id=? ORDER BY pos, id', [$adId])->fetchAll(PDO::FETCH_COLUMN) as $pid) {
    $o .= '<form method=post style="display:inline-block;margin:3px"><input type=hidden name=key value="'.$h($key).'"><input type=hidden name=pid value="'.(int)$pid.'"><a target=_blank href="admin.php?key='.urlencode($key).'&adphoto='.(int)$pid.'"><img src="admin.php?key='.urlencode($key).'&adphoto='.(int)$pid.'&t=1" style="height:110px;border-radius:6px;display:block"></a><button name=do value=delphoto>Foto löschen</button></form>';
  }
  return $o ? '<div style="display:flex;flex-wrap:wrap;gap:4px;margin:8px 0">'.$o.'</div>' : '';
};
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1"><title>Admin</title>
<style>body{font-family:sans-serif;max-width:760px;margin:20px auto;padding:0 12px}.c{border:1px solid #ccc;border-radius:8px;padding:10px;margin:10px 0}small{color:#666}button{padding:6px 10px;margin:2px}.s span{display:inline-block;margin:4px 12px 4px 0}</style>
<body><h2>Admin</h2><div class=s><?php foreach ($st as $k=>$v) echo '<span><b>'.(int)$v.'</b> '.$h($k).'</span>'; ?></div>
<h3>Zu prüfen (neue Fotos) / gemeldet</h3>
<?php if (!$open) echo '<p>Nichts offen.</p>'; foreach ($open as $a): ?>
<div class=c><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?><?=!empty($a['sub']) ? ' / '.$h(SUBS[$a['cat']][$a['sub']] ?? $a['sub']) : ''?> (<?=$h($a['kind'] ?? '')?>) · <?=$h($a['city'])?><?=price_txt($a) !== '' ? ' · <b>'.$h(price_txt($a)).'</b>' : ''?> · Status: <?=$h($a['status'])?> · Meldungen: <?=(int)$a['n']?><br><?=$h($a['text'])?>
<?=$pics((int)$a['id'])?>
<?php foreach (q("SELECT reason, evidence FROM reports WHERE ad_id=? AND status='open'", [$a['id']])->fetchAll() as $r): ?>
<br><small>Grund: <?=$h($r['reason'])?><?php if ($r['evidence']) echo '<br>Beleg: '.preg_replace_callback('/\[Foto #(\d+)\]/', fn($m) => '<a target=_blank href="admin.php?key='.urlencode($key).'&photo='.$m[1].'">[Foto #'.$m[1].']</a>', nl2br($h($r['evidence']))); ?></small><?php endforeach; ?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><div style='margin:4px 0'>Verkäufer<?=$tr((int)$a['user_id'])?></div>
<button name=do value=restore style="background:#1e8e3e;color:#fff;border:0;border-radius:6px;padding:8px 16px;font-weight:600">✓ Erlauben</button><button name=do value=delete>Löschen</button>
<button name=do value=ban onclick="return confirm('Den NUTZER 30 Tage sperren?')">Nutzer sperren (30 Tage)</button><label><input type=checkbox name=alle value=1> alle Anzeigen löschen</label> <label><input type=checkbox name=ip value=1> auch IP</label></form></div>
<?php endforeach; ?>
<h3>Gesperrt</h3>
<?php $bl = q('SELECT * FROM bans WHERE until>? ORDER BY id DESC LIMIT 50', [time()])->fetchAll(); if (!$bl) echo '<p>Niemand gesperrt.</p>'; foreach ($bl as $b): ?>
<div class=c>Typ: <?=$h($b['type'])?> · bis <?=date('d.m.Y H:i', (int)$b['until'])?> · <?=$h($b['reason'])?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$b['id']?>"><button name=do value=unban>Entsperren</button></form></div>
<?php endforeach; ?>
<h3>Neueste Anzeigen</h3>
<?php foreach ($new as $a): ?>
<div class=c><b><?=$h($a['nick'])?></b> · <?=$h($a['cat'])?><?=!empty($a['sub']) ? ' / '.$h(SUBS[$a['cat']][$a['sub']] ?? $a['sub']) : ''?> · <?=$h($a['city'])?><?=price_txt($a) !== '' ? ' · <b>'.$h(price_txt($a)).'</b>' : ''?><br><?=$h($a['text'])?>
<?=$pics((int)$a['id'])?>
<form method=post><input type=hidden name=key value="<?=$h($key)?>"><input type=hidden name=id value="<?=(int)$a['id']?>"><div style='margin:4px 0'>Verkäufer<?=$tr((int)$a['user_id'])?></div><button name=do value=hide>Anzeige verstecken</button><button name=do value=delete>Anzeige löschen</button><button name=do value=ban onclick="return confirm('Den NUTZER 30 Tage sperren?')">Nutzer sperren</button><label><input type=checkbox name=alle value=1> alle Anzeigen löschen</label></form></div>
<?php endforeach; ?></body>
