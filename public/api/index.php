<?php
declare(strict_types=1);
require __DIR__.'/lib.php';
$a = $_GET['a'] ?? '';
register_shutdown_function(fn() => load_note(is_string($a) ? $a : ''));
try {
  purge_safe();
  switch ($a) {
    case 'cities':  act_cities();
    case 'list':    act_list();
    case 'adult':   need_post(); act_adult();
    case 'me':      act_me();
    case 'post':    need_post(); act_post();
    case 'ai_text': need_post(); act_ai_text();
    case 'ai_voice': need_post(); act_ai_voice();
    case 'ad_delete': need_post(); act_ad_delete();
    case 'ad_renew':  need_post(); act_ad_renew();
    case 'reply':   need_post(); act_reply();
    case 'send':    need_post(); act_send();
    case 'threads': act_threads();
    case 'thread':  act_thread();
    case 'thread_delete': need_post(); act_thread_delete();
    case 'sys_seen': need_post(); act_sys_seen();
    case 'sys_delete': need_post(); act_sys_delete();
    case 'img':     act_img();
    case 'adimg':   act_adimg();
    case 'deal_list':   need_post(); act_deal_list();
    case 'deal_mark':   need_post(); act_deal_mark();
    case 'deal_answer': need_post(); act_deal_answer();
    case 'echt':        need_post(); act_echt();
    case 'reserve':     need_post(); act_reserve();
    case 'fav':     need_post(); act_fav();
    case 'view':    need_post(); act_view();
    case 'report':  need_post(); act_report();
    case 'email_start':  need_post(); act_email_start();
    case 'email_verify': need_post(); act_email_verify();
    case 'login_start':  need_post(); act_login_start();
    case 'login_verify': need_post(); act_login_verify();
    case 'logout':       need_post(); act_logout();
    case 'collage':      act_collage();
    case 'adm_act':      need_post(); act_adm_act();
    case 'push_key':     out(['ok'=>true, 'key'=>b64u(vapid()[1])]);
    case 'push_on':      need_post(); act_push_on();
    case 'push_off':     need_post(); act_push_off();
    default: fail('Unbekannte Aktion', 404);
  }
} catch (Throwable $e) {
  error_log('board api: '.$e->getMessage());
  fail(cfg('debug', false) ? $e->getMessage() : 'Serverfehler', 500);
}
function purge_safe(): void { try { purge(); } catch (Throwable $e) {} try { admin_flush(); } catch (Throwable $e) {} }
function ping_safe(int $ad, string $what): void { try { admin_ping($ad, $what); } catch (Throwable $e) { error_log('admin mail: '.$e->getMessage()); } }

function act_cities(): void {
  $c = [];
  foreach (CITIES as $n => $xy) $c[] = ['n'=>$n, 'lat'=>$xy[0], 'lng'=>$xy[1]];
  out(['ok'=>true, 'cities'=>$c, 'cats'=>CATS, 'tags'=>TAGS]);
}
function act_adult(): void {
  if (!adult_on()) adult_fail();
  $b = body(); $y = (int)($b['year'] ?? 0); $ok = !empty($b['confirm']);
  if (!$ok || $y < 1900 || $y > (int)date('Y') - 19) fail('Du musst mindestens 18 Jahre alt sein.', 403);
  adult_set(); out(['ok'=>true]);
}

/* ---------- Liste, Suche, automatischer Umkreis ---------- */
function act_list(): void {
  ensure_sub(); ensure_price();
  $u = user(false);
  $city = (string)($_GET['city'] ?? 'Berlin'); if (!loc($city)) $city = 'Berlin';
  $rawR = (string)($_GET['radius'] ?? 'auto');
  $cat = (string)($_GET['cat'] ?? '');
  $kind = (string)($_GET['kind'] ?? '');
  $nofin = !empty($_GET['nofin']);
  $qs = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60));
  $tag = (string)($_GET['tag'] ?? '');
  $ag = (string)($_GET['ag'] ?? ''); $aw = (string)($_GET['aw'] ?? '');
  if ($cat === ADULT_CAT && !adult_ok()) adult_fail();
  $sql = "SELECT * FROM ads WHERE status='ok' AND expires>?";
  $p = [time()];
  if ($cat !== '' && in_array($cat, CATS, true)) { $sql .= ' AND cat=?'; $p[] = $cat;
    $sb = (string)($_GET['sub'] ?? '');
    if (isset(SUBS[$cat][$sb])) { ensure_sub(); if ($sb === 'sonst') $sql .= " AND (sub='sonst' OR sub='')"; else { $sql .= ' AND sub=?'; $p[] = $sb; } }
  }
  elseif (!adult_ok()) { $sql .= ' AND cat<>?'; $p[] = ADULT_CAT; }  // "Alle" zeigt 18+ nur nach Bestätigung
  if (in_array($kind, ['biete','suche'], true) && $cat !== ADULT_CAT) { $sql .= ' AND kind=?'; $p[] = $kind; }
  if ($nofin) $sql .= ' AND (fin IS NULL OR fin=0)';
  if (in_array($tag, TAGS, true)) { $sql .= ' AND tags LIKE ?'; $p[] = '%,'.$tag.',%'; }
  if (in_array($ag, ['m','w','d'], true)) { $sql .= ' AND g=?'; $p[] = $ag; }
  if (in_array($aw, ['m','w','d'], true)) { $sql .= " AND (want=? OR want='alle' OR want IS NULL)"; $p[] = $aw; }
  $sql .= ' ORDER BY created DESC LIMIT 5000';
  $rows = q($sql, $p)->fetchAll();
  $cands = [];
  foreach ($rows as $r) {
    $mine = $u && (int)$r['user_id'] === (int)$u['id'];
    if ($qs !== '') {
      $hay = norm($r['nick'].' '.$r['text'].' '.$r['city'].' '.$r['cat'].' '.(SUBS[$r['cat']][$r['sub'] ?? ''] ?? '').' '.($r['tags'] ?? ''));
      if (!search_match($hay, $qs)) continue;
    }
    $cands[] = [$r, dist_km($city, $r['city']), $mine];
  }
  $steps = [10, 30, 50, 100, 300, 1000];
  $auto = ($rawR === 'auto' || $rawR === '');
  if ($auto) {
    $used = 1000;
    foreach ($steps as $s) {
      $n = 0; foreach ($cands as $c) if (!$c[2] && $c[1] <= $s) $n++;
      if ($n >= 5) { $used = $s; break; }
    }
  } else $used = max(5, min(1000, (int)$rawR));
  $res = array_values(array_filter($cands, fn($c) => $c[1] <= $used || ($c[2] && $qs === '')));
  $now = time(); $so = (string)($_GET['sort'] ?? 'new');
  $pr = fn($r) => ($r['sub'] ?? '') === 'schenk' ? 0 : (isset($r['price']) ? (int)$r['price'] : PHP_INT_MAX);   // ohne Preis: ans Ende
  $key = fn($c) => [(int)($c[0]['boost'] ?? 0) > $now ? 0 : 1, $so === 'near' ? $c[1] : ($so === 'cheap' ? $pr($c[0]) : 0), -(int)$c[0]['created'], -(int)$c[0]['id']];
  usort($res, fn($x, $y) => $key($x) <=> $key($y));
  $tot = count($res); $pages = max(1, (int)ceil($tot / PER_PAGE)); $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));   // nur die gezeigte Seite wird voll geladen
  $ads = array_map(fn($c) => ad_view($c[0], $city, $u ? (int)$u['id'] : null), array_slice($res, ($page - 1) * PER_PAGE, PER_PAGE));
  out(['ok'=>true,'ads'=>$ads,'total'=>$tot,'page'=>$page,'pages'=>$pages,'per'=>PER_PAGE,'adult'=>adult_ok(),'adult_on'=>adult_on(),'radius'=>$used,'auto'=>$auto,'widened'=>$auto && $used > 10]);
}

function unread_total(array $u): int {
  $n = 0;
  $rows = q('SELECT id, buyer_id, seen_b, seen_s, del_b, del_s FROM threads WHERE buyer_id=? OR seller_id=?', [$u['id'], $u['id']])->fetchAll();
  foreach ($rows as $r) {
    $isB = (int)$r['buyer_id'] === (int)$u['id'];
    if ($isB ? (int)$r['del_b'] : (int)$r['del_s']) continue;
    $n += (int)q('SELECT COUNT(*) FROM messages WHERE thread_id=? AND id>? AND sender_id<>?', [$r['id'], $isB ? $r['seen_b'] : $r['seen_s'], $u['id']])->fetchColumn();
  }
  $n += (int)q("SELECT COUNT(*) FROM sysmsg WHERE code NOT IN ('ad_ok','ad_ph') AND user_id=? AND seen=0", [$u['id']])->fetchColumn();
  return $n;
}
function act_me(): void {
  $u = user(false);
  if (!$u) out(['ok'=>true,'status'=>'anon','ads'=>[],'favs'=>[],'unread'=>0,'adult'=>adult_ok(),'ai'=>ai_prov(),'limits'=>['maxDays'=>3,'perDay'=>20]]);
  $ads = q("SELECT * FROM ads WHERE user_id=? AND expires>? AND status<>'del' ORDER BY created DESC", [$u['id'], time() - 86400*3])->fetchAll();
  out(['ok'=>true,'status'=>(int)$u['verified'] === 1 ? 'verified' : 'anon','email'=>$u['email'] ? preg_replace('/(^.).*(@.*$)/', '$1***$2', $u['email']) : null,
       'ads'=>array_map(fn($r) => ad_view($r, '', (int)$u['id']), $ads), 'favs'=>array_map(fn($r) => ad_view($r, '', (int)$u['id']), fav_ads((int)$u['id'])), 'adult'=>adult_ok(),
       'echt'=>echt_on(), 'ai'=>ai_prov(), 'trusted'=>trusted((int)$u['id']), 'limits'=>limits($u), 'unread'=>unread_total($u)]);
}
/** Gemerkte Anzeigen, die noch online sind */
function fav_ads(int $uid): array {
  ensure_fav();
  return q("SELECT a.* FROM favs f JOIN ads a ON a.id=f.ad_id WHERE f.user_id=? AND a.user_id<>? AND a.status='ok' AND a.expires>?".(adult_ok() ? '' : " AND a.cat<>'".ADULT_CAT."'").' ORDER BY f.created DESC, f.ad_id DESC LIMIT 100', [$uid, $uid, time()])->fetchAll();
}
function live_ad(int $id): array {
  $a = q("SELECT id, user_id, cat FROM ads WHERE id=? AND status='ok' AND expires>?", [$id, time()])->fetch();
  if (!$a || ($a['cat'] === ADULT_CAT && !adult_ok())) fail('Anzeige nicht gefunden.', 404);
  return $a;
}
function act_fav(): void {
  $u = need_user(); rate('fav', 200, 3600); ensure_fav(); $id = (int)(body()['id'] ?? 0);
  if (empty(body()['on'])) { q('DELETE FROM favs WHERE user_id=? AND ad_id=?', [$u['id'], $id]); out(['ok'=>true]); }
  $a = live_ad($id); if ((int)$a['user_id'] === (int)$u['id']) fail('Das ist deine eigene Anzeige.');
  try { q('INSERT INTO favs (user_id,ad_id,created) VALUES (?,?,?)', [$u['id'], $id, time()]); } catch (Throwable $e) { /* schon gemerkt */ }
  out(['ok'=>true]);
}
/** Aufruf zaehlen: pro Anschluss und Anzeige einmal am Tag, eigene nie. Gespeichert wird nur die Zahl */
function act_view(): void {
  ensure_fav(); $a = live_ad((int)(body()['id'] ?? 0)); $u = user(false);
  if (!$u || (int)$a['user_id'] !== (int)$u['id']) {
    $d = intdiv(time(), 86400);
    try { q('INSERT INTO rate (k,n,exp) VALUES (?,1,?)', ['v:'.$a['id'].':'.ip_hash().':'.$d, ($d + 2) * 86400]); q('UPDATE ads SET views=views+1 WHERE id=?', [$a['id']]); }
    catch (Throwable $e) { /* heute schon gezaehlt */ }
  }
  out(['ok'=>true]);
}
function limits(array $u): array {
  $v = (int)$u['verified'] === 1;
  return ['maxDays'=>$v ? 30 : 3, 'perDay'=>$v ? 50 : 20];
}

function bad_text(string $t, string $cat = ''): ?string {
  if (mb_strlen($t) < 15) return 'Der Text ist zu kurz (mindestens 15 Zeichen).';
  if (preg_match('~https?://|www\.|\.(de|com|net|org|ru|io|me)\b~iu', $t)) return 'Links sind in Anzeigen nicht erlaubt.';
  if (preg_match('/@\S/u', $t)) return 'Bitte keine Adressen oder Nutzernamen mit @ in der Anzeige. Nutze den Chat hier.';
  if (preg_match('/(\+?\d[\s\-\/().]*){8,}/u', $t)) return 'Bitte keine Telefonnummern in der Anzeige. Nutze den Chat hier.';
  $low = mb_strtolower($t);
  if ($cat === ADULT_CAT && preg_match('/\d\s*(€|eur\b|euro|,-)|(€|eur\b|euro)\s*\d/iu', $t)) return 'Im Bereich „Kennenlernen 18+“ sind keine Geldbeträge erlaubt.';
  if (preg_match('/armbrust|crossbow/u', $low) && !preg_match('/ab 18|18\+|volljährig|nur an erwachsene/u', $low)) return 'Armbrust: Bitte schreibe „nur ab 18“ in den Text.';
  if (preg_match('/defibrillator|\bdefi\b|\baed\b|herzschrittmacher|beatmungsger/u', $low) && !preg_match('/defekt|bastler|ersatzteil|geprüft|getestet|funktionstüchtig|funktionsfähig/u', str_replace(['ungeprüft', 'ungetestet'], '', $low))) return 'Medizingeräte: Bitte angeben, ob das Gerät defekt (nur Ersatzteile) oder geprüft ist.';
  if (($w = banned_word($t)) !== null) return 'Das geht hier nicht: „'.$w.'“. Verboten sind Drogen, Schusswaffen, Fälschungen, Diebesgut und Kontakte außerhalb der Seite.';
  // Zusaetzliche Woerter aus der config. Mehrdeutige (Gras, Signal, Pillen ...) entscheidet die Tabelle oben nach dem Zusammenhang
  $words = preg_split('/[^\p{L}\p{N}]+/u', $low, -1, PREG_SPLIT_NO_EMPTY);
  foreach (array_diff((array)cfg('badwords', []), ['gras','signal','pillen','hausbesuch','tg','wa']) as $w) if (in_array($w, $words, true)) return 'Das geht hier nicht: „'.$w.'“. Verboten sind Drogen, Schusswaffen, Fälschungen, Diebesgut und Kontakte außerhalb der Seite.';
  return null;
}

function act_post(): void {
  $u = need_user(); rate('post', 60, 3600);
  $b = body(); $lim = limits($u);
  $editId = (int)($b['edit_id'] ?? 0); $old = null;
  if ($editId) {
    $old = own_ad($u, $editId);
    // Wartet nur auf Freigabe: darf korrigiert werden. Gemeldet: gesperrt.
    $rep = $old['status'] === 'hidden' && q("SELECT 1 FROM reports WHERE ad_id=? AND status='open'", [$editId])->fetch();
    if ($old['status'] === 'del' || $rep || (int)$old['expires'] < time()) fail('Diese Anzeige kann nicht mehr bearbeitet werden.');
    if (($b['cat'] ?? '') !== $old['cat']) fail('Die Kategorie kann nicht geändert werden.');
  }
  $cat = (string)($b['cat'] ?? ''); if (!in_array($cat, CATS, true)) fail('Kategorie fehlt.');
  ensure_adphotos(); ensure_sub(); ensure_price();
  $sub = ''; if (isset(SUBS[$cat])) { $sub = (string)($b['sub'] ?? ''); if (!isset(SUBS[$cat][$sub])) fail('Bitte eine Unterkategorie wählen.'); }
  $price = null; $vb = 0;   // Preis nur bei Waren und Diensten
  if ($sub !== '' && $sub !== 'schenk') { $price = parse_price((string)($b['price'] ?? '')); if ($price === -1) fail('Der Preis stimmt nicht. Beispiel: 50 oder 49,90'); $vb = !empty($b['vb']) ? 1 : 0; }
  if ($cat === ADULT_CAT && !adult_ok()) adult_fail();
  if (empty($b['consent'])) fail('Bitte bestätige die Veröffentlichung.');
  $people = ($cat === ADULT_CAT || $cat === WALK_CAT);   // nur hier sind Angaben zur Person nötig
  $kind = in_array(($b['kind'] ?? ''), ['biete','suche'], true) ? $b['kind'] : 'biete';
  $g = ''; $want = null; $byear = 0; $tags = '';
  if ($people) {
    $g = (string)($b['g'] ?? ''); if (!in_array($g, ['m','w','d'], true)) fail('Bitte „Ich bin“ wählen.');
    $want = in_array(($b['want'] ?? ''), ['m','w','d','alle'], true) ? $b['want'] : null;
    if ($cat === ADULT_CAT && $want === null) fail('Bitte „Ich suche“ wählen.');
    $byear = (int)($b['byear'] ?? 0);
    if ($byear < 1920 || $byear > (int)date('Y') - 19) fail('Geburtsjahr nicht zulässig (nur Erwachsene).');
    $tl = array_values(array_unique(array_filter((array)($b['tags'] ?? []), fn($x) => is_string($x) && in_array($x, TAGS, true) && ($cat === ADULT_CAT || !in_array($x, TAGS18, true)))));
    if (count($tl) > 4) fail('Bitte höchstens 4 Merkmale wählen.');
    if ($tl) $tags = ','.implode(',', $tl).',';
    $kind = 'biete';
  }
  $city = (string)($b['city'] ?? ''); if (!loc($city)) fail('Bitte PLZ oder Ort eingeben und aus der Liste wählen.');
  $text = clean((string)($b['text'] ?? ''), 600);
  if ($m = bad_text($text, $cat)) fail($m);
  $sus = ($old && $old['text'] === $text) ? '' : (string)banned_word($text, SUSPECT);   // gleicher, schon gesehener Text wird nicht noch einmal geprueft
  $nick = clean((string)($b['nick'] ?? ''), 20);
  if (banned_word('xx '.$nick.' xx') !== null) fail('Bitte einen Spitznamen ohne verbotene Wörter wählen.');
  if ($nick === '' || !preg_match('/^[\p{L}\p{N} _\-.]{2,20}$/u', $nick)) fail('Bitte einen Spitznamen (2–20 Zeichen, keine Sonderzeichen).');
  $fin = null;
  if ($cat === ADULT_CAT) { if (!isset($b['fin'])) fail('Bitte „Finanzielles Interesse“ angeben.'); $fin = !empty($b['fin']) ? 1 : 0; }
  $mode = (string)($b['reply_mode'] ?? 'site'); if (!in_array($mode, ['site','mail'], true)) $mode = 'site';
  if ($mode === 'mail' && (int)$u['verified'] !== 1) fail('Für Antworten per E-Mail bitte zuerst die E-Mail bestätigen.', 400, ['need_email'=>true]);
  // Fotos: bestehende behalten (nur eigene), neue verarbeiten
  $keep = []; if ($old) { $own = q('SELECT id FROM adphotos WHERE ad_id=?', [$old['id']])->fetchAll(PDO::FETCH_COLUMN); $keep = array_values(array_intersect(array_map('intval', (array)($b['keep_photos'] ?? [])), array_map('intval', $own))); }
  $newp = array_values(array_filter((array)($b['photos'] ?? []), 'is_string'));
  if (count($keep) + count($newp) > MAX_PHOTOS) fail('Höchstens '.MAX_PHOTOS.' Fotos pro Anzeige.');
  $proc = [];
  foreach ($newp as $p64) { rate('adphoto', 400, 3600); $full = photo_process($p64); $proc[] = [base64_encode($full), base64_encode(photo_thumb($full))]; }
  $pending = $proc && ($cat === ADULT_CAT || $cat === WALK_CAT || (cfg('photo_premod', true) && !trusted((int)$u['id'])));
  if ($old) {
    $oid = (int)$old['id'];
    if ($old['status'] === 'ok' && empty($old['snap'])) snap_save($oid, false);   // erster Vergleichsstand
    if ($old['text'] !== $text || $old['price'] != $price || (int)q('SELECT COUNT(*) FROM adphotos WHERE ad_id=?', [$oid])->fetchColumn() > count($keep)) ev_save($oid, 'Stand vor Änderung durch den Nutzer', $keep);
    q('UPDATE ads SET nick=?,g=?,want=?,byear=?,city=?,text=?,fin=?,reply_mode=?,kind=?,tags=?,sub=?,price=?,vb=? WHERE id=?',
      [$nick,$g,$want,$byear,$city,$text,$fin,$mode,$kind,$tags,$sub,$price,$vb,$oid]);
    if ($keep) q('DELETE FROM adphotos WHERE ad_id=? AND id NOT IN ('.implode(',', $keep).')', [$oid]); else q('DELETE FROM adphotos WHERE ad_id=?', [$oid]);
    photo_order($keep, save_photos($oid, $proc, count($keep), !$pending), (array)($b['order'] ?? []));
    set_echt($oid, $cat, $b); $now = q('SELECT * FROM ads WHERE id=?', [$oid])->fetch(); $ch = ad_changes($now);
    q('UPDATE ads SET chg=? WHERE id=?', [$ch && $ch[2] ? time() : 0, $oid]);
    if ($sus !== '') { q("UPDATE ads SET status='hidden', sus=? WHERE id=?", [mb_substr($sus, 0, 60), $oid]); $pending = true; }
    if ($old['status'] === 'hidden') { q("UPDATE ads SET note='' WHERE id=?", [$oid]); $pending = true; }   // zurueckgegeben und korrigiert: wieder in die Warteschlange
    $nt = $old['text'] !== $text && $ch && $ch[2];   // neuer Text: Anzeige bleibt online, Admin bekommt Bescheid
    $np = $proc && !$pending; if ($np) q('UPDATE ads SET unseen=1 WHERE id=?', [$oid]);   // vertrauter Verkaeufer: Foto ist gleich online, der Admin sieht es trotzdem
    if ($pending || $nt || $np) ping_safe($oid, $sus !== '' ? 'VERDACHT („'.$sus.'“)' : ($old['status'] === 'hidden' ? 'Geänderte Anzeige' : ($pending ? ($nt ? 'Neues Foto und neuer Text' : 'Neues Foto in einer Anzeige') : ($np ? ($nt ? 'Neues Foto und neuer Text' : 'Neues Foto') : 'Text geändert'))));   // war sie online, bleibt sie online, nur die neuen Fotos warten
    out(['ok'=>true,'id'=>$oid,'pending'=>(bool)$pending,'online'=>$old['status'] === 'ok' && $sus === '', 'check'=>$sus !== '']);
  }
  $days = max(1, min((int)($b['days'] ?? 1), $lim['maxDays']));
  $today = q('SELECT COUNT(*) FROM ads WHERE user_id=? AND created>? AND status<>?', [$u['id'], time() - 86400, 'del'])->fetchColumn();
  if ((int)$today >= $lim['perDay']) fail('Du hast dein Tageslimit erreicht ('.$lim['perDay'].' Anzeige'.($lim['perDay']>1?'n':'').'/Tag). Mit bestätigter E-Mail sind mehr möglich.', 429);
  q('INSERT INTO ads (user_id,cat,nick,g,want,byear,city,text,fin,created,expires,status,reply_mode,ip_hash,consent,kind,tags,sub,price,vb) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?,?)',
    [$u['id'],$cat,$nick,$g,$want,$byear,$city,$text,$fin,time(),time()+86400*$days,$pending || $sus !== '' ? 'hidden' : 'ok',$mode,ip_hash(),$kind,$tags,$sub,$price,$vb]);
  $newId = lastid(); set_echt((int)$newId, $cat, $b); if ($sus !== '') q('UPDATE ads SET sus=? WHERE id=?', [mb_substr($sus, 0, 60), $newId]);
  if (!$pending && $sus === '') q('UPDATE ads SET unseen=1 WHERE id=?', [$newId]);
  photo_order([], save_photos($newId, $proc, 0, !$pending), (array)($b['order'] ?? [])); ping_safe((int)$newId, $sus !== '' ? 'VERDACHT („'.$sus.'“)' : 'Neue Anzeige');
  out(['ok'=>true,'id'=>$newId,'pending'=>$pending || $sus !== '','check'=>$sus !== '']);
}

/** Reihenfolge vom Nutzer: Zahlen = vorhandene Fotos, n0, n1 ... = neue. Das erste ist das Hauptfoto. */
function photo_order(array $keep, array $new, array $order): void {
  $ids = [];
  foreach ($order as $o) {
    $o = (string)(is_scalar($o) ? $o : '');
    if (preg_match('/^n(\d{1,2})$/', $o, $m)) { if (isset($new[(int)$m[1]])) $ids[] = $new[(int)$m[1]]; }
    elseif (in_array((int)$o, $keep, true)) $ids[] = (int)$o;
  }
  $ids = array_values(array_unique(array_merge($ids, $keep, $new)));
  foreach ($ids as $i => $id) q('UPDATE adphotos SET pos=? WHERE id=?', [$i, $id]);
}
function save_photos(int $adId, array $proc, int $start, bool $ok = false): array {
  $i = $start; $ids = [];
  foreach ($proc as $p) { q('INSERT INTO adphotos (ad_id,pos,data,thumb,created,ok) VALUES (?,?,?,?,?,?)', [$adId, $i++, $p[0], $p[1], time(), $ok ? 1 : 0]); $ids[] = (int)lastid(); }
  return $ids;
}
function act_adimg(): void {
  ensure_adphotos();
  $p = q('SELECT p.ok, p.data, p.thumb, a.status, a.expires, a.cat, a.user_id FROM adphotos p JOIN ads a ON a.id=p.ad_id WHERE p.id=?', [(int)($_GET['id'] ?? 0)])->fetch();
  if (!$p) { http_response_code(404); exit; }
  $u = user(false); $mine = $u && (int)$u['id'] === (int)$p['user_id'];
  $live = (int)$p['ok'] === 1 && $p['status'] === 'ok' && (int)$p['expires'] > time();
  if (!$mine && (!$live || ($p['cat'] === ADULT_CAT && !adult_ok()))) { http_response_code(404); exit; }
  header('Content-Type: image/jpeg'); header('X-Content-Type-Options: nosniff');
  header('Cache-Control: private, max-age=3600');
  echo base64_decode(!empty($_GET['t']) ? $p['thumb'] : $p['data']); exit;
}
function set_echt(int $id, string $cat, array $b): void { ensure_deals(); q('UPDATE ads SET echt=? WHERE id=?', [$cat === ADULT_CAT && echt_on() && !empty($b['echt']) ? 1 : 0, $id]); }
function own_ad(array $u, int $id): array {
  $r = q('SELECT * FROM ads WHERE id=? AND user_id=?', [$id, $u['id']])->fetch();
  if (!$r) fail('Anzeige nicht gefunden.', 404);
  return $r;
}
function act_ad_delete(): void {
  $u = need_user(); $r = own_ad($u, (int)(body()['id'] ?? 0));
  if ($r['status'] !== 'del') ev_save((int)$r['id'], 'Vom Nutzer gelöscht');   // nur bei offener Beschwerde
  q("UPDATE ads SET status='del' WHERE id=?", [$r['id']]); ensure_adphotos(); q('DELETE FROM adphotos WHERE ad_id=?', [$r['id']]); out(['ok'=>true]);
}
function act_ad_renew(): void {
  $u = need_user(); $r = own_ad($u, (int)(body()['id'] ?? 0));
  if ($r['status'] === 'hidden' || $r['status'] === 'del') fail('Diese Anzeige kann nicht verlängert werden.');
  $lim = limits($u); $days = max(1, min((int)(body()['days'] ?? 1), $lim['maxDays']));
  ensure_deals(); q('UPDATE ads SET expires=?, renewed=? WHERE id=?', [time()+86400*$days, time(), $r['id']]);   // Datum der Anzeige bleibt ehrlich das alte out(['ok'=>true]);
}

/* ---------- Chat ---------- */
/* Neue Nachricht: Push, wenn eingeschaltet, sonst E-Mail (hoechstens eine pro Stunde und Chat). Nie beides. */
function notify(int $uid, int $tid, string $col): void {
  $th = q('SELECT t.*, a.nick AS anick, a.text AS atext, a.cat AS acat FROM threads t LEFT JOIN ads a ON a.id=t.ad_id WHERE t.id=?', [$tid])->fetch(); if (!$th) return;
  $who = $col === 'notified_seller' ? buyer_nick($th) : (string)$th['anick'];
  $T = ['de'=>'Neue Nachricht von ', 'uk'=>'Нове повідомлення від ', 'ru'=>'Новое сообщение от '];
  $sub = $th['acat'] === ADULT_CAT ? '' : preg_replace('/\s+/u', ' ', (string)$th['atext']);   // 18+: nichts auf dem Sperrbildschirm verraten
  if (push_to('user', $uid, fn($l) => [$T[$l].$who, mb_substr($sub, 0, 70)], './#t'.$tid, 't'.$tid)) return;
  $u = q('SELECT email, verified FROM users WHERE id=?', [$uid])->fetch();
  if (!$u || !$u['email'] || (int)$u['verified'] !== 1) return;
  if ((int)$th[$col] > time() - 3600) return;
  q("UPDATE threads SET $col=? WHERE id=?", [time(), $tid]);
  send_mail($u['email'], 'Neue Nachricht auf '.cfg('site_name'),
    "Du hast eine neue Nachricht erhalten".($who !== '' ? " von $who" : '').".\nÖffne die Seite, um sie zu lesen: ".cfg('site_url')."\n\nDeine E-Mail-Adresse bleibt für andere verborgen.");
}
/* Knoepfe der Admin-Mitteilung: gueltig nur mit Unterschrift und nur, solange die Anzeige unveraendert ist */
function adm_ad(string $kind, string $t): ?array {
  ensure_adphotos(); ensure_sub(); ensure_price();
  $x = adm_open($t); if ($x === null || strpos($x, $kind.'-') !== 0) return null;
  $a = q('SELECT * FROM ads WHERE id=?', [(int)substr($x, strlen($kind) + 1)])->fetch();
  return $a && ($kind !== 'act' || ad_mark($a) === substr($x, strlen($kind) + 1)) ? $a : null;
}
function act_adm_act(): void {
  rate('admact', 120, 3600); $b = body(); $a = adm_ad('act', (string)($b['k'] ?? ''));
  if (!$a) fail('Die Anzeige wurde inzwischen geändert oder schon erledigt. Antippen zum Ansehen.', 409);
  if (($b['do'] ?? '') === 'ok') { $rp = n_rep((int)$a['id']); approve_ad((int)$a['id'], (int)explode('-', ad_mark($a))[1]); out(['ok'=>true, 'msg'=>$rp ? '✓ In Ordnung, ist online' : '✓ Erlaubt, ist online']); }
  if (($b['do'] ?? '') === 'no' && ($a['status'] === 'hidden' || text_new($a) || n_rep((int)$a['id']) || !empty($a['unseen']))) { return_ad((int)$a['id'], ''); out(['ok'=>true, 'msg'=>$a['status'] === 'hidden' ? '✕ Abgelehnt, bleibt unsichtbar' : '✕ Abgelehnt, nicht mehr sichtbar']); }
  fail('Unbekannte Aktion', 400);
}
/* Alle zu pruefenden Fotos in einem Bild (2:1), damit nichts ungesehen freigegeben wird */
function act_collage(): void {
  $t = (string)($_GET['t'] ?? ''); $a = adm_ad('pic', $t); $all = false; if (!$a) { $a = adm_ad('rep', $t); $all = true; }   // rep: Beschwerde, dann alle Fotos
  if (!$a) { http_response_code(404); exit; }
  $p = q('SELECT thumb FROM adphotos WHERE ad_id=?'.($a['status'] === 'ok' && !$all ? ' AND ok=0' : '').' ORDER BY pos, id LIMIT 10', [$a['id']])->fetchAll(PDO::FETCH_COLUMN);
  $n = count($p); if (!$n) { http_response_code(404); exit; }
  $c = $n <= 1 ? 1 : ($n <= 2 ? 2 : ($n <= 3 ? 3 : ($n <= 4 ? 4 : ($n <= 6 ? 3 : ($n <= 8 ? 4 : 5))))); $r = (int)ceil($n / $c); $W = 1024; $H = 512;
  $im = imagecreatetruecolor($W, $H); imagefill($im, 0, 0, imagecolorallocate($im, 30, 34, 44)); $cw = $W / $c; $ch = $H / $r;
  foreach ($p as $i => $d) {
    $s = @imagecreatefromstring(base64_decode($d)); if (!$s) continue; $w = imagesx($s); $h = imagesy($s); $k = min(($cw - 6) / $w, ($ch - 6) / $h);
    imagecopyresampled($im, $s, (int)(($i % $c) * $cw + ($cw - $w * $k) / 2), (int)(intdiv($i, $c) * $ch + ($ch - $h * $k) / 2), 0, 0, (int)($w * $k), (int)($h * $k), $w, $h); imagedestroy($s);
  }
  header('Content-Type: image/jpeg'); header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff'); imagejpeg($im, null, 82); exit;
}
function act_push_on(): void {
  $u = need_user(); rate('push', 60, 3600);
  if (!push_save('user', (int)$u['id'], body())) fail('Mitteilungen gehen in diesem Browser leider nicht.');
  $old = q("SELECT id FROM push WHERE kind='user' AND user_id=? ORDER BY id DESC LIMIT 100", [$u['id']])->fetchAll(PDO::FETCH_COLUMN);
  foreach (array_slice($old, 8) as $id) q('DELETE FROM push WHERE id=?', [$id]);
  out(['ok'=>true]);
}
function act_push_off(): void { push_drop('user', (string)(body()['endpoint'] ?? '')); out(['ok'=>true]); }
/** Text und/oder Foto aus dem Request. Gibt [text, jpegBinaryOderNull] zurueck. */
function chat_payload(): array {
  $b = body();
  $t = clean((string)($b['text'] ?? ''), 800);
  $img = null;
  if (!empty($b['photo']) && is_string($b['photo'])) { rate('photo', 20, 3600); $img = photo_process($b['photo']); }
  if ($t === '' && $img === null) fail('Nachricht ist leer.');
  return [$t, $img];
}
function add_message(array $th, int $uid, string $t, ?string $img): void {
  $pid = null;
  if ($img !== null) { q('INSERT INTO photos (thread_id,user_id,data,created) VALUES (?,?,?,?)', [$th['id'], $uid, base64_encode($img), time()]); $pid = lastid(); }
  q('INSERT INTO messages (thread_id,sender_id,text,created,photo_id) VALUES (?,?,?,?,?)', [$th['id'], $uid, $t, time(), $pid]);
  $mid = lastid();
  q('UPDATE threads SET last_msg=? WHERE id=?', [time(), $th['id']]);
  // eigene Nachricht gilt als gelesen
  $col = (int)$th['buyer_id'] === $uid ? 'seen_b' : 'seen_s';
  q("UPDATE threads SET $col=? WHERE id=?", [$mid, $th['id']]);
}

function act_reply(): void {
  $u = need_user(); rate('reply', 30, 3600);
  $id = (int)(body()['ad_id'] ?? 0);
  $ad = q("SELECT * FROM ads WHERE id=? AND status='ok' AND expires>?", [$id, time()])->fetch();
  if (!$ad) fail('Anzeige nicht mehr verfügbar.', 404);
  if ((int)$ad['user_id'] === (int)$u['id']) fail('Das ist deine eigene Anzeige.');
  if ($ad['cat'] === ADULT_CAT && !adult_ok()) adult_fail();
  [$t, $img] = chat_payload();
  $th = q('SELECT * FROM threads WHERE ad_id=? AND buyer_id=?', [$id, $u['id']])->fetch();
  if (!$th) {
    q('INSERT INTO threads (ad_id,buyer_id,seller_id,created,last_msg) VALUES (?,?,?,?,?)', [$id,$u['id'],$ad['user_id'],time(),time()]);
    $th = q('SELECT * FROM threads WHERE id=?', [lastid()])->fetch();
    buyer_nick($th, clean(trim((string)(body()['nick'] ?? '')), 20));
    $th = q('SELECT * FROM threads WHERE id=?', [$th['id']])->fetch();
  } else {
    if ((int)$th['del_s']) fail('Der Kontakt hat den Chat gelöscht.', 409);
    if ((int)$th['del_b']) q('UPDATE threads SET del_b=0 WHERE id=?', [$th['id']]);
  }
  add_message($th, (int)$u['id'], $t, $img);
  notify((int)$ad['user_id'], (int)$th['id'], 'notified_seller');
  out(['ok'=>true,'thread'=>(int)$th['id']]);
}
function my_thread(array $u, int $tid): array {
  $th = q('SELECT * FROM threads WHERE id=? AND (buyer_id=? OR seller_id=?)', [$tid, $u['id'], $u['id']])->fetch();
  if (!$th) fail('Chat nicht gefunden.', 404);
  return $th;
}
function act_send(): void {
  $u = need_user(); rate('send', 120, 3600);
  $th = my_thread($u, (int)(body()['thread'] ?? 0));
  $isB = (int)$th['buyer_id'] === (int)$u['id'];
  if ($isB ? (int)$th['del_s'] : (int)$th['del_b']) fail('Der Kontakt hat den Chat gelöscht.', 409);
  if ($isB ? (int)$th['del_b'] : (int)$th['del_s']) q('UPDATE threads SET '.($isB ? 'del_b' : 'del_s').'=0 WHERE id=?', [$th['id']]);
  [$t, $img] = chat_payload();
  add_message($th, (int)$u['id'], $t, $img);
  $other = $isB ? (int)$th['seller_id'] : (int)$th['buyer_id'];
  notify($other, (int)$th['id'], $isB ? 'notified_seller' : 'notified_buyer');
  out(['ok'=>true]);
}
function act_threads(): void {
  $u = user(false); if (!$u) out(['ok'=>true,'threads'=>[],'system'=>[],'unread'=>0]);
  $uid = (int)$u['id'];
  $rows = q('SELECT t.*, a.nick, a.text AS adtext, a.cat AS adcat, a.status AS adstatus FROM threads t JOIN ads a ON a.id=t.ad_id WHERE (t.buyer_id=? AND t.del_b=0) OR (t.seller_id=? AND t.del_s=0) ORDER BY t.last_msg DESC LIMIT 100', [$uid, $uid])->fetchAll();
  $res = []; $tot = 0;
  foreach ($rows as $r) {
    $isB = (int)$r['buyer_id'] === $uid;
    $seen = $isB ? (int)$r['seen_b'] : (int)$r['seen_s'];
    $last = q('SELECT text, sender_id, photo_id FROM messages WHERE thread_id=? ORDER BY id DESC LIMIT 1', [$r['id']])->fetch();
    $unread = (int)q('SELECT COUNT(*) FROM messages WHERE thread_id=? AND id>? AND sender_id<>?', [$r['id'], $seen, $uid])->fetchColumn();
    $tot += $unread;
    $res[] = ['id'=>(int)$r['id'],'ad_id'=>(int)$r['ad_id'],'title'=>mb_substr($r['adtext'], 0, 60),'cat'=>$r['adcat'],'nick'=>$isB ? $r['nick'] : buyer_nick($r),
      'last'=>$last ? mb_substr($last['text'], 0, 80) : '','photo'=>$last && $last['photo_id'] !== null,'mine_last'=>$last && (int)$last['sender_id'] === $uid,
      't'=>(int)$r['last_msg'],'role'=>$isB ? 'buyer' : 'seller','unread'=>$unread,'gone'=>(bool)($isB ? (int)$r['del_s'] : (int)$r['del_b'])];
  }
  ensure_adphotos();
  $sys = q("SELECT id, code, ref, created, seen, txt FROM sysmsg WHERE code NOT IN ('ad_ok','ad_ph') AND user_id=? ORDER BY id DESC LIMIT 30", [$uid])->fetchAll();
  $su = 0; foreach ($sys as $s) if (!(int)$s['seen']) $su++;
  out(['ok'=>true,'threads'=>$res,'system'=>array_map(fn($s) => ['id'=>(int)$s['id'],'code'=>$s['code'],'txt'=>$s['txt'],'ref'=>(int)$s['ref'],'title'=>$s['code'] === 'deal' ? mb_substr((string)q('SELECT a.text FROM deals d JOIN ads a ON a.id=d.ad_id WHERE d.id=? AND d.buyer_id=?', [$s['ref'], $uid])->fetchColumn(), 0, 60) : (strpos($s['code'], 'rs_') === 0 ? mb_substr((string)q('SELECT text FROM ads WHERE id=?', [$s['ref']])->fetchColumn(), 0, 60) : (strpos($s['code'], 'ad_') === 0 ? mb_substr((string)q('SELECT text FROM ads WHERE id=? AND user_id=?', [$s['ref'], $uid])->fetchColumn(), 0, 60) : '')),'t'=>(int)$s['created'],'seen'=>(bool)(int)$s['seen']], $sys),
       'unread'=>$tot + $su,'unread_chat'=>$tot,'unread_sys'=>$su]);
}
function act_thread(): void {
  $u = need_user(); $th = my_thread($u, (int)($_GET['id'] ?? 0));
  $uid = (int)$u['id']; $isB = (int)$th['buyer_id'] === $uid;
  $after = (int)($_GET['after'] ?? 0);
  $ms = q('SELECT id, sender_id, text, created, photo_id FROM messages WHERE thread_id=? AND id>? ORDER BY id LIMIT 500', [$th['id'], $after])->fetchAll();
  ensure_sub(); ensure_price(); ensure_deals();
  $ad = q('SELECT id, nick, text, cat, kind, status, sub, price, vb, echt, resv FROM ads WHERE id=?', [$th['ad_id']])->fetch();
  if ($ad) { $ad['price'] = $ad['price'] === null ? null : (int)$ad['price']; $ad['vb'] = (bool)(int)$ad['vb']; $rs = (int)$ad['resv']; $ad['resv'] = $rs !== 0; $ad['resv_here'] = $rs === (int)$th['id']; }
  $out = [];
  foreach ($ms as $m) {
    $ph = null; $gone = false;
    if ($m['photo_id'] !== null) {
      $ex = q('SELECT 1 FROM photos WHERE id=?', [$m['photo_id']])->fetch();
      if ($ex) $ph = (int)$m['photo_id']; else $gone = true;
    }
    $out[] = ['id'=>(int)$m['id'],'mine'=>(int)$m['sender_id'] === $uid,'text'=>$m['text'],'t'=>(int)$m['created'],'photo'=>$ph,'photo_gone'=>$gone];
  }
  if ($ms) {
    $max = (int)end($ms)['id'];
    q('UPDATE threads SET '.($isB ? 'seen_b' : 'seen_s').'=? WHERE id=? AND '.($isB ? 'seen_b' : 'seen_s').'<?', [$max, $th['id'], $max]);
  }
  out(['ok'=>true,'ad'=>$ad,'bnick'=>buyer_nick($th),'role'=>$isB ? 'buyer' : 'seller','gone'=>(bool)($isB ? (int)$th['del_s'] : (int)$th['del_b']),'messages'=>$out] + deal_thread($th, $ad ?: null, $isB));
}
function act_thread_delete(): void {
  $u = need_user(); $th = my_thread($u, (int)(body()['thread'] ?? 0));
  $isB = (int)$th['buyer_id'] === (int)$u['id'];
  q('UPDATE threads SET '.($isB ? 'del_b' : 'del_s').'=1 WHERE id=?', [$th['id']]);
  $th = q('SELECT * FROM threads WHERE id=?', [$th['id']])->fetch();
  if ((int)$th['del_b'] && (int)$th['del_s']) {      // beide haben geloescht: wirklich entfernen (Belege einer Meldung bleiben)
    q('DELETE FROM photos WHERE thread_id=? AND keep=0', [$th['id']]);
    if (!(int)q('SELECT COUNT(*) FROM photos WHERE thread_id=?', [$th['id']])->fetchColumn()) {
      q('DELETE FROM messages WHERE thread_id=?', [$th['id']]); q('DELETE FROM threads WHERE id=?', [$th['id']]);
    }
  }
  out(['ok'=>true]);
}
function act_sys_delete(): void {
  $u = need_user(); q('DELETE FROM sysmsg WHERE id=? AND user_id=?', [(int)(body()['id'] ?? 0), $u['id']]); out(['ok'=>true]);
}
function act_sys_seen(): void {
  $u = need_user(); q('UPDATE sysmsg SET seen=1 WHERE user_id=?', [$u['id']]); out(['ok'=>true]);
}
function act_img(): void {
  $u = user(false); if (!$u) fail('Chat nicht gefunden.', 404);
  $p = q('SELECT p.data FROM photos p JOIN threads t ON t.id=p.thread_id WHERE p.id=? AND (t.buyer_id=? OR t.seller_id=?)', [(int)($_GET['id'] ?? 0), $u['id'], $u['id']])->fetch();
  if (!$p) { http_response_code(404); exit; }
  header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=86400'); header('X-Content-Type-Options: nosniff');
  echo base64_decode($p['data']); exit;
}

/* ---------- Meldungen ---------- */
function act_report(): void {
  $u = need_user(); rate('report', 20, 3600);
  $b = body(); $id = (int)($b['ad_id'] ?? 0);
  $ad = q('SELECT * FROM ads WHERE id=?', [$id])->fetch(); if (!$ad) fail('Anzeige nicht gefunden.', 404);
  $reason = (string)($b['reason'] ?? ''); if (!in_array($reason, REASONS, true)) fail('Bitte einen Grund wählen.');
  $ev = '';
  if (!empty($b['thread'])) {
    $th = my_thread($u, (int)$b['thread']);
    $ids = array_map('intval', (array)($b['messages'] ?? []));
    if ($ids) {
      $in = implode(',', array_fill(0, count($ids), '?'));
      $ms = q("SELECT sender_id, text, photo_id FROM messages WHERE thread_id=? AND id IN ($in) ORDER BY id", array_merge([$th['id']], $ids))->fetchAll();
      foreach ($ms as $m) {
        $who = (int)$m['sender_id'] === (int)$u['id'] ? 'Melder: ' : 'Gegenüber: ';
        if ($m['photo_id'] !== null) { q('UPDATE photos SET keep=1 WHERE id=?', [$m['photo_id']]); $ev .= $who.'[Foto #'.(int)$m['photo_id'].']'."\n"; }
        if ($m['text'] !== '') $ev .= $who.$m['text']."\n";
      }
    }
  }
  try { q('INSERT INTO reports (ad_id,reporter_id,reason,evidence,created) VALUES (?,?,?,?,?)', [$id,$u['id'],$reason,mb_substr($ev, 0, 4000),time()]); }
  catch (Throwable $e) { out(['ok'=>true,'dup'=>true]); }
  $n = (int)q("SELECT COUNT(DISTINCT reporter_id) FROM reports WHERE ad_id=? AND status='open'", [$id])->fetchColumn();
  $hidden = false;
  if ($n >= (int)cfg('report_threshold', 3) && $ad['status'] === 'ok') {
    q("UPDATE ads SET status='hidden' WHERE id=?", [$id]); $hidden = true;
    q('INSERT INTO sysmsg (user_id,code,ref,created) VALUES (?,?,?,?)', [$ad['user_id'], 'ad_hidden', $id, time()]);
  }
  ping_safe($id, 'MELDUNG ('.$reason.')');
  out(['ok'=>true,'hidden'=>$hidden]);
}

/* ---------- E-Mail bestätigen ---------- */
function act_email_start(): void {
  $u = need_user(); rate('email', 12, 3600);
  $e = mb_strtolower((string)preg_replace('/[\s\x{200B}-\x{200D}\x{FEFF}<>"\']+/u', '', (string)(body()['email'] ?? '')));
  if (!filter_var($e, FILTER_VALIDATE_EMAIL) || mb_strlen($e) > 190) fail('Bitte eine gültige E-Mail-Adresse eingeben.');
  $code = (string)random_int(100000, 999999);
  q('DELETE FROM codes WHERE user_id=?', [$u['id']]);
  q('INSERT INTO codes (user_id,email,code_hash,exp) VALUES (?,?,?,?)', [$u['id'],$e,hash('sha256', $code.cfg('salt','x')),time()+900]);
  if (!send_mail($e, $code.' ist dein Code für '.cfg('site_name'), "Dein Bestätigungscode: $code\nEr gilt 15 Minuten.")) fail('Die E-Mail konnte nicht gesendet werden. Bitte später noch einmal versuchen.', 503);
  $r = ['ok'=>true]; if (cfg('debug', false)) $r['debug_code'] = $code;
  out($r);
}
/* Anzeigen und Chats eines anonymen Browsers in das bestehende Konto uebernehmen */
function merge_user(int $from, int $to): void {
  ensure_push(); q("UPDATE push SET user_id=? WHERE user_id=? AND kind='user'", [$to, $from]);
  ensure_trust(); $tr = (int)q('SELECT trust FROM users WHERE id=?', [$from])->fetchColumn();
  if ($tr) { q('UPDATE users SET trust=trust+? WHERE id=?', [$tr, $to]); q('UPDATE users SET trust=0 WHERE id=?', [$from]); }
  q('UPDATE ads SET user_id=? WHERE user_id=?', [$to, $from]); deals_merge($from, $to); ensure_fav();
  foreach (q('SELECT ad_id FROM favs WHERE user_id=?', [$from])->fetchAll(PDO::FETCH_COLUMN) as $f) { try { q('UPDATE favs SET user_id=? WHERE user_id=? AND ad_id=?', [$to, $from, $f]); } catch (Throwable $e) { /* im Konto schon gemerkt */ } }
  q('DELETE FROM favs WHERE user_id=? OR (user_id=? AND ad_id IN (SELECT id FROM ads WHERE user_id=?))', [$from, $to, $to]);
  foreach (q('SELECT id, buyer_id, seller_id FROM threads WHERE buyer_id=? OR seller_id=?', [$from, $from])->fetchAll() as $th) {
    $col = (int)$th['buyer_id'] === $from ? 'buyer_id' : 'seller_id';
    $other = (int)($col === 'buyer_id' ? $th['seller_id'] : $th['buyer_id']);
    if ($other === $to) continue;   // Chat mit sich selbst bleibt, wie er ist
    try {
      q("UPDATE threads SET $col=? WHERE id=?", [$to, $th['id']]);
      q('UPDATE messages SET sender_id=? WHERE thread_id=? AND sender_id=?', [$to, $th['id'], $from]);
      q('UPDATE photos SET user_id=? WHERE thread_id=? AND user_id=?', [$to, $th['id'], $from]);
    } catch (Throwable $e) { /* Chat zu dieser Anzeige gibt es im Konto schon */ }
  }
}
function act_email_verify(): void {
  $u = need_user(); rate('everify', 15, 3600);
  $code = preg_replace('/\D/', '', (string)(body()['code'] ?? ''));
  $c = q('SELECT * FROM codes WHERE user_id=? AND exp>?', [$u['id'], time()])->fetch();
  if (!$c || (int)$c['tries'] >= 5) fail('Code abgelaufen. Bitte neu anfordern.');
  q('UPDATE codes SET tries=tries+1 WHERE id=?', [$c['id']]);
  if (!hash_equals($c['code_hash'], hash('sha256', $code.cfg('salt','x')))) fail('Falscher Code.');
  $eh = hash('sha256', $c['email'].cfg('salt','x'));
  $ex = q('SELECT * FROM users WHERE email_hash=? AND verified=1 AND id<>?', [$eh, $u['id']])->fetch();
  if ($ex) {   // Adresse hat schon ein Konto: der Code beweist, dass es dieselbe Person ist -> anmelden und Anonymes mitnehmen
    if ((int)$u['verified'] === 1) fail('Diese E-Mail gehört schon zu einem anderen Konto. Bitte zuerst abmelden.');
    if (banned($ex)) fail('Du bist gesperrt. Wenn du das für einen Fehler hältst, schreibe an die Adresse im Impressum.', 403);
    merge_user((int)$u['id'], (int)$ex['id']);
    q('DELETE FROM codes WHERE user_id=?', [$u['id']]);
    $t = bin2hex(random_bytes(32));
    q('INSERT INTO sessions (user_id, token_hash, created) VALUES (?,?,?)', [$ex['id'], hash('sha256', $t), time()]);
    cookie_set('iid', $t, 400);
    out(['ok'=>true]);
  }
  q('UPDATE users SET email=?, email_hash=?, verified=1 WHERE id=?', [$c['email'], $eh, $u['id']]);
  q('DELETE FROM codes WHERE user_id=?', [$u['id']]);
  out(['ok'=>true]);
}

/* ---------- Anmelden mit E-Mail-Code (optional, ohne Passwort) ---------- */
function act_login_start(): void {
  rate('login', 6, 3600);
  $e = mb_strtolower(trim((string)(body()['email'] ?? '')));
  if (!filter_var($e, FILTER_VALIDATE_EMAIL) || mb_strlen($e) > 190) fail('Bitte eine gültige E-Mail-Adresse eingeben.');
  $eh = hash('sha256', $e.cfg('salt','x'));
  $r = ['ok'=>true];
  $u = q('SELECT id FROM users WHERE email_hash=? AND verified=1', [$eh])->fetch();
  if ($u) {
    $code = (string)random_int(100000, 999999);
    q('DELETE FROM logincodes WHERE email_hash=?', [$eh]);
    q('INSERT INTO logincodes (email_hash,code_hash,exp) VALUES (?,?,?)', [$eh, hash('sha256', $code.cfg('salt','x')), time()+900]);
    send_mail($e, $code.' ist dein Anmelde-Code für '.cfg('site_name'), "Dein Code zum Anmelden: $code\nEr gilt 15 Minuten.\nWenn du das nicht warst, ignoriere diese E-Mail.");
    if (cfg('debug', false)) $r['debug_code'] = $code;
  }
  out($r); // gleiche Antwort, egal ob es ein Konto gibt (kein Ausspähen von Adressen)
}
function act_login_verify(): void {
  rate('loginv', 15, 3600);
  $b = body();
  $e = mb_strtolower(trim((string)($b['email'] ?? '')));
  $code = preg_replace('/\D/', '', (string)($b['code'] ?? ''));
  $eh = hash('sha256', $e.cfg('salt','x'));
  $c = q('SELECT * FROM logincodes WHERE email_hash=? AND exp>?', [$eh, time()])->fetch();
  if (!$c || (int)$c['tries'] >= 5) fail('Code abgelaufen. Bitte neu anfordern.');
  q('UPDATE logincodes SET tries=tries+1 WHERE id=?', [$c['id']]);
  if (!hash_equals($c['code_hash'], hash('sha256', $code.cfg('salt','x')))) fail('Falscher Code.');
  $u = q('SELECT * FROM users WHERE email_hash=? AND verified=1', [$eh])->fetch();
  if (!$u) fail('Code abgelaufen. Bitte neu anfordern.');
  if (banned($u)) fail('Du bist gesperrt. Wenn du das für einen Fehler hältst, schreibe an die Adresse im Impressum.', 403);
  $t = bin2hex(random_bytes(32));
  q('INSERT INTO sessions (user_id, token_hash, created) VALUES (?,?,?)', [$u['id'], hash('sha256', $t), time()]);
  q('DELETE FROM logincodes WHERE email_hash=?', [$eh]);
  cookie_set('iid', $t, 400);
  out(['ok'=>true]);
}
function act_logout(): void {
  $t = $_COOKIE['iid'] ?? '';
  if (preg_match('/^[a-f0-9]{64}$/', $t)) q('DELETE FROM sessions WHERE token_hash=?', [hash('sha256', $t)]);
  setcookie('iid', '', ['expires'=>time()-3600, 'path'=>'/', 'httponly'=>true, 'samesite'=>'Lax', 'secure'=>!empty($_SERVER['HTTPS'])]);
  unset($_COOKIE['iid']);
  out(['ok'=>true]);
}
