<?php
declare(strict_types=1);
/* Ampel fuer den Admin: Wie nah ist die Seite an ihren Grenzen? Gespeichert werden nur Summen pro Minute, nichts ueber einzelne Besucher. */
const DBFAIL = __DIR__.'/dbfail.php';   // Datei statt Datenbank: sie muss auch gehen, wenn die Datenbank niemanden mehr annimmt
function db_failed(): void {
  try { $t = @file_get_contents(DBFAIL) ?: ''; if ($t === '' || strlen($t) > 20000) $t = "<?php exit; ?>\n"; @file_put_contents(DBFAIL, $t.time()."\n", LOCK_EX); } catch (Throwable $e) {}
}
function db_fails(int $since): int { return count(array_filter(explode("\n", (string)@file_get_contents(DBFAIL)), fn($x) => ctype_digit($x) && (int)$x >= $since)); }

/** Nach jeder Anfrage: Anzahl und Rechenzeit dieser Minute, die Anzeigenliste zusaetzlich einzeln */
function load_note(string $a): void {
  if (empty($GLOBALS['dbup'])) return;
  $ms = (int)round((microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000); $m = intdiv(time(), 60);
  if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();   // der Besucher wartet darauf nicht
  $l = $a === 'list' ? 1 : 0; $v = [$ms, $l, $l * $ms, $m];
  $up = fn(): int => q('UPDATE loadstat SET n=n+1, ms=ms+?, ln=ln+?, lms=lms+? WHERE m=?', $v)->rowCount();
  try {
    try { $n = $up(); } catch (Throwable $e) { db()->exec('CREATE TABLE IF NOT EXISTS loadstat (m INT NOT NULL PRIMARY KEY, n INT NOT NULL, ms BIGINT NOT NULL, ln INT NOT NULL, lms BIGINT NOT NULL)'); $n = 0; }
    if ($n < 1) { try { q('INSERT INTO loadstat (n,ms,ln,lms,m) VALUES (1,?,?,?,?)', $v); } catch (Throwable $e) { $up(); } }
    health_watch();
  } catch (Throwable $e) { error_log('loadstat: '.$e->getMessage()); }
}
function health_size(): int {
  if (cfg('driver', 'mysql') === 'sqlite') return (int)@filesize((string)cfg('sqlite_path'));
  return (int)q('SELECT SUM(data_length+index_length) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn();
}
/** Stufe: 0 gruen, 1 gelb, 2 rot */
function lvl(float $v, float $y, float $r): int { return $v >= $r ? 2 : ($v >= $y ? 1 : 0); }

/** ['lvl', 'rows'=>[[Stufe, Name, Stand, was tun]], 'cap'=>geschaetzte Besucher oder 0, 'peak'=>Abfragen in der staerksten Minute] */
function health(): array {
  $de = fn($x, $d = 0) => number_format((float)$x, $d, ',', '.'); $from = intdiv(time() - 86400, 60); $rows = [];
  try { $m = q('SELECT m, n, ms, ln, lms FROM loadstat WHERE m>=?', [$from])->fetchAll(); } catch (Throwable $e) { $m = []; }
  $n = $ms = $ln = $lms = $peak = $busy = 0; $hr = [];
  foreach ($m as $x) {
    $n += $x['n']; $ms += $x['ms']; $ln += $x['ln']; $lms += $x['lms']; $peak = max($peak, (int)$x['n']); $busy = max($busy, (int)$x['ms']);
    $h = intdiv((int)$x['m'], 60); $hr[$h][0] = ($hr[$h][0] ?? 0) + $x['ln']; $hr[$h][1] = ($hr[$h][1] ?? 0) + $x['lms'];
  }
  // 1. Tempo: langsamste Stunde, wenn dort genug Aufrufe waren
  $av = $ln ? $lms / $ln : 0; foreach ($hr as $x) if ($x[0] >= 20) $av = max($av, $x[1] / $x[0]);
  $l = $ln >= 20 ? lvl($av, 700, 2000) : 0;
  $rows[] = [$l, 'Tempo', $ln < 20 ? 'noch zu wenig Aufrufe zum Messen' : 'Liste in '.($av < 50 ? 'unter 0,05' : $de($av / 1000, 2)).' Sekunden fertig (langsamste Stunde)', $l ? 'Claude bitten, die Anzeigenliste schneller zu machen. Reicht das nicht, größeres Paket bei IONOS.' : ''];
  // 2. Gleichzeitige Zugriffe
  $mx = max(1, (int)cfg('db_max_conn', 18)); $c = $busy / 60000; $f = db_fails(time() - 86400);
  $l = max(lvl($c, $mx * .28, $mx * .55), $f >= 5 ? 2 : ($f ? 1 : 0));
  $rows[] = [$l, 'Gleichzeitige Zugriffe', 'höchstens '.$de($c, 1).' von '.$mx.($f ? ', '.$f.'-mal keine Verbindung zur Datenbank' : ', keine Abweisungen'), $l ? 'Bei IONOS die Performance-Datenbank dazubuchen (40 statt 18 Zugriffe) und Claude Bescheid sagen.' : ''];
  // 3. Speicher
  $mb = health_size() / 1048576; $mm = max(1, (int)cfg('db_max_mb', 2048)); $l = lvl($mb / $mm, .6, .85); $wk = '';
  $g = q("SELECT k, v FROM meta WHERE k LIKE 'sz:%' AND k>=? ORDER BY k LIMIT 1", ['sz:'.date('Ymd', time() - 14 * 86400)])->fetch();   // Vorhersage aus den letzten 14 Tagen
  if ($g && ($dd = (time() - strtotime(substr($g['k'], 3))) / 86400) >= 3 && ($pd = ($mb - (float)$g['v']) / $dd) > 0.01) {
    $t = max(0, $mm - $mb) / $pd; $l = max($l, $t < 14 ? 2 : ($t < 60 ? 1 : 0));
    $wk = ', beim jetzigen Tempo voll in '.($t < 14 ? 'etwa '.max(1, (int)$t).' Tagen' : ($t < 90 ? 'etwa '.(int)round($t / 7).' Wochen' : ($t < 730 ? 'etwa '.(int)round($t / 30).' Monaten' : 'mehr als 2 Jahren')));
  }
  $ph = q('SELECT COUNT(*) AS n, AVG(LENGTH(data)+LENGTH(thumb)) AS s FROM adphotos')->fetch(); $s = (float)($ph['s'] ?? 0) ?: 400000;
  $rows[] = [$l, 'Speicher', $de($mb, $mb < 10 ? 1 : 0).' von '.$de($mm).' MB ('.$de(100 * $mb / $mm, $mb / $mm < .1 ? 1 : 0).' %), Platz für etwa '.$de(floor(max(0, $mm - $mb) * 1048576 / $s / 100) * 100).' Fotos'.$wk, $l ? 'Claude bitten, die Fotos aus der Datenbank in Dateien umzuziehen. Das hilft länger als eine 5-GB-Datenbank. Ist sie voll, kann niemand mehr etwas einstellen.' : ''];
  // 4. Anzeigen: die Liste liest hoechstens 5000
  $ad = (int)q("SELECT COUNT(*) FROM ads WHERE status='ok' AND expires>?", [time()])->fetchColumn(); $l = lvl($ad, 3000, 4500);
  $rows[] = [$l, 'Anzeigen', $de($ad).' von 5.000 online', $l ? 'Claude bitten, die Suche umzubauen. Über 5.000 verschwinden die ältesten aus der Liste.' : ''];
  // 5. KI: hoechstens gelb, die Seite laeuft auch ohne
  if (ai_on()) {
    $d = (int)q('SELECT COALESCE(SUM(n),0) FROM rate WHERE k=?', ['aiday:'.date('Ymd')])->fetchColumn(); $dm = max(1, (int)cfg('ai_per_day', 60)); $l = $d >= $dm * .8 ? 1 : 0;
    $rows[] = [$l, 'KI (Foto und Stimme)', $d >= $dm ? 'Tagesgrenze erreicht: '.$dm.' von '.$dm.' heute' : $d.' von '.$dm.' heute', $l ? 'Passiert das oft, bei Groq auf den bezahlten Tarif wechseln. Die Seite läuft trotzdem normal weiter.' : ''];
  }
  // Vorsichtige Schaetzung: 10 Abfragen je Besucher und Minute, hoechstens 5 Zugriffe gleichzeitig
  $cap = $n >= 100 ? (int)(min(5, $mx * .28) * 60000 / (10 * max(20, $ms / $n))) : 0;
  return ['lvl'=>max(array_column($rows, 0)), 'rows'=>$rows, 'cap'=>$cap >= 100 ? (int)(floor($cap / 50) * 50) : $cap, 'peak'=>$peak];
}
/** Alle 30 Minuten: wird es schlechter, bekommt der Betreiber eine Mitteilung (KI ausgenommen) */
function health_watch(): void {
  $o = meta_get('hw'); [$ts, $was] = array_pad(array_map('intval', explode('|', $o)), 2, 0); if ($ts > time() - 1800) return;
  if ($o === '') { try { q('INSERT INTO meta (k,v) VALUES (?,?)', ['hw', time().'|0']); } catch (Throwable $e) {} return; }
  if (q('UPDATE meta SET v=? WHERE k=? AND v=?', [time().'|'.$was, 'hw', $o])->rowCount() < 1) return;   // ein anderer Aufruf prueft schon
  q('DELETE FROM loadstat WHERE m<?', [intdiv(time() - 7 * 86400, 60)]);
  $k = 'sz:'.date('Ymd'); if (meta_get($k) === '') { meta_set($k, (string)round(health_size() / 1048576, 2)); q("DELETE FROM meta WHERE k LIKE 'sz:%' AND k<?", ['sz:'.date('Ymd', time() - 60 * 86400)]); }
  $bad = array_filter(health()['rows'], fn($r) => $r[0] > 0 && !str_starts_with($r[1], 'KI')); $l = $bad ? max(array_column($bad, 0)) : 0;
  if ($l !== $was) meta_set('hw', time().'|'.$l);
  if ($l <= $was) return;
  $t = ($l === 2 ? '🔴 Ampel ist rot' : '🟡 Ampel ist gelb').': Seite kommt an ihre Grenze'; $b = implode("\n", array_map(fn($r) => $r[1].': '.$r[2].'. '.$r[3], $bad));
  if (!push_to('admin', 0, fn($x) => [$t, $b, []], 'api/admin.php#ampel', 'ampel')) send_mail(admin_to(), $t, $b."\n\nAnsehen: ".admin_link()."\n");
}
/** Karte fuer die Admin-Seite */
function health_html(): string {
  $x = health(); $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); $col = ['#1e8e3e', '#f2b600', '#d93025']; $l = $x['lvl'];
  $lamp = ''; foreach ([2, 1, 0] as $i) $lamp .= '<i style="display:block;width:24px;height:24px;border-radius:50%;background:'.($i === $l ? $col[$i].';box-shadow:0 0 9px '.$col[$i] : '#4a4f57').'"></i>';
  $o = '<div class=c id=ampel><div style="display:flex;gap:14px;align-items:center"><div role=img aria-label="Ampel: '.['grün', 'gelb', 'rot'][$l].'" style="flex:none;background:#22262c;border-radius:12px;padding:7px;display:grid;gap:5px">'.$lamp.'</div><div><b style="font-size:18px">'.['Alles im grünen Bereich', 'Gelb: bald etwas ändern', 'Rot: jetzt handeln'][$l].'</b><br>'
    .($x['cap'] ? 'Reicht zurzeit für <b>'.($x['cap'] >= 1000 ? 'über 1.000' : 'etwa '.$x['cap']).' Besucher gleichzeitig</b> <small>(vorsichtig geschätzt)</small>' : '<small>Wie viele Besucher gleichzeitig gehen, zeige ich nach den ersten 100 Abfragen.</small>')
    .'<br><small>Stärkste Minute in 24 Std.: '.$x['peak'].' Abfragen, etwa '.($x['peak'] ? max(1, (int)round($x['peak'] / 10)) : 0).' Besucher</small></div></div><div style="margin-top:8px">';
  foreach ($x['rows'] as $r) $o .= '<div style="display:flex;gap:9px;padding:7px 0;border-top:1px solid #eee"><i style="flex:none;width:12px;height:12px;border-radius:50%;margin-top:4px;background:'.$col[$r[0]].'"></i><div><b>'.$h($r[1]).':</b> '.$h($r[2]).($r[3] !== '' ? '<br><small style="color:#7a4b00">→ '.$h($r[3]).'</small>' : '').'</div></div>';
  return $o.'</div></div>';
}
