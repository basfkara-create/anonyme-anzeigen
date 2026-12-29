<?php
/* Vertrauen durch Zahlen: bestaetigte Verkaeufe (Waren, Dienste) und "Echt" (18+, nur wenn cfg echt = true).
   ans: 0 offen, 1 gut, -1 nicht gut, 2 nichts gekauft. sus: 0 zaehlt, 1 gleicher Anschluss (Admin entscheidet), 2 vom Admin abgelehnt */
declare(strict_types=1);
const DEAL_CATS = ['Waren', 'Dienste'];
function echt_on(): bool { return (bool)cfg('echt', false); }
function ensure_deals(): void {
  static $done = false; if ($done) return; $done = true;
  $pk = cfg('driver','mysql') !== 'sqlite' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  try { q('SELECT 1 FROM deals LIMIT 1')->fetch(); }
  catch (Throwable $e) {
    try { db()->exec("CREATE TABLE IF NOT EXISTS deals (id $pk, kind VARCHAR(6) NOT NULL, ad_id INT NOT NULL, seller_id INT NOT NULL, buyer_id INT NOT NULL, created INT NOT NULL, ans INT NOT NULL DEFAULT 0, ans_at INT NOT NULL DEFAULT 0, sus INT NOT NULL DEFAULT 0, sip VARCHAR(32), UNIQUE (seller_id, buyer_id, kind))"); }
    catch (Throwable $e2) { /* schon da */ }
  }
  foreach (['echt', 'renewed', 'resv', 'unseen'] as $c) {
    try { q("SELECT $c FROM ads LIMIT 1")->fetch(); }
    catch (Throwable $e) { try { db()->exec("ALTER TABLE ads ADD COLUMN $c INT NOT NULL DEFAULT 0"); } catch (Throwable $e2) { /* schon da */ } }
  }
}
/** Haben beide in diesem Chat geschrieben? */
function both_wrote(int $tid): bool { return (int)q('SELECT COUNT(DISTINCT sender_id) FROM messages WHERE thread_id=?', [$tid])->fetchColumn() >= 2; }
/** Oeffentliche Zahlen eines Verkaeufers */
function deal_stat(int $uid, string $kind): array {
  static $c = []; if (isset($c[$uid.$kind])) return $c[$uid.$kind]; ensure_deals();
  $r = q('SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN ans=1 THEN 1 ELSE 0 END),0) AS up FROM deals WHERE seller_id=? AND kind=? AND sus=0 AND ans IN (1,-1)', [$uid, $kind])->fetch();
  return $c[$uid.$kind] = ['n'=>(int)$r['n'], 'up'=>(int)$r['up']];
}
function deal_view(array $a, bool $own): array {
  ensure_deals(); $r = [];
  $s = q('SELECT verified, created FROM users WHERE id=?', [$a['user_id']])->fetch(); if (!$s || (int)$s['verified'] !== 1) return $own ? ['echt_on'=>!empty($a['echt'])] : [];
  if (in_array($a['cat'], DEAL_CATS, true)) { $r['deals'] = deal_stat((int)$a['user_id'], 'sale'); $r['since'] = date('Y-m', (int)$s['created']); }
  if ($a['cat'] === ADULT_CAT && echt_on() && !empty($a['echt'])) $r['echt'] = deal_stat((int)$a['user_id'], 'echt')['n'];
  return $r + ($own ? ['echt_on'=>!empty($a['echt'])] : []);
}
/** Was kann diese Person in diesem Chat gerade tun? */
function deal_thread(array $th, ?array $ad, bool $isB): array {
  ensure_deals(); if (!$ad) return [];
  $d = fn($k) => q('SELECT id, ans FROM deals WHERE seller_id=? AND buyer_id=? AND kind=?', [$th['seller_id'], $th['buyer_id'], $k])->fetch();
  if (in_array($ad['cat'], DEAL_CATS, true)) {
    $x = $d('sale');
    if ($isB) return $x && (int)$x['ans'] === 0 ? ['ask'=>(int)$x['id']] : [];
    return !$x && both_wrote((int)$th['id']) ? ['can_sale'=>true] : [];
  }
  if ($isB && $ad['cat'] === ADULT_CAT && echt_on() && !empty($ad['echt']) && !$d('echt') && both_wrote((int)$th['id'])) return ['can_echt'=>true];
  return [];
}
/* Reservieren: ads.resv 0 = frei, -1 = ohne Kontakt, sonst Nummer des Chats */
function resv_buyer(array $a): ?array { $r = (int)($a['resv'] ?? 0); return $r > 0 ? (q('SELECT * FROM threads WHERE id=? AND ad_id=?', [$r, $a['id']])->fetch() ?: null) : null; }
function resv_view(array $a, bool $own, ?int $viewer): array {
  if (empty($a['resv']) || !in_array($a['cat'], DEAL_CATS, true)) return [];
  $t = resv_buyer($a); $r = ['resv'=>true];
  if ($own && $t) $r['resv_nick'] = buyer_nick($t);
  if (!$own && $t && $viewer !== null && (int)$t['buyer_id'] === $viewer) $r['resv_me'] = true;
  return $r;
}
/** Dem Kontakt Bescheid geben; die vorige Mitteilung zu dieser Anzeige wird ersetzt */
function resv_tell(array $a, array $th, bool $on): void {
  $b = (int)$th['buyer_id']; q("DELETE FROM sysmsg WHERE user_id=? AND ref=? AND code IN ('rs_on','rs_off')", [$b, $a['id']]);
  q('INSERT INTO sysmsg (user_id,code,ref,created) VALUES (?,?,?,?)', [$b, $on ? 'rs_on' : 'rs_off', $a['id'], time()]);
  try {
    $T = ['de'=>['Reservierung aufgehoben','Für dich reserviert'], 'uk'=>['Резервування скасовано','Зарезервовано для тебе'], 'ru'=>['Бронь снята','Забронировано для тебя']]; $s = mb_substr(preg_replace('/\s+/u', ' ', $a['text']), 0, 70);
    if (push_to('user', $b, fn($l) => [$T[$l][$on ? 1 : 0], $s], './#t'.$th['id'], 'rs'.$a['id'])) return;
    $m = q('SELECT email, verified FROM users WHERE id=?', [$b])->fetch();
    if ($m && $m['email'] && (int)$m['verified'] === 1) send_mail($m['email'], $T['de'][$on ? 1 : 0].' auf '.cfg('site_name'), "„".$s."“\n\n".($on ? 'Der Verkäufer hat das für dich reserviert.' : 'Der Verkäufer hat die Reservierung für dich aufgehoben.')." Alles Weitere besprecht ihr im Chat:\n".cfg('site_url'));
  } catch (Throwable $e) { error_log('resv: '.$e->getMessage()); }
}
function act_reserve(): void {
  $u = need_user(); rate('resv', 60, 86400); ensure_deals(); $b = body(); $a = own_ad($u, (int)($b['id'] ?? 0)); $t = (int)($b['thread'] ?? 0);
  if (!in_array($a['cat'], DEAL_CATS, true)) fail('Das geht hier nicht.');
  $new = 0; $th = null;
  if (!empty($b['on'])) {
    $new = -1;
    if ($t > 0) { $th = my_thread($u, $t); if ((int)$th['ad_id'] !== (int)$a['id'] || (int)$th['seller_id'] !== (int)$u['id']) fail('Das geht hier nicht.'); $new = $t; }
  }
  $was = (int)($a['resv'] ?? 0); if ($was === $new) out(['ok'=>true]);
  $old = resv_buyer($a); q('UPDATE ads SET resv=? WHERE id=?', [$new, $a['id']]);
  if ($old) resv_tell($a, $old, false);
  if ($th) resv_tell($a, $th, true);
  out(['ok'=>true]);
}
function deal_sus(int $seller, int $buyer, ?string $sip): int {
  $i = fn($id) => q('SELECT ip_hash FROM users WHERE id=?', [$id])->fetchColumn();
  return array_intersect(array_filter([$sip, $i($seller)]), array_filter([ip_hash(), $i($buyer)])) ? 1 : 0;
}
/** Kontakte, an die eine eigene Anzeige verkauft worden sein kann */
function act_deal_list(): void {
  $u = need_user(); ensure_deals(); $a = own_ad($u, (int)(body()['id'] ?? 0)); $r = [];
  $all = !empty(body()['all']);   // zum Reservieren reicht es, dass der Kontakt geschrieben hat
  if (in_array($a['cat'], DEAL_CATS, true))
    foreach (q('SELECT * FROM threads WHERE ad_id=? AND seller_id=? ORDER BY last_msg DESC LIMIT 20', [$a['id'], $u['id']])->fetchAll() as $th)
      if ($all ? !(int)$th['del_s'] && !(int)$th['del_b'] : both_wrote((int)$th['id'])) $r[] = ['thread'=>(int)$th['id'], 'nick'=>buyer_nick($th)];
  out(['ok'=>true, 'contacts'=>$r, 'ver'=>(int)$u['verified'] === 1]);
}
function act_deal_mark(): void {
  $u = need_user(); rate('deal', 40, 86400); ensure_deals();
  $th = my_thread($u, (int)(body()['thread'] ?? 0)); $ad = q('SELECT * FROM ads WHERE id=?', [$th['ad_id']])->fetch();
  if ((int)$th['seller_id'] !== (int)$u['id'] || (int)$th['buyer_id'] === (int)$u['id'] || !$ad || !in_array($ad['cat'], DEAL_CATS, true)) fail('Das geht hier nicht.');
  if ((int)$u['verified'] !== 1) fail('Damit Verkäufe zählen, bestätige zuerst deine E-Mail im Profil.', 400, ['need_email'=>true]);
  if (!both_wrote((int)$th['id'])) fail('Dafür müsst ihr beide im Chat geschrieben haben.');
  try { q('INSERT INTO deals (kind,ad_id,seller_id,buyer_id,created,sip) VALUES (?,?,?,?,?,?)', ['sale', $ad['id'], $u['id'], $th['buyer_id'], time(), ip_hash()]); }
  catch (Throwable $e) { out(['ok'=>true, 'dup'=>true]); }
  $id = lastid(); $b = (int)$th['buyer_id'];
  q('INSERT INTO sysmsg (user_id,code,ref,created) VALUES (?,?,?,?)', [$b, 'deal', $id, time()]);
  try {
    $T = ['de'=>'Hat alles geklappt? 👍 👎', 'uk'=>'Усе пройшло добре? 👍 👎', 'ru'=>'Всё прошло хорошо? 👍 👎']; $s = mb_substr(preg_replace('/\s+/u', ' ', $ad['text']), 0, 70);
    if (!push_to('user', $b, fn($l) => [$T[$l], $s], './#chat', 'deal'.$id)) {
      $m = q('SELECT email, verified FROM users WHERE id=?', [$b])->fetch();
      if ($m && $m['email'] && (int)$m['verified'] === 1) send_mail($m['email'], 'Hat alles geklappt? '.cfg('site_name'), "„".$s."“\n\nDer Verkäufer hat angegeben, dass du das gekauft hast. Tippe im Chat auf Daumen hoch oder Daumen runter. Hast du nichts gekauft, kannst du das dort auch sagen:\n".cfg('site_url'));
    }
  } catch (Throwable $e) { error_log('deal: '.$e->getMessage()); }
  out(['ok'=>true]);
}
function act_deal_answer(): void {
  $u = need_user(); rate('deala', 60, 86400); ensure_deals(); $b = body(); $v = (string)($b['v'] ?? '');
  $d = q("SELECT * FROM deals WHERE id=? AND buyer_id=? AND kind='sale'", [(int)($b['id'] ?? 0), $u['id']])->fetch();
  $ans = ['up'=>1, 'down'=>-1, 'none'=>2][$v] ?? 0; if (!$d || !$ans) fail('Nicht gefunden.', 404);
  if ((int)$d['ans'] !== 0) { q("DELETE FROM sysmsg WHERE user_id=? AND code='deal' AND ref=?", [$u['id'], $d['id']]); out(['ok'=>true, 'dup'=>true]); }
  if ($ans !== 2 && (int)$u['verified'] !== 1) fail('Damit deine Stimme zählt, bestätige zuerst deine E-Mail im Profil.', 400, ['need_email'=>true]);
  q('UPDATE deals SET ans=?, ans_at=?, sus=? WHERE id=? AND ans=0', [$ans, time(), $ans === 2 ? 0 : deal_sus((int)$d['seller_id'], (int)$u['id'], $d['sip']), $d['id']]);
  q("DELETE FROM sysmsg WHERE user_id=? AND code='deal' AND ref=?", [$u['id'], $d['id']]); out(['ok'=>true]);
}
function act_echt(): void {
  $u = need_user(); rate('deal', 40, 86400); ensure_deals(); $th = my_thread($u, (int)(body()['thread'] ?? 0));
  $ad = q('SELECT * FROM ads WHERE id=?', [$th['ad_id']])->fetch() ?: null;
  if ((int)$th['buyer_id'] !== (int)$u['id'] || empty(deal_thread($th, $ad, true)['can_echt'])) fail('Das geht hier nicht.');
  if ((int)$u['verified'] !== 1) fail('Damit deine Stimme zählt, bestätige zuerst deine E-Mail im Profil.', 400, ['need_email'=>true]);
  try { q('INSERT INTO deals (kind,ad_id,seller_id,buyer_id,created,ans,ans_at,sus) VALUES (?,?,?,?,?,1,?,?)', ['echt', $ad['id'], $th['seller_id'], $u['id'], time(), time(), deal_sus((int)$th['seller_id'], (int)$u['id'], null)]); }
  catch (Throwable $e) { /* schon bestaetigt */ }
  out(['ok'=>true]);
}
function deals_merge(int $from, int $to): void {
  ensure_deals();
  foreach (['seller_id', 'buyer_id'] as $c) foreach (q("SELECT id FROM deals WHERE $c=?", [$from])->fetchAll(PDO::FETCH_COLUMN) as $id) { try { q("UPDATE deals SET $c=? WHERE id=?", [$to, $id]); } catch (Throwable $e) { q('DELETE FROM deals WHERE id=?', [$id]); } }
  q('DELETE FROM deals WHERE seller_id=buyer_id'); q("UPDATE sysmsg SET user_id=? WHERE user_id=? AND code IN ('deal','rs_on','rs_off')", [$to, $from]);
}
function deals_purge(int $now): void {
  ensure_deals(); q('DELETE FROM deals WHERE ans=0 AND created<?', [$now - 86400 * 90]); q('UPDATE deals SET sip=NULL WHERE created<?', [$now - 86400 * 30]);
}
