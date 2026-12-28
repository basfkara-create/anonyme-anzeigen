<?php
/* Web-Push (RFC 8030/8291/8292). Der Schluessel wird beim ersten Gebrauch auf dem Server erzeugt und liegt nur in der Datenbank. */
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/')); }

function ensure_push(): void {
  static $done = false; if ($done) return; $done = true;
  $my = cfg('driver','mysql') !== 'sqlite'; $pk = $my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
  try { q('SELECT 1 FROM push LIMIT 1')->fetch(); }
  catch (Throwable $e) {
    try { db()->exec("CREATE TABLE IF NOT EXISTS push (id $pk, user_id INT NOT NULL, kind VARCHAR(6) NOT NULL, ehash VARCHAR(64) NOT NULL, endpoint TEXT NOT NULL, p256dh VARCHAR(100) NOT NULL, auth VARCHAR(40) NOT NULL, lang VARCHAR(2) NOT NULL DEFAULT 'de', created INT NOT NULL, UNIQUE (ehash, kind))".($my ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '')); }
    catch (Throwable $e2) { /* schon da */ }
  }
}
function ec_new(): array {
  $k = openssl_pkey_new(['curve_name'=>'prime256v1', 'private_key_type'=>OPENSSL_KEYTYPE_EC]);
  $d = openssl_pkey_get_details($k)['ec']; $p = fn($s) => str_pad($s, 32, "\0", STR_PAD_LEFT);
  return ['key'=>$k, 'd'=>$p($d['d']), 'pub'=>"\x04".$p($d['x']).$p($d['y'])];
}
function ec_pub(string $raw) {
  if (strlen($raw) !== 65 || $raw[0] !== "\x04") return false;
  return @openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').$raw), 64)."-----END PUBLIC KEY-----\n");
}
/** [privat 32 Byte, oeffentlich 65 Byte] */
function vapid(): array {
  static $v = null; if ($v) return $v;
  $s = meta_get('vapid');
  if ($s === '') {
    $n = ec_new();
    try { q("INSERT INTO meta (k,v) VALUES ('vapid',?)", [b64u($n['d']).'.'.b64u($n['pub'])]); } catch (Throwable $e) { /* ein anderer Aufruf war schneller */ }
    $s = meta_get('vapid');
  }
  [$d, $p] = explode('.', $s); return $v = [b64ud($d), b64ud($p)];
}
function vapid_jwt(string $aud): string {
  [$d, $pub] = vapid();
  $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode(hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$pub), 64)."-----END EC PRIVATE KEY-----\n";
  $in = b64u('{"typ":"JWT","alg":"ES256"}').'.'.b64u(json_encode(['aud'=>$aud, 'exp'=>time() + 43200, 'sub'=>(string)cfg('site_url')], JSON_UNESCAPED_SLASHES));
  openssl_sign($in, $der, $pem, OPENSSL_ALGO_SHA256);
  $o = 2; $r = []; for ($i = 0; $i < 2; $i++) { $l = ord($der[$o + 1]); $r[] = str_pad(ltrim(substr($der, $o + 2, $l), "\0"), 32, "\0", STR_PAD_LEFT); $o += 2 + $l; }
  return $in.'.'.b64u($r[0].$r[1]);
}
function push_encrypt(string $msg, string $uaPub, string $auth): ?string {
  $peer = ec_pub($uaPub); if (!$peer || strlen($auth) !== 16) return null;
  $me = ec_new(); $sec = @openssl_pkey_derive($peer, $me['key'], 32); if ($sec === false) return null;
  $salt = random_bytes(16);
  $ikm = hash_hkdf('sha256', $sec, 32, "WebPush: info\0".$uaPub.$me['pub'], $auth);
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
  $non = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
  $c = openssl_encrypt($msg."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $non, $tag);
  return $salt.pack('N', 4096).chr(65).$me['pub'].$c.$tag;
}
/** Nur die Push-Dienste der Browser, damit niemand den Server andere Adressen aufrufen laesst */
function push_host_ok(string $url): bool {
  $u = parse_url($url); $h = strtolower($u['host'] ?? '');
  if (cfg('push_test', '') !== '' && strpos($url, (string)cfg('push_test')) === 0) return true;
  if (($u['scheme'] ?? '') !== 'https' || isset($u['port']) || isset($u['user'])) return false;
  return $h === 'fcm.googleapis.com' || (bool)preg_match('/(^|\.)(push\.services\.mozilla\.com|push\.apple\.com|notify\.windows\.com)$/', $h);
}
/** HTTP-Status, 0 = keine Verbindung */
function push_post(array $s, string $json, string $topic): int {
  $body = push_encrypt($json, b64ud($s['p256dh']), b64ud($s['auth'])); if ($body === null) return 410;
  $u = parse_url($s['endpoint']); $aud = $u['scheme'].'://'.$u['host'].(isset($u['port']) ? ':'.$u['port'] : '');
  $c = curl_init($s['endpoint']);
  curl_setopt_array($c, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>$body, CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>7,
    CURLOPT_HTTPHEADER=>['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 86400', 'Urgency: high', 'Topic: '.substr(b64u(hash('sha256', $topic, true)), 0, 24), 'Authorization: vapid t='.vapid_jwt($aud).', k='.b64u(vapid()[1])]]);
  curl_exec($c); return (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
}
/** Schickt an alle Geraete. $text: fn(Sprache) => [Titel, Text]. true, wenn mindestens ein Geraet angenommen hat */
function push_to(string $kind, int $uid, callable $text, string $url, string $topic): bool {
  try {
    ensure_push(); $ok = false;
    foreach (q('SELECT * FROM push WHERE kind=?'.($kind === 'admin' ? '' : ' AND user_id='.$uid).' ORDER BY id DESC LIMIT 10', [$kind])->fetchAll() as $s) {
      $m = $text($s['lang']);
      $st = push_post($s, json_encode(['t'=>$m[0], 'b'=>mb_substr($m[1], 0, 420), 'u'=>$url, 'g'=>$topic] + ($m[2] ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $topic);
      if ($st >= 200 && $st < 300) $ok = true;
      elseif (in_array($st, [401, 403, 404, 410], true)) q('DELETE FROM push WHERE id=?', [$s['id']]);   // abgemeldet oder ungueltig
      else error_log('push: HTTP '.$st);
    }
    return $ok;
  } catch (Throwable $e) { error_log('push: '.$e->getMessage()); return false; }
}
function push_save(string $kind, int $uid, array $b): bool {
  ensure_push();
  $e = (string)($b['endpoint'] ?? ''); $p = (string)($b['p256dh'] ?? ''); $a = (string)($b['auth'] ?? '');
  if (strlen($e) > 1500 || !push_host_ok($e) || strlen($p) > 100 || strlen($a) > 40 || !ec_pub(b64ud($p)) || strlen(b64ud($a)) !== 16) return false;
  $l = in_array($b['lang'] ?? '', ['de','uk','ru'], true) ? $b['lang'] : 'de'; $h = hash('sha256', $e);
  q('DELETE FROM push WHERE ehash=? AND kind=?', [$h, $kind]);
  q('INSERT INTO push (user_id,kind,ehash,endpoint,p256dh,auth,lang,created) VALUES (?,?,?,?,?,?,?,?)', [$uid, $kind, $h, $e, $p, $a, $l, time()]);
  return true;
}
function push_drop(string $kind, string $endpoint): void { ensure_push(); q('DELETE FROM push WHERE ehash=? AND kind=?', [hash('sha256', $endpoint), $kind]); }
