<?php
declare(strict_types=1);
date_default_timezone_set('Europe/Berlin');
mb_internal_encoding('UTF-8');
$GLOBALS['cfg'] = require __DIR__.'/config.php';
function cfg(string $k, $d = null) { return $GLOBALS['cfg'][$k] ?? $d; }

require_once __DIR__.'/push.php';
require_once __DIR__.'/words.php';
require_once __DIR__.'/deals.php';
require_once __DIR__.'/ki.php';
require_once __DIR__.'/health.php';
require_once __DIR__.'/evid.php';
const CATS = ['Waren','Dienste','Spaziergang & Treffen','Kennenlernen 18+'];
const PER_PAGE = 20;
const ADULT_CAT = 'Kennenlernen 18+';
const WALK_CAT = 'Spaziergang & Treffen';
const TAGS18 = ['fetisch','paare','massage','freundschaft','einmalig'];   // nur im 18+-Bereich
const TAGS = ['fetisch','paare','massage','freundschaft','einmalig','beziehung','nurchat','spaziergang','ausgehen','ichsahdich'];
const REASONS = ['Fordert Geld','Betrug / Fake','Minderjährig','Gestohlene Fotos / Daten','Beleidigung / Drohung / Mobbing','Anderes'];
const CITIES = [
 'Berlin'=>[52.520,13.405],'Hamburg'=>[53.551,9.994],'München'=>[48.137,11.575],'Köln'=>[50.938,6.960],
 'Frankfurt am Main'=>[50.110,8.682],'Stuttgart'=>[48.775,9.182],'Düsseldorf'=>[51.228,6.774],'Leipzig'=>[51.340,12.375],
 'Dortmund'=>[51.514,7.468],'Essen'=>[51.456,7.012],'Bremen'=>[53.079,8.802],'Dresden'=>[51.050,13.738],
 'Hannover'=>[52.375,9.732],'Nürnberg'=>[49.452,11.077],'Duisburg'=>[51.435,6.763],'Bochum'=>[51.482,7.216],
 'Wuppertal'=>[51.256,7.150],'Bielefeld'=>[52.021,8.533],'Bonn'=>[50.737,7.098],'Münster'=>[51.961,7.629],
 'Paderborn'=>[51.719,8.754],'Detmold'=>[51.936,8.873],'Horn-Bad Meinberg'=>[51.884,8.973],'Karlsruhe'=>[49.007,8.404],
 'Mannheim'=>[49.489,8.467],'Augsburg'=>[48.370,10.898],'Wiesbaden'=>[50.083,8.240],'Mainz'=>[49.999,8.274],
 'Kassel'=>[51.312,9.480],'Kiel'=>[54.323,10.123],'Rostock'=>[54.092,12.099],'Erfurt'=>[50.978,11.029],
 'Gelsenkirchen'=>[51.517,7.086],'Mönchengladbach'=>[51.195,6.442],'Braunschweig'=>[52.268,10.527],
 'Chemnitz'=>[50.833,12.924],'Halle (Saale)'=>[51.483,11.970],'Magdeburg'=>[52.131,11.640],
 'Freiburg'=>[47.999,7.842],'Lübeck'=>[53.866,10.687],'Osnabrück'=>[52.280,8.047],'Göttingen'=>[51.534,9.935],
];

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  if (cfg('driver','mysql') === 'sqlite') {
    $p = cfg('sqlite_path'); @mkdir(dirname($p), 0777, true);
    $pdo = new PDO('sqlite:'.$p);
  } else {
    try { $pdo = new PDO('mysql:host='.cfg('db_host').';dbname='.cfg('db_name').';charset=utf8mb4', cfg('db_user'), cfg('db_pass')); }
    catch (Throwable $e) { db_failed(); throw $e; }   // fuer die Ampel mitzaehlen
  }
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $GLOBALS['dbup'] = true;
  return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function lastid(): int { return (int)db()->lastInsertId(); }

function out($data, int $code = 200): void {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void { out(array_merge(['ok'=>false,'error'=>$msg], $extra), $code); }
function body(): array {
  static $b = null;
  if ($b === null) { $b = json_decode(file_get_contents('php://input') ?: '[]', true); if (!is_array($b)) $b = []; }
  return $b;
}
function need_post(): void { if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('POST erforderlich', 405); }
function ip_hash(): string { return substr(hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '0').cfg('salt','x')), 0, 32); }
function clean(string $s, int $max): string {
  $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $s) ?? '';
  return mb_substr(trim($s), 0, $max);
}

/* ---------- Schema ---------- */
function install_schema(): array {
  $my = cfg('driver','mysql') !== 'sqlite';
  $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  $tail = $my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
  $t = [
   "CREATE TABLE users (id $pk, token_hash VARCHAR(64) NOT NULL UNIQUE, recovery_hash VARCHAR(64), email VARCHAR(190), email_hash VARCHAR(64), verified INT NOT NULL DEFAULT 0, created INT NOT NULL, ip_hash VARCHAR(32))$tail",
   "CREATE TABLE sessions (id $pk, user_id INT NOT NULL, token_hash VARCHAR(64) NOT NULL UNIQUE, created INT NOT NULL)$tail",
   "CREATE TABLE logincodes (id $pk, email_hash VARCHAR(64) NOT NULL, code_hash VARCHAR(64) NOT NULL, exp INT NOT NULL, tries INT NOT NULL DEFAULT 0)$tail",
   "CREATE TABLE codes (id $pk, user_id INT NOT NULL, email VARCHAR(190) NOT NULL, code_hash VARCHAR(64) NOT NULL, exp INT NOT NULL, tries INT NOT NULL DEFAULT 0)$tail",
   "CREATE TABLE ads (id $pk, user_id INT NOT NULL, cat VARCHAR(40) NOT NULL, nick VARCHAR(30) NOT NULL, g VARCHAR(10) NOT NULL, want VARCHAR(10), byear INT NOT NULL, city VARCHAR(40) NOT NULL, text TEXT NOT NULL, fin INT NULL, created INT NOT NULL, expires INT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'ok', reply_mode VARCHAR(10) NOT NULL, ip_hash VARCHAR(32), consent INT NOT NULL DEFAULT 0, boost INT NOT NULL DEFAULT 0, kind VARCHAR(6) NOT NULL DEFAULT 'biete', tags VARCHAR(120) NOT NULL DEFAULT '')$tail",
   "CREATE TABLE threads (id $pk, ad_id INT NOT NULL, buyer_id INT NOT NULL, seller_id INT NOT NULL, created INT NOT NULL, last_msg INT NOT NULL, notified_seller INT NOT NULL DEFAULT 0, notified_buyer INT NOT NULL DEFAULT 0, seen_b INT NOT NULL DEFAULT 0, seen_s INT NOT NULL DEFAULT 0, del_b INT NOT NULL DEFAULT 0, del_s INT NOT NULL DEFAULT 0, UNIQUE (ad_id, buyer_id))$tail",
   "CREATE TABLE messages (id $pk, thread_id INT NOT NULL, sender_id INT NOT NULL, text TEXT NOT NULL, created INT NOT NULL, photo_id INT NULL)$tail",
   "CREATE TABLE reports (id $pk, ad_id INT NOT NULL, reporter_id INT NOT NULL, reason VARCHAR(60) NOT NULL, evidence TEXT, created INT NOT NULL, status VARCHAR(10) NOT NULL DEFAULT 'open', UNIQUE (ad_id, reporter_id))$tail",
   "CREATE TABLE bans (id $pk, type VARCHAR(10) NOT NULL, value VARCHAR(190) NOT NULL, until INT NOT NULL, reason VARCHAR(200), created INT NOT NULL)$tail",
   "CREATE TABLE rate (k VARCHAR(100) PRIMARY KEY, n INT NOT NULL, exp INT NOT NULL)$tail",
   "CREATE TABLE meta (k VARCHAR(40) PRIMARY KEY, v VARCHAR(200))$tail",
   "CREATE TABLE photos (id $pk, thread_id INT NOT NULL, user_id INT NOT NULL, data ".($my ? 'MEDIUMTEXT' : 'TEXT')." NOT NULL, created INT NOT NULL, keep INT NOT NULL DEFAULT 0)$tail",
   "CREATE TABLE sysmsg (id $pk, user_id INT NOT NULL, code VARCHAR(20) NOT NULL, ref INT NOT NULL DEFAULT 0, created INT NOT NULL, seen INT NOT NULL DEFAULT 0)$tail",
   "CREATE INDEX idx_photos_thread ON photos (thread_id)",
   "CREATE INDEX idx_sys_user ON sysmsg (user_id)",
   "CREATE INDEX idx_ads_list ON ads (status, expires)",
   "CREATE INDEX idx_ads_user ON ads (user_id)",
   "CREATE INDEX idx_msg_thread ON messages (thread_id, id)",
   "CREATE INDEX idx_thr_buyer ON threads (buyer_id)",
   "CREATE INDEX idx_thr_seller ON threads (seller_id)",
   "CREATE INDEX idx_bans ON bans (type, value)",
  ];
  $alters = [
   "ALTER TABLE ads ADD COLUMN kind VARCHAR(6) NOT NULL DEFAULT 'biete'",
   "ALTER TABLE ads ADD COLUMN tags VARCHAR(120) NOT NULL DEFAULT ''",
   "ALTER TABLE threads ADD COLUMN seen_b INT NOT NULL DEFAULT 0",
   "ALTER TABLE threads ADD COLUMN seen_s INT NOT NULL DEFAULT 0",
   "ALTER TABLE threads ADD COLUMN del_b INT NOT NULL DEFAULT 0",
   "ALTER TABLE threads ADD COLUMN del_s INT NOT NULL DEFAULT 0",
   "ALTER TABLE messages ADD COLUMN photo_id INT NULL",
  ];
  $log = [];
  foreach ($t as $sql) {
    try { db()->exec($sql); $log[] = 'ok: '.substr($sql, 0, 40); }
    catch (Throwable $e) {
      $m = $e->getMessage();
      if (stripos($m,'exists') !== false || stripos($m,'Duplicate') !== false) $log[] = 'schon da: '.substr($sql, 0, 40);
      else throw $e;
    }
  }
  foreach ($alters as $sql) {
    try { db()->exec($sql); $log[] = 'ok: '.substr($sql, 0, 50); } catch (Throwable $e) { /* Spalte gibt es schon */ }
  }
  q("UPDATE ads SET kind='suche', cat='Waren' WHERE cat='Gesuche'");
  q("UPDATE ads SET cat='Waren' WHERE cat='Verkaufen'");
  return $log;
}

/* ---------- Nutzer, Sperren, Limits ---------- */
function cookie_set(string $name, string $val, int $days): void {
  setcookie($name, $val, ['expires'=>time()+86400*$days, 'path'=>'/', 'httponly'=>true, 'samesite'=>'Lax', 'secure'=>!empty($_SERVER['HTTPS'])]);
  $_COOKIE[$name] = $val;
}
function user(bool $create = false): ?array {
  static $u = false;
  if ($u !== false && ($u !== null || !$create)) return $u;
  $u = null;
  $t = $_COOKIE['iid'] ?? '';
  if (preg_match('/^[a-f0-9]{64}$/', $t)) $u = q('SELECT * FROM users WHERE token_hash=?', [hash('sha256', $t)])->fetch() ?: null;
  if (!$u && preg_match('/^[a-f0-9]{64}$/', $t)) $u = q('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token_hash=?', [hash('sha256', $t)])->fetch() ?: null;
  if (!$u && $create) {
    $t = bin2hex(random_bytes(32));
    q('INSERT INTO users (token_hash, created, ip_hash) VALUES (?,?,?)', [hash('sha256', $t), time(), ip_hash()]);
    cookie_set('iid', $t, 400);
    $u = q('SELECT * FROM users WHERE id=?', [lastid()])->fetch();
    q('INSERT INTO sysmsg (user_id,code,ref,created) VALUES (?,?,?,?)', [$u['id'], 'welcome', 0, time()]);
  }
  return $u;
}
function banned(?array $u): bool {
  $now = time();
  $chk = [['ip', ip_hash()]];
  if ($u) { $chk[] = ['user', (string)$u['id']]; if (!empty($u['email_hash'])) $chk[] = ['email', $u['email_hash']]; }
  foreach ($chk as [$ty, $v]) {
    if (q('SELECT 1 FROM bans WHERE type=? AND value=? AND until>?', [$ty, $v, $now])->fetch()) return true;
  }
  return false;
}
function need_user(): array {
  $u = user(true);
  if (banned($u)) fail('Du bist gesperrt. Wenn du das für einen Fehler hältst, schreibe an die Adresse im Impressum.', 403);
  return $u;
}
function rate(string $act, int $max, int $win): void {
  $now = time(); $bucket = intdiv($now, $win);
  $k = substr($act.':'.ip_hash().':'.$bucket, 0, 100);
  $s = q('UPDATE rate SET n=n+1 WHERE k=?', [$k]);
  if ($s->rowCount() === 0) { q('INSERT INTO rate (k,n,exp) VALUES (?,?,?)', [$k, 1, ($bucket+2)*$win]); $n = 1; }
  else $n = (int)q('SELECT n FROM rate WHERE k=?', [$k])->fetchColumn();
  if ($n > $max) fail('Zu viele Versuche. Bitte warte etwas.', 429);
}

/* ---------- Hilfen ---------- */
/** Ort aufloesen: grosse Stadt ("Berlin") oder "PLZ Ort" ("32805 Horn-Bad Meinberg"). Gibt [lat,lng] oder null. */
function loc(string $s): ?array {
  static $plz = null, $c = [];
  if (isset(CITIES[$s])) return CITIES[$s];
  if (array_key_exists($s, $c)) return $c[$s];
  if (!preg_match('/^(\d{5}) (.+)$/u', $s, $m)) return $c[$s] = null;
  $plz ??= require __DIR__.'/plz.php';
  $e = $plz[$m[1]] ?? null;
  return $c[$s] = ($e && in_array($m[2], array_slice($e, 2), true)) ? [$e[0], $e[1]] : null;
}
function dist_km(string $a, string $b): int {
  $la = loc($a); $lb = loc($b); if (!$la || !$lb) return 9999;
  if ($a === $b) return 0;
  [$la1,$lo1] = $la; [$la2,$lo2] = $lb;
  $r = 6371; $p1 = deg2rad($la1); $p2 = deg2rad($la2);
  $dl = deg2rad($la2-$la1); $dn = deg2rad($lo2-$lo1);
  $h = sin($dl/2)**2 + cos($p1)*cos($p2)*sin($dn/2)**2;
  $d = (int)round(2*$r*asin(min(1, sqrt($h))));
  $n = fn($x) => preg_replace('/^\d{5} /', '', $x);
  return ($d < 20 && $n($a) === $n($b)) ? 0 : $d;   // gleicher Ort, nur einmal mit und einmal ohne PLZ
}
/** Bereich 18+: AUS bis zur Antwort des Anwalts. Zum Oeffnen hier false durch true ersetzen, sonst nichts */
function adult_on(): bool { return (bool)cfg('adult_on', false); }
function adult_fail(): void { adult_on() ? fail('Altersbestätigung nötig', 403, ['need_adult'=>true]) : fail('Dieser Bereich ist zurzeit geschlossen.', 403); }
function adult_ok(): bool {
  if (!adult_on()) return false;
  $c = $_COOKIE['adult'] ?? '';
  if (!preg_match('/^(\d+)\.([a-f0-9]{32})$/', $c, $m)) return false;
  return hash_equals(substr(hash_hmac('sha256', 'adult'.$m[1], cfg('salt','x')), 0, 32), $m[2]) && (int)$m[1] > time() - 86400*180;
}
function adult_set(): void {
  $ts = time();
  cookie_set('adult', $ts.'.'.substr(hash_hmac('sha256', 'adult'.$ts, cfg('salt','x')), 0, 32), 180);
}
function smtp_send(string $to, string $subject, string $text): bool {
  $host = cfg('smtp_host', 'smtp.ionos.de'); $port = (int)cfg('smtp_port', 465);
  $user = cfg('smtp_user', cfg('mail_from')); $pass = cfg('smtp_pass', '');
  $secure = cfg('smtp_secure', 'ssl');
  $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://').$host.':'.$port, $en, $es, 15);
  if (!$fp) return false;
  stream_set_timeout($fp, 15);
  $rd = function() use ($fp) { $r = ''; while (($l = fgets($fp, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; } return $r; };
  $cmd = function(string $c, string $ok) use ($fp, $rd) { fwrite($fp, $c."\r\n"); $r = $rd(); return strpos($r, $ok) === 0; };
  $from = cfg('mail_from');
  $good = strpos($rd(), '220') === 0
    && $cmd('EHLO anonymeanzeigen.de', '250')
    && $cmd('AUTH LOGIN', '334') && $cmd(base64_encode($user), '334') && $cmd(base64_encode($pass), '235')
    && $cmd('MAIL FROM:<'.$from.'>', '250') && $cmd('RCPT TO:<'.$to.'>', '250') && $cmd('DATA', '354');
  if ($good) {
    $name = '=?UTF-8?B?'.base64_encode(cfg('site_name')).'?=';
    $msg = "From: $name <$from>\r\nTo: <$to>\r\nSubject: =?UTF-8?B?".base64_encode($subject)."?=\r\nDate: ".date('r')."\r\nMessage-ID: <".bin2hex(random_bytes(8)).'@anonymeanzeigen.de>'."\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($text));
    fwrite($fp, $msg."\r\n.\r\n");
    $good = strpos($rd(), '250') === 0;
  }
  @fwrite($fp, "QUIT\r\n"); @fclose($fp);
  return $good;
}
function send_mail(string $to, string $subject, string $text): bool {
  if (cfg('debug', false)) { @file_put_contents(__DIR__.'/../../data/mail.log', date('c')." TO $to | $subject | $text\n", FILE_APPEND); return true; }
  if (cfg('smtp_pass', '') !== '' && smtp_send($to, $subject, $text)) return true;
  $h = 'From: '.cfg('site_name').' <'.cfg('mail_from').">\r\nContent-Type: text/plain; charset=UTF-8\r\n";
  return (bool)@mail($to, '=?UTF-8?B?'.base64_encode($subject).'?=', $text, $h);
}
function age_of(int $byear): int { return (int)date('Y') - $byear; }
function ensure_fav(): void {
  static $done = false; if ($done) return; $done = true;
  try { q('SELECT views FROM ads LIMIT 1')->fetch(); }
  catch (Throwable $e) { try { db()->exec('ALTER TABLE ads ADD COLUMN views INT NOT NULL DEFAULT 0'); } catch (Throwable $e2) { /* schon da */ } }
  try { q('SELECT 1 FROM favs LIMIT 1')->fetch(); }
  catch (Throwable $e) {
    try { db()->exec('CREATE TABLE IF NOT EXISTS favs (user_id INT NOT NULL, ad_id INT NOT NULL, created INT NOT NULL, PRIMARY KEY (user_id, ad_id))'); db()->exec('CREATE INDEX favs_ad ON favs (ad_id)'); } catch (Throwable $e2) { /* schon da */ }
  }
}
function fav_ids(int $uid): array { static $c = []; ensure_fav(); return $c[$uid] ??= array_flip(array_map('intval', q('SELECT ad_id FROM favs WHERE user_id=?', [$uid])->fetchAll(PDO::FETCH_COLUMN))); }
/** Zahlen nur fuer den Verkaeufer */
function fav_stat(int $id): array {
  ensure_fav(); $r = q('SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN created>? THEN 1 ELSE 0 END),0) AS d FROM favs WHERE ad_id=?', [time() - 86400, $id])->fetch();
  return ['views'=>(int)q('SELECT views FROM ads WHERE id=?', [$id])->fetchColumn(), 'favs'=>(int)$r['n'], 'fav24'=>(int)$r['d']];
}
function ad_view(array $a, string $viewCity = '', ?int $viewerId = null): array {
  ensure_adphotos(); $own = $viewerId !== null && (int)$a['user_id'] === $viewerId;
  $seller = q('SELECT verified FROM users WHERE id=?', [$a['user_id']])->fetch();
  $by = (int)$a['byear'];
  return [
    'id'=>(int)$a['id'], 'cat'=>$a['cat'], 'sub'=>(string)($a['sub'] ?? ''), 'price'=>isset($a['price']) ? (int)$a['price'] : null, 'vb'=>!empty($a['vb']), 'nick'=>$a['nick'], 'g'=>$a['g'], 'want'=>$a['want'], 'age'=>$by > 0 ? age_of($by) : null,
    'kind'=>$a['kind'] ?? 'biete', 'tags'=>array_values(array_filter(explode(',', (string)($a['tags'] ?? '')))),
    'city'=>$a['city'], 'km'=>$viewCity !== '' ? dist_km($viewCity, $a['city']) : null,
    'ver'=>$seller && (int)$seller['verified'] === 1, 'text'=>$a['text'],
    'fin'=>$a['fin'] === null ? null : ((int)$a['fin'] === 1), 'expires'=>(int)$a['expires'], 'created'=>(int)$a['created'], 'renewed'=>(int)($a['renewed'] ?? 0),
    'photos'=>array_map('intval', q('SELECT id FROM adphotos WHERE ad_id=?'.($own ? '' : ' AND ok=1').' ORDER BY pos, id', [$a['id']])->fetchAll(PDO::FETCH_COLUMN)),
    'boost'=>(int)($a['boost'] ?? 0), 'mine'=>$viewerId !== null && (int)$a['user_id'] === $viewerId, 'status'=>$a['status'],
  ] + (($viewerId !== null && (int)$a['user_id'] === $viewerId) ? ['byear'=>$by, 'reply_mode'=>$a['reply_mode'], 'note'=>(string)($a['note'] ?? ''), 'pend'=>(int)q('SELECT COUNT(*) FROM adphotos WHERE ad_id=? AND ok=0', [$a['id']])->fetchColumn()] + fav_stat((int)$a['id']) : ['fav'=>$viewerId !== null && isset(fav_ids($viewerId)[(int)$a['id']])]) + deal_view($a, $own) + resv_view($a, $own, $viewerId);
}

/* ---------- Suche ---------- */
function norm(string $s): string {
  $s = mb_strtolower($s);
  $s = strtr($s, ['ß'=>'ss','ä'=>'a','ö'=>'o','ü'=>'u','é'=>'e','è'=>'e','ё'=>'е','ґ'=>'г','ї'=>'і']);
  return $s;
}
function search_match(string $hay, string $query): bool {
  $words = preg_split('/\s+/u', norm(trim($query)), -1, PREG_SPLIT_NO_EMPTY);
  foreach ($words as $w) {
    $alts = [$w];
    $w2 = preg_replace_callback('/(?<=[bcdfghjklmnpqrstvwxz])(ae|oe|ue)/u', fn($m) => $m[1][0], $w);
    if ($w2 !== null && $w2 !== $w) $alts[] = $w2;
    $ok = false;
    foreach ($alts as $x) if (mb_strpos($hay, $x) !== false) { $ok = true; break; }
    if (!$ok) return false;
  }
  return true;
}

/* ---------- Fotos ---------- */
const MAX_PHOTOS = 10;
const SUBS = [
  'Waren' => ['auto'=>'Auto, Rad & Teile', 'elek'=>'Elektronik & Handy', 'moebel'=>'Möbel & Haushalt', 'werk'=>'Werkzeug & Garten', 'gesund'=>'Gesundheit & Medizintechnik', 'mode'=>'Kleidung & Schmuck', 'baby'=>'Baby & Kind', 'sport'=>'Sport & Freizeit', 'hobby'=>'Bücher, Spiele & Sammeln', 'tier'=>'Tierbedarf', 'gewerbe'=>'Gewerbe & Maschinen', 'schenk'=>'Zu verschenken', 'sonst'=>'Sonstiges'],
  'Dienste' => ['umzug'=>'Umzug & Transport', 'handwerk'=>'Handwerk & Renovierung', 'kfz'=>'Auto-Reparatur', 'putzen'=>'Reinigung & Haushalt', 'garten'=>'Gartenarbeit', 'pc'=>'Computer & Handy-Hilfe', 'lernen'=>'Unterricht & Sprachen', 'pflege'=>'Betreuung & Hilfe', 'amt'=>'Übersetzen & Formulare', 'event'=>'Feiern, Musik & Foto', 'sonst'=>'Sonstiges'],
];
/* Name des Interessenten im Chat: gleicher Interessent = gleicher Name beim selben Verkaeufer, einmal gespeichert */
const BNICKS = ['Adler','Amsel','Biber','Dachs','Delfin','Drossel','Falke','Fink','Hamster','Hase','Hecht','Igel','Iltis','Käfer','Kater','Koala','Kranich','Lachs','Libelle','Luchs','Marder','Meise','Otter','Panda','Pinguin','Rabe','Reh','Robbe','Schwan','Specht','Star','Storch','Tiger','Uhu','Wal','Wiesel','Wolf','Zebra','Ziege','Fuchs','Eule','Möwe','Hirsch','Waschbär','Bär','Dackel','Elch','Gecko','Hummel','Lama','Maulwurf','Panther','Schildkröte','Seehund','Spatz'];
function ensure_bnick(): void {
  static $done = false; if ($done) return; $done = true;
  try { q('SELECT bnick FROM threads LIMIT 1')->fetch(); }
  catch (Throwable $e) { try { db()->exec("ALTER TABLE threads ADD COLUMN bnick VARCHAR(20) NOT NULL DEFAULT ''"); } catch (Throwable $e2) { /* schon da */ } }
}
function buyer_nick(array $th, string $wish = ''): string {
  if (!empty($th['bnick'])) return $th['bnick'];
  ensure_bnick(); $n = '';
  $r = q("SELECT bnick FROM threads WHERE seller_id=? AND buyer_id=? AND bnick<>'' LIMIT 1", [$th['seller_id'], $th['buyer_id']])->fetch();
  if ($r) $n = $r['bnick'];
  if ($n === '' && preg_match('/^[\p{L}\p{N} _\-.]{2,20}$/u', $wish)) {   // selbst gewaehlt: nicht wie der Verkaeufer oder ein anderer Interessent heissen
    $k = mb_strtolower($wish); $ok = true;
    foreach (q('SELECT nick AS n FROM ads WHERE user_id=? UNION SELECT bnick AS n FROM threads WHERE seller_id=?', [$th['seller_id'], $th['seller_id']])->fetchAll(PDO::FETCH_COLUMN) as $x) if (mb_strtolower((string)$x) === $k) $ok = false;
    if ($ok) $n = $wish;
  }
  for ($i = 0; $n === '' && $i < 30; $i++) {
    $c = BNICKS[random_int(0, count(BNICKS) - 1)].random_int(10, 99);
    if (!q('SELECT 1 FROM threads WHERE seller_id=? AND bnick=? LIMIT 1', [$th['seller_id'], $c])->fetch()) $n = $c;
  }
  if ($n === '') $n = 'Gast'.(int)$th['id'];
  q('UPDATE threads SET bnick=? WHERE id=?', [$n, $th['id']]);
  return $n;
}
function ensure_sub(): void {
  static $done = false; if ($done) return; $done = true;
  try { q('SELECT sub FROM ads LIMIT 1')->fetch(); }
  catch (Throwable $e) { try { db()->exec("ALTER TABLE ads ADD COLUMN sub VARCHAR(12) NOT NULL DEFAULT ''"); } catch (Throwable $e2) { /* schon da */ } }
}
function ensure_price(): void {
  static $done = false; if ($done) return; $done = true;
  try { q('SELECT price, vb FROM ads LIMIT 1')->fetch(); }
  catch (Throwable $e) { foreach (['price INT NULL', 'vb INT NOT NULL DEFAULT 0'] as $c) { try { db()->exec("ALTER TABLE ads ADD COLUMN $c"); } catch (Throwable $e2) { /* schon da */ } } }
}
/** "1.200,50 €" -> 120050 Cent, leer -> null, ungueltig -> -1 */
function parse_price(string $s): ?int {
  $s = preg_replace('/[\s€]|euro|eur|,-+$|,–$/iu', '', $s);
  if ($s === '' || $s === null) return null;
  if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $s)) $s = str_replace('.', '', $s);
  $s = str_replace(',', '.', $s);
  if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $s)) return -1;
  return (int)round((float)$s * 100);
}
function price_txt(array $a): string {
  if (!isset(SUBS[$a['cat']])) return '';
  if (($a['sub'] ?? '') === 'schenk' || (isset($a['price']) && (int)$a['price'] === 0)) return 'Zu verschenken';
  if (!isset($a['price'])) return !empty($a['vb']) ? 'VB' : '';
  $c = (int)$a['price'];
  return number_format($c / 100, $c % 100 ? 2 : 0, ',', '.').' €'.(!empty($a['vb']) ? ' VB' : '');
}
/* Vertraute Verkaeufer: bestaetigte E-Mail, genug freigegebene Foto-Anzeigen, keine offene Meldung -> neue Fotos ohne Vorpruefung (nie in 18+) */
/* ---------- Was hat sich seit der letzten Durchsicht geaendert? ---------- */
function ad_state(int $id): array {
  ensure_sub(); ensure_price(); ensure_adphotos();
  $a = q('SELECT * FROM ads WHERE id=?', [$id])->fetch(); if (!$a) return [];
  return ['text'=>$a['text'], 'price'=>price_txt($a), 'cat'=>SUBS[$a['cat']][$a['sub'] ?? ''] ?? '', 'city'=>$a['city'], 'nick'=>$a['nick'],
    'ph'=>array_map('intval', q('SELECT id FROM adphotos WHERE ad_id=? ORDER BY pos, id', [$id])->fetchAll(PDO::FETCH_COLUMN))];
}
function snap_save(int $id, bool $seen = true): void { ensure_deals(); if ($seen) q('UPDATE ads SET unseen=0 WHERE id=?', [$id]); q('UPDATE ads SET snap=?, chg=0 WHERE id=?', [json_encode(ad_state($id), JSON_UNESCAPED_UNICODE), $id]); }
/** Wortweiser Vergleich, gibt fertiges HTML: Neues rot, Entferntes grau durchgestrichen */
function word_diff(string $old, string $new): string {
  $a = preg_split('/(\s+)/u', $old, -1, PREG_SPLIT_NO_EMPTY); $b = preg_split('/(\s+)/u', $new, -1, PREG_SPLIT_NO_EMPTY);
  $n = count($a); $m = count($b); $l = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
  for ($i = $n - 1; $i >= 0; $i--) for ($j = $m - 1; $j >= 0; $j--) $l[$i][$j] = $a[$i] === $b[$j] ? $l[$i+1][$j+1] + 1 : max($l[$i+1][$j], $l[$i][$j+1]);
  $h = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); $o = []; $i = $j = 0;
  while ($i < $n || $j < $m) {
    if ($i < $n && $j < $m && $a[$i] === $b[$j]) { $o[] = $h($a[$i]); $i++; $j++; }
    elseif ($i < $n && ($j >= $m || $l[$i+1][$j] >= $l[$i][$j+1])) { $o[] = '<s style="color:#888">'.$h($a[$i]).'</s>'; $i++; }
    else { $o[] = '<b style="color:#d00">'.$h($b[$j]).'</b>'; $j++; }
  }
  return implode(' ', $o);
}
/** [Zeilen als HTML, neue Foto-IDs, ansehen noetig?] oder null. Ansehen nur bei neuem Text oder neuen Fotos; Preis, Ort, Name sind reine Zusatzinfo, Sortierung zaehlt nie */
function ad_changes(array $ad): ?array {
  if (empty($ad['snap'])) return null;
  $o = json_decode($ad['snap'], true); if (!is_array($o) || !$o) return null;
  $c = ad_state((int)$ad['id']); $r = [];
  if ($o['text'] !== $c['text']) $r[] = 'Text: '.word_diff($o['text'], $c['text']);
  foreach (['price'=>'Preis', 'cat'=>'Kategorie', 'city'=>'Ort', 'nick'=>'Name'] as $k => $n)
    if (($o[$k] ?? '') !== $c[$k]) $r[] = $n.': '.word_diff(($o[$k] ?? '') !== '' ? $o[$k] : 'keine Angabe', $c[$k] !== '' ? $c[$k] : 'keine Angabe');
  $add = array_values(array_diff($c['ph'], $o['ph'])); $del = count(array_diff($o['ph'], $c['ph']));
  if ($add) $r[] = '<b style="color:#d00">'.count($add).' neue(s) Foto(s)</b>';
  if ($del) $r[] = $del.' Foto(s) entfernt';
  return [$r, $add, $add || $o['text'] !== $c['text']];
}
/** Gruende, die der Admin beim Zurueckgeben oder Loeschen waehlt */
const WHY = ['Nacktbild oder zu freizügiges Foto','Foto passt nicht zur Anzeige','Foto unscharf oder nichts zu erkennen','Fremdes Foto aus dem Internet','Kontaktdaten im Foto oder Text','Text ist unklar, bitte genauer beschreiben','Preis stimmt nicht','Falsche Kategorie','Dieser Artikel ist hier verboten','Verdacht auf Betrug'];
function tell_owner(int $adId, string $code, string $why): void {
  $a = q('SELECT user_id, text FROM ads WHERE id=?', [$adId])->fetch(); if (!$a) return;
  q('INSERT INTO sysmsg (user_id,code,ref,created,txt) VALUES (?,?,?,?,?)', [$a['user_id'], $code, $adId, time(), $why]);
  $T = ['de'=>['Bitte ändere deine Anzeige','Deine Anzeige wurde gelöscht'], 'uk'=>['Зміни, будь ласка, оголошення','Твоє оголошення видалено'], 'ru'=>['Измени, пожалуйста, объявление','Твоё объявление удалено']];
  if (push_to('user', (int)$a['user_id'], fn($l) => [$T[$l][$code === 'ad_fix' ? 0 : 1], $why], './#chat', 'ad'.$adId)) return;
  $u = q('SELECT email, verified FROM users WHERE id=?', [$a['user_id']])->fetch();
  if (!$u || !$u['email'] || (int)$u['verified'] !== 1) return;
  $t = '„'.mb_substr(preg_replace('/\s+/u', ' ', $a['text']), 0, 60).'“';
  $m = $code === 'ad_fix' ? "Deine Anzeige $t ist noch nicht sichtbar. Bitte ändere sie:\n\n$why\n\nÖffne die Seite, tippe im Profil auf den Stift und speichere. Danach prüfen wir sie noch einmal:\n" : "Deine Anzeige $t wurde gelöscht.\n\nGrund: ".($why !== '' ? $why : 'Verstoß gegen die Regeln')."\n\nWenn du das für einen Fehler hältst, antworte über die Adresse im Impressum:\n";
  try { send_mail($u['email'], ($code === 'ad_fix' ? 'Bitte ändere deine Anzeige auf ' : 'Deine Anzeige wurde gelöscht auf ').cfg('site_name'), $m.cfg('site_url')); } catch (Throwable $e) { error_log('owner mail: '.$e->getMessage()); }
}
function ensure_trust(): void {
  static $done = false; if ($done) return; $done = true;
  foreach ([['users', 'trust'], ['ads', 'appr']] as [$t, $c]) {
    try { q("SELECT $c FROM $t LIMIT 1")->fetch(); }
    catch (Throwable $e) { try { db()->exec("ALTER TABLE $t ADD COLUMN $c INT NOT NULL DEFAULT 0"); } catch (Throwable $e2) { /* schon da */ } }
  }
}
function trust_n(): int { return max(1, (int)cfg('trust_after', 5)); }
function trusted(int $uid): bool {
  ensure_trust();
  $u = q('SELECT verified, trust FROM users WHERE id=?', [$uid])->fetch();
  if (!$u || (int)$u['verified'] !== 1 || (int)$u['trust'] < trust_n()) return false;
  return !q("SELECT 1 FROM reports r JOIN ads a ON a.id=r.ad_id WHERE a.user_id=? AND r.status='open' LIMIT 1", [$uid])->fetch();
}
/** Freigabe zaehlt pro Anzeige nur einmal, und nur mit Fotos ausserhalb von 18+ */
function trust_approved(int $adId): void {
  ensure_trust();
  $a = q('SELECT user_id, cat, appr FROM ads WHERE id=?', [$adId])->fetch();
  if (!$a || (int)$a['appr'] || $a['cat'] === ADULT_CAT || !q('SELECT 1 FROM adphotos WHERE ad_id=? LIMIT 1', [$adId])->fetch()) return;
  q('UPDATE ads SET appr=1 WHERE id=?', [$adId]); q('UPDATE users SET trust=trust+1 WHERE id=?', [$a['user_id']]);
}
function trust_reset(int $adId): void {
  ensure_trust(); $a = q('SELECT user_id FROM ads WHERE id=?', [$adId])->fetch();
  if ($a) q('UPDATE users SET trust=0 WHERE id=?', [$a['user_id']]);
}
function ensure_adphotos(): void {
  static $done = false; if ($done) return; $done = true;
  $my = cfg('driver','mysql') !== 'sqlite';
  $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  $big = $my ? 'MEDIUMTEXT' : 'TEXT';
  try {
    db()->exec("CREATE TABLE IF NOT EXISTS adphotos (id $pk, ad_id INT NOT NULL, pos INT NOT NULL DEFAULT 0, data $big NOT NULL, thumb $big NOT NULL, created INT NOT NULL".($my ? ', INDEX idx_adphotos_ad (ad_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')'));
    if (!$my) db()->exec('CREATE INDEX IF NOT EXISTS idx_adphotos_ad ON adphotos (ad_id)');
  } catch (Throwable $e) { /* schon da */ }
  // ok=0: neues Foto wartet auf Freigabe. snap: zuletzt gesehener Stand der Anzeige, chg: seitdem geaendert (Zeit)
  foreach ([['adphotos','ok','INT NOT NULL DEFAULT 1'], ['ads','snap',$my ? 'MEDIUMTEXT NULL' : 'TEXT NULL'], ['ads','chg','INT NOT NULL DEFAULT 0'], ['ads','sus',"VARCHAR(80) NOT NULL DEFAULT ''"], ['ads','note',"VARCHAR(300) NOT NULL DEFAULT ''"], ['sysmsg','txt',"VARCHAR(300) NOT NULL DEFAULT ''"]] as [$t, $c, $d]) {
    try { q("SELECT $c FROM $t LIMIT 1")->fetch(); }
    catch (Throwable $e) { try { db()->exec("ALTER TABLE $t ADD COLUMN $c $d"); } catch (Throwable $e2) { /* schon da */ } }
  }
}
function photo_thumb(string $jpeg): string {
  $im = @imagecreatefromstring($jpeg); if (!$im) return $jpeg;
  $w = imagesx($im); $h = imagesy($im); $s = min(1, 480 / max($w, $h));
  if ($s < 1) { $n = imagescale($im, (int)round($w * $s), (int)round($h * $s)); if ($n) { imagedestroy($im); $im = $n; } }
  ob_start(); imagejpeg($im, null, 75); $o = (string)ob_get_clean(); imagedestroy($im); return $o;
}
function photo_process(string $b64): string {
  if (!function_exists('imagecreatefromstring')) fail('Fotos sind auf diesem Server nicht verfügbar.', 503);
  $b64 = preg_replace('~^data:[^,]*,~', '', $b64) ?? '';
  if (strlen($b64) > 2800000) fail('Foto ist zu groß.', 413);
  $raw = base64_decode($b64, true);
  if ($raw === false || strlen($raw) < 100) fail('Foto konnte nicht verarbeitet werden.');
  $info = @getimagesizefromstring($raw);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 40000000) fail('Foto konnte nicht verarbeitet werden.');
  $im = @imagecreatefromstring($raw);
  if (!$im) fail('Foto konnte nicht verarbeitet werden.');
  $w = imagesx($im); $h = imagesy($im); $m = max($w, $h);
  if ($m > 1280) {
    $s = 1280 / $m; $n = imagescale($im, (int)round($w * $s), (int)round($h * $s));
    if ($n) { imagedestroy($im); $im = $n; }
  }
  ob_start(); imagejpeg($im, null, 80); $out = (string)ob_get_clean(); imagedestroy($im);   // neu kodiert = keine EXIF/GPS-Daten mehr
  return $out;
}

/* Betreiber informieren: per Push, wenn im Admin eingeschaltet, sonst per E-Mail. Jede neue Anzeige, jedes neue Foto und jede Meldung sofort.
   Ab 15 Mails pro Stunde wird gesammelt (hoechstens alle 10 Minuten eine), damit das Postfach nicht ueberlaeuft. */
function meta_get(string $k): string { return (string)(q('SELECT v FROM meta WHERE k=?', [$k])->fetchColumn() ?: ''); }
function meta_set(string $k, string $v): void { q('DELETE FROM meta WHERE k=?', [$k]); q('INSERT INTO meta (k,v) VALUES (?,?)', [$k, $v]); }
function admin_to(): string { return (string)cfg('admin_mail', 'kaischwarzkopf@gmail.com'); }
function admin_link(): string { return rtrim((string)cfg('site_url'), '/').'/api/admin.php'; }
/* Unterschriebene Marken fuer Knoepfe in der Admin-Mitteilung und das angemeldete Geraet: Inhalt|Ablauf|Unterschrift */
function adm_sign(string $what, int $secs): string { $x = $what.'|'.(time() + $secs); return $x.'|'.hash_hmac('sha256', 'aa|'.$x, (string)cfg('admin_key')); }
function adm_open(string $t): ?string {
  $p = strrpos($t, '|'); if ($p === false || strlen((string)cfg('admin_key')) < 1) return null;
  $x = substr($t, 0, $p); if (!hash_equals(hash_hmac('sha256', 'aa|'.$x, (string)cfg('admin_key')), substr($t, $p + 1))) return null;
  $q = strrpos($x, '|'); return (int)substr($x, $q + 1) > time() ? substr($x, 0, $q) : null;
}
function adm_check(string $t): bool { return adm_open($t) === 'login'; }
function approve_ad(int $id, int $mx): void {
  $was = q('SELECT status FROM ads WHERE id=?', [$id])->fetch(); if (!$was) return;
  ev_close($id, false);   // Beschwerde unbegruendet: Kopien weg
  if ($was['status'] === 'del') { q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]); return; }   // vom Nutzer selbst geloescht
  if ($h = auto_hidden($id)) {   // zu Unrecht gemeldet: verlorene Zeit zurueckgeben, Hinweis beim Nutzer entfernen
    q('UPDATE ads SET expires=expires+? WHERE id=?', [max(0, time() - $h), $id]); q("DELETE FROM sysmsg WHERE code='ad_hidden' AND ref=?", [$id]);
  }
  $pn = (int)q('SELECT COUNT(*) FROM adphotos WHERE ad_id=? AND ok=0 AND id<=?', [$id, $mx])->fetchColumn();
  if ($was['status'] === 'hidden' || $pn) trust_approved($id);   // keine Mitteilung an den Nutzer, die Anzeige ist einfach da
  q('UPDATE adphotos SET ok=1 WHERE ad_id=? AND id<=?', [$id, $mx]); q("UPDATE ads SET status='ok', note='', sus='' WHERE id=?", [$id]);
  q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]); snap_save($id);
}
/** Zeitpunkt, zu dem die Seite die Anzeige nach mehreren Meldungen selbst ausgeblendet hat, sonst 0 */
function auto_hidden(int $id): int {
  $r = q("SELECT COUNT(*) AS n, MAX(r.created) AS t FROM reports r JOIN ads a ON a.id=r.ad_id WHERE a.id=? AND a.status='hidden' AND r.status='open'", [$id])->fetch();
  return (int)$r['n'] >= (int)cfg('report_threshold', 3) ? (int)$r['t'] : 0;
}
/** Zurueckgeben: unsichtbar, Nutzer soll aendern */
function return_ad(int $id, string $why): void {
  ensure_deals();
  if ($why === '') $why = 'Bitte prüfe Text und Fotos deiner Anzeige.';
  ev_close($id, false); q("UPDATE ads SET status='hidden', note=? WHERE id=? AND status<>'del'", [$why, $id]); q("UPDATE reports SET status='closed' WHERE ad_id=?", [$id]);
  if (!q('SELECT snap FROM ads WHERE id=?', [$id])->fetchColumn()) snap_save($id);
  q('UPDATE ads SET unseen=0 WHERE id=?', [$id]); tell_owner($id, 'ad_fix', $why);
}
/** Stand der Anzeige, auf den sich eine Mitteilung bezieht: aendert er sich, gelten ihre Knoepfe nicht mehr */
function ad_mark(array $a): string { return (int)$a['id'].'-'.(int)q('SELECT MAX(id) FROM adphotos WHERE ad_id=?', [$a['id']])->fetchColumn().'-'.substr(hash('sha256', $a['text'].'|'.($a['price'] ?? '').'|'.$a['status'].'|'.n_rep((int)$a['id']).'|'.(int)($a['unseen'] ?? 0)), 0, 12); }
function n_rep(int $id): int { return (int)q("SELECT COUNT(*) FROM reports WHERE ad_id=? AND status='open'", [$id])->fetchColumn(); }
function admin_ping(int $adId, string $what): void {
  $pa = q('SELECT * FROM ads WHERE id=?', [$adId])->fetch(); if (!$pa) return;
  $pw = $pa['status'] === 'hidden' || q('SELECT 1 FROM adphotos WHERE ad_id=? AND ok=0 LIMIT 1', [$adId])->fetch();
  $rep = strpos($what, 'MELDUNG') === 0;   // Beschwerde: eigenes Zeichen, eigener Platz, darf nicht untergehen
  if (push_to('admin', 0, fn($l) => $rep ? report_note($pa) : admin_note($pa, $what, (bool)$pw), 'api/admin.php#a'.$adId, ($rep ? 'rep' : 'adm').$adId)) return;
  $h = date('YmdH'); [$hh, $n] = array_pad(explode(':', meta_get('amh')), 2, '0'); $n = $hh === $h ? (int)$n : 0;
  if ($n < 15 || $rep) {
    meta_set('amh', $h.':'.($n + 1));
    $a = q('SELECT * FROM ads WHERE id=?', [$adId])->fetch(); if (!$a) return;
    $wait = $a['status'] === 'hidden' || q('SELECT 1 FROM adphotos WHERE ad_id=? AND ok=0 LIMIT 1', [$adId])->fetch();
    $np = (int)q('SELECT COUNT(*) FROM adphotos WHERE ad_id=?', [$adId])->fetchColumn(); $pt = price_txt($a);
    $short = mb_substr(preg_replace('/\s+/u', ' ', $a['text']), 0, 40);
    $t = $what.($wait ? ', wartet auf deine Freigabe.' : ', ist schon online.')."\n\n".$a['nick'].' · '.$a['cat'].' · '.$a['city'].' · '.$np.' Foto(s)'.($pt !== '' ? ' · '.$pt : '')."\n\n".$a['text']."\n\n".($wait ? 'Prüfen: ' : 'Ansehen: ').admin_link()."\n";
    if (send_mail(admin_to(), ($rep ? '⚠️ GEMELDET: ' : ($wait ? 'Prüfen: ' : 'Online: ')).$short.' ('.date('H:i').')', $t)) return;
    error_log('admin mail: Versand fehlgeschlagen, wird wiederholt');
  }
  meta_set('apend', '1');
}
/** Online-Anzeige mit noch nicht angesehenem neuem Text? Liefert ['neu'=>..., 'weg'=>...] oder null */
function text_new(array $a): ?array {
  $o = empty($a['snap']) ? null : json_decode($a['snap'], true);
  if ($a['status'] !== 'ok' || !is_array($o) || !isset($o['text']) || $o['text'] === $a['text']) return null;
  $d = word_diff($o['text'], $a['text']); $r = [];
  foreach (['neu'=>'b', 'weg'=>'s'] as $k => $t) { preg_match_all('~<'.$t.' [^>]*>(.*?)</'.$t.'>~su', $d, $m); $w = html_entity_decode(implode(' ', $m[1]), ENT_QUOTES, 'UTF-8'); $r[$k] = mb_strlen($w) > 80 ? mb_substr($w, 0, 80).' …' : $w; }
  return $r;
}
/** Titel, Text und Extras: Bilder als Collage, Knoepfe nur, wenn etwas zu entscheiden ist */
function admin_note(array $a, string $what, bool $wait): array {
  $new = q('SELECT id FROM adphotos WHERE ad_id=?'.($a['status'] === 'ok' ? ' AND ok=0' : '').' ORDER BY pos, id', [$a['id']])->fetchAll(PDO::FETCH_COLUMN);
  $txt = preg_replace('/\s+/u', ' ', $a['text']); $pt = price_txt($a); $tn = text_new($a); $mx = $tn ? 200 : 300; $long = mb_strlen($txt) > $mx;
  $x = []; if ($new) $x['i'] = 'api/index.php?a=collage&t='.rawurlencode(adm_sign('pic-'.ad_mark($a), 2 * 86400));
  $un = !empty($a['unseen']);   // ohne Vorpruefung online gegangen: trotzdem gleich entscheiden koennen
  if ($wait || $tn || $un) { $x['k'] = adm_sign('act-'.ad_mark($a), 2 * 86400); $x['n'] = $a['status'] === 'hidden' || $tn || $un ? 1 : 0; }   // n: Ablehnen moeglich
  return [$what.($wait || $tn ? '' : ' ist online'), ($pt !== '' ? $pt.' · ' : '').$a['city'].(count($new) ? ' · '.count($new).' Foto(s)' : '')."\n".($tn && $tn['neu'] !== '' ? 'Neu: '.$tn['neu']."\n" : '').($tn && $tn['weg'] !== '' ? 'Weg: '.$tn['weg']."\n" : '').mb_substr($txt, 0, $mx).($long ? ' … (gekürzt, bitte antippen)' : ''), $x];
}
/** Mitteilung zu einer Beschwerde: gelbes Dreieck, Gruende, alle Fotos, Knoepfe In Ordnung / Ausblenden */
function report_note(array $a): array {
  $r = q("SELECT reason, evidence FROM reports WHERE ad_id=? AND status='open' ORDER BY id DESC", [$a['id']])->fetchAll(); $n = count($r);
  $txt = preg_replace('/\s+/u', ' ', $a['text']); $pt = price_txt($a); $x = ['r'=>auto_hidden((int)$a['id']) ? 2 : 1, 'n'=>1, 'k'=>adm_sign('act-'.ad_mark($a), 7 * 86400)];
  if (q('SELECT 1 FROM adphotos WHERE ad_id=? LIMIT 1', [$a['id']])->fetch()) $x['i'] = 'api/index.php?a=collage&t='.rawurlencode(adm_sign('rep-'.ad_mark($a), 7 * 86400));
  $b = 'Grund: '.implode(', ', array_slice(array_unique(array_column($r, 'reason')), 0, 3))."\n";
  if (array_filter(array_column($r, 'evidence'))) $b .= "Mit Chat-Auszug, bitte antippen\n";
  return ['⚠️ GEMELDET'.($n > 1 ? ' ('.$n.'×)' : '').($a['status'] === 'ok' ? '' : ', automatisch ausgeblendet'), $b.($pt !== '' ? $pt.' · ' : '').$a['city']."\n".mb_substr($txt, 0, 200).(mb_strlen($txt) > 200 ? ' … (gekürzt, bitte antippen)' : ''), $x];
}
function admin_flush(): void {
  if (meta_get('apend') === '') return;
  if ((int)meta_get('amail') > time() - 600) return;
  if (q("DELETE FROM meta WHERE k='apend'")->rowCount() < 1) return;   // ein anderer Aufruf schickt schon
  $w = q("SELECT a.*, (SELECT COUNT(*) FROM adphotos p WHERE p.ad_id=a.id) AS np, (SELECT COUNT(*) FROM reports r WHERE r.ad_id=a.id AND r.status='open') AS nr FROM ads a WHERE (a.status='hidden' AND a.note='') OR (a.status='ok' AND (a.id IN (SELECT ad_id FROM reports WHERE status='open') OR a.id IN (SELECT ad_id FROM adphotos WHERE ok=0))) ORDER BY a.id DESC LIMIT 100")->fetchAll();
  if (!$w) return;   // schon alles erledigt: keine Mail, keine Pause
  meta_set('amail', (string)time());
  $t = count($w)." Anzeige(n) warten auf dich:\n\n";
  foreach (array_slice($w, 0, 15) as $a) $t .= '- '.$a['nick'].' ('.$a['cat'].', '.$a['city'].', '.(int)$a['np'].' Fotos'.((int)$a['nr'] ? ', '.(int)$a['nr'].'x GEMELDET' : '').(($pt = price_txt($a)) !== '' ? ', '.$pt : '').'): '.mb_substr(preg_replace('/\s+/u', ' ', $a['text']), 0, 80)."\n";
  if (!send_mail(admin_to(), count($w).' Anzeigen prüfen ('.date('H:i').')', $t."\nPrüfen: ".admin_link()."\n")) meta_set('apend', '1');
}
function purge(): void {
  ensure_adphotos();
  $now = time();
  $last = (int)(q("SELECT v FROM meta WHERE k='purge'")->fetchColumn() ?: 0);
  if ($last > $now - 21600) return;
  q("DELETE FROM meta WHERE k='purge'"); q("INSERT INTO meta (k,v) VALUES ('purge',?)", [(string)$now]);
  $cut = $now - 86400 * (int)cfg('ip_keep_days', 30);
  q('UPDATE ads SET ip_hash=NULL WHERE created<?', [$cut]);
  q('UPDATE users SET ip_hash=NULL WHERE created<?', [$cut]);
  q('DELETE FROM rate WHERE exp<?', [$now]);
  q('DELETE FROM codes WHERE exp<?', [$now - 3600]);
  q('DELETE FROM logincodes WHERE exp<?', [$now - 3600]);
  q('DELETE FROM bans WHERE until<?', [$now - 86400*30]);
  // Fotos aelter als photo_keep_days loeschen (ausser als Beleg einer Meldung gesichert)
  q('DELETE FROM photos WHERE created<? AND keep=0', [$now - 86400 * (int)cfg('photo_keep_days', 90)]);
  q('DELETE FROM sysmsg WHERE created<?', [$now - 86400 * 90]);
  ev_purge($now); deals_purge($now); ensure_fav(); q("DELETE FROM favs WHERE ad_id NOT IN (SELECT id FROM ads WHERE status<>'del')");
  // Abgelaufene Anzeigen nach 30 Tagen loeschen, ausser sie haben offene Meldungen
  $old = q("SELECT id FROM ads WHERE expires<? AND id NOT IN (SELECT ad_id FROM reports WHERE status='open')", [$now - 86400*30])->fetchAll(PDO::FETCH_COLUMN);
  foreach ($old as $id) {
    $th = q('SELECT id FROM threads WHERE ad_id=?', [$id])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($th as $tid) { q('DELETE FROM messages WHERE thread_id=?', [$tid]); q('DELETE FROM photos WHERE thread_id=? AND keep=0', [$tid]); }
    q('DELETE FROM threads WHERE ad_id=?', [$id]); q('DELETE FROM reports WHERE ad_id=?', [$id]); q('DELETE FROM adphotos WHERE ad_id=?', [$id]); q('DELETE FROM ads WHERE id=?', [$id]);
  }
}
