<?php
declare(strict_types=1);
/* Beweise zu gemeldeten Anzeigen. Eigene Tabelle, die nur die Admin-Seite liest: was hier liegt, ist nie oeffentlich.
   until=0: Beschwerde ist offen, bleibt liegen. until>0: Verstoss, wird dann von selbst geloescht. */
function ensure_evid(): void {
  static $d = false; if ($d) return; $d = true; ensure_adphotos();
  $my = cfg('driver', 'mysql') !== 'sqlite'; $big = $my ? 'MEDIUMTEXT' : 'TEXT';
  try { db()->exec('CREATE TABLE IF NOT EXISTS evid (id '.($my ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT').", ad_id INT NOT NULL, created INT NOT NULL, until INT NOT NULL DEFAULT 0, why VARCHAR(60) NOT NULL, txt $big NULL, data $big NULL, thumb $big NULL".($my ? ', INDEX idx_evid_ad (ad_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : ')')); } catch (Throwable $e) { /* schon da */ }
}
/** Vor dem Loeschen oder Aendern aufrufen. $keep: Fotos, die an der Anzeige bleiben. $force: auch ohne offene Beschwerde */
function ev_save(int $ad, string $why, array $keep = [], bool $force = false): void {
  if (!$force && !n_rep($ad)) return;
  ensure_evid(); $a = q('SELECT * FROM ads WHERE id=?', [$ad])->fetch(); if (!$a) return;
  if ((int)q('SELECT COUNT(*) FROM evid WHERE ad_id=?', [$ad])->fetchColumn() >= 60) return;   // niemand soll damit den Speicher fuellen
  $t = $a['nick'].' (Nutzer '.(int)$a['user_id'].') · '.$a['cat'].' · '.$a['city'].(($p = price_txt($a)) !== '' ? ' · '.$p : '').' · eingestellt '.date('d.m.Y H:i', (int)$a['created'])."\n".$a['text'];
  $l = q('SELECT txt FROM evid WHERE ad_id=? AND data IS NULL ORDER BY id DESC LIMIT 1', [$ad])->fetchColumn();
  if ($l !== $t) q('INSERT INTO evid (ad_id,created,why,txt) VALUES (?,?,?,?)', [$ad, time(), $why, $t]);
  $keep = array_map('intval', $keep);
  q('INSERT INTO evid (ad_id,created,why,data,thumb) SELECT ad_id, ?, ?, data, thumb FROM adphotos WHERE ad_id=?'.($keep ? ' AND id NOT IN ('.implode(',', $keep).')' : '').' ORDER BY pos, id', [time(), $why, $ad]);
}
/** Beschwerde wird geschlossen. Verstoss: noch evid_days aufheben, sonst sofort weg */
function ev_close(int $ad, bool $bad): void {
  ensure_evid();
  if (!$bad) { q('DELETE FROM evid WHERE ad_id=? AND until=0', [$ad]); return; }
  $r = q("SELECT reason, evidence, created FROM reports WHERE ad_id=? AND status='open' ORDER BY id", [$ad])->fetchAll();
  if ($r) q('INSERT INTO evid (ad_id,created,why,txt) VALUES (?,?,?,?)', [$ad, time(), 'Beschwerde', mb_substr(implode("\n", array_map(fn($x) => date('d.m.Y H:i', (int)$x['created']).': '.$x['reason'].($x['evidence'] ? "\n".$x['evidence'] : ''), $r)), 0, 20000)]);
  q('UPDATE evid SET until=? WHERE ad_id=? AND until=0', [time() + 86400 * (int)cfg('evid_days', 90), $ad]);
}
function ev_purge(int $now): void {
  ensure_evid(); q('DELETE FROM evid WHERE until>0 AND until<?', [$now]);
  q("DELETE FROM evid WHERE until=0 AND created<? AND ad_id NOT IN (SELECT ad_id FROM reports WHERE status='open')", [$now - 3600]);
}
/** Anzeige der Beweise zu einer Anzeige im Admin */
function ev_html(int $ad, string $key): string {
  ensure_evid(); $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); $o = $p = '';
  foreach (q('SELECT id, created, why, txt FROM evid WHERE ad_id=? ORDER BY id', [$ad])->fetchAll() as $e) {
    $u = 'admin.php?key='.urlencode($key).'&evid='.(int)$e['id'];
    if ($e['txt'] === null) $p .= '<a target=_blank href="'.$u.'"><img src="'.$u.'&t=1" style="height:110px;border-radius:6px" alt="Beweisfoto"></a>';
    else $o .= '<div style="margin:6px 0"><small>'.$h($e['why']).', '.date('d.m. H:i', (int)$e['created']).'</small><br>'.preg_replace('/\[Foto #(\d+)\]/', '<a target=_blank href="admin.php?key='.urlencode($key).'&photo=$1">[Foto #$1]</a>', nl2br($h($e['txt']))).'</div>';
  }
  return $o.$p === '' ? '' : '<div style="background:#eef3fb;border-left:4px solid #1a56c4;padding:6px 10px;margin:8px 0"><b>🔒 Gesicherte Beweise</b> <small>(sieht nur der Admin)</small>'.$o.($p ? '<div style="display:flex;flex-wrap:wrap;gap:6px;margin:6px 0">'.$p.'</div>' : '').'</div>';
}
