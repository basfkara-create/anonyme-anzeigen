<?php
// Kopiere diese Datei nach config.php und trage deine Werte ein.
// config.php wird NIE ins Internet-Repository hochgeladen.
return [
  'driver'     => 'mysql',               // 'mysql' (IONOS) oder 'sqlite' (nur zum Testen)
  'db_host'    => 'dbXXXX.db.1and1.com', // Host aus IONOS (Datenbank anzeigen)
  'db_name'    => 'dboXXXXXXXX',
  'db_user'    => 'dboXXXXXXXX',
  'db_pass'    => 'HIER_PASSWORT',
  'sqlite_path'=> __DIR__.'/../../data/test.sqlite',

  'salt'       => 'ZUFAELLIGER_LANGER_TEXT_AENDERN', // fuer IP-Hash, nie weitergeben
  'admin_key'  => 'LANGES_ADMIN_PASSWORT_AENDERN',   // fuer admin.html

  'site_name'  => 'Anonyme Anzeigen',    // Name kann spaeter geaendert werden
  'site_url'   => 'https://example.de',  // ohne / am Ende
  'mail_from'  => 'no-reply@example.de', // Absender-Adresse bei IONOS anlegen
  'smtp_pass'  => '',                    // Passwort des Postfachs mail_from (nur hier eintragen, nie im Chat)
  'debug'      => false,                 // true nur beim Testen (Code in Antwort + Log statt Mail)

  // KI-Textvorschlag aus Fotos (Groq, Schluessel beginnt mit gsk_). Leer = Funktion ist aus und unsichtbar. Schluessel nur hier eintragen, nie im Chat.
  'ai_key'     => '',
  'ai_per_day' => 60,                    // Hoechstzahl Vorschlaege pro Tag fuer die ganze Seite (Kostenbremse)

  // Grenzen fuer die Ampel im Admin (IONOS Standard-Datenbank: 2 GB, 18 Zugriffe; Performance-Datenbank: 5 GB, 40)
  'db_max_mb'   => 2048,
  'db_max_conn' => 18,

  'report_threshold' => 3,   // so viele verschiedene Meldungen verstecken eine Anzeige
  'ip_ban_days'      => 7,   // Standard-Dauer einer IP-Sperre (mobile Netze teilen IPs)
  'ip_keep_days'     => 30,  // danach wird der IP-Hash aus Anzeigen/Nutzern geloescht
  'evid_days'        => 90,  // so lange bleiben Beweise zu geloeschten Anzeigen mit Verstoss (nur im Admin sichtbar)
  'photo_keep_days'  => 90,  // Chat-Fotos werden danach geloescht (ausser sie sind Beleg einer Meldung)

  // Woerter, die im Anzeigentext nicht erlaubt sind (ganze Woerter, klein geschrieben)
  'badwords' => ['gras','koks','kokain','mdma','ecstasy','pillen','telegram','whatsapp','signal','hausbesuch','tg','wa'],
];
