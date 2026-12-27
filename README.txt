Anonyme Anzeigen: Paket zum Hochladen (IONOS)

1. Datenbank: IONOS > Hosting > MySQL-Datenbank anlegen (neue). Notiere Host, Name, Benutzer, Passwort.
2. Datei public/api/config.example.php kopieren nach public/api/config.php und ausfuellen:
   db_host, db_name, db_user, db_pass, salt (langer Zufallstext), admin_key (langes Passwort),
   site_url (https://deine-domain.de), mail_from (E-Mail-Adresse bei IONOS anlegen).
   photo_keep_days (Standard 90): so lange bleiben Chat-Fotos. debug muss false sein. config.php NIE zu GitHub hochladen und nicht in den Chat schicken.
3. Alles aus public/ in einen Unterordner oder die Domain hochladen (index.html, api/, *.html).
   config.php per IONOS-Dateimanager/SFTP von Hand in den Ordner api/ legen.
4. Einmal aufrufen: https://deine-domain.de/api/install.php?key=DEIN_ADMIN_KEY  -> "FERTIG".
   Danach install.php vom Server loeschen.
5. Admin: https://deine-domain.de/api/admin.php  (Passwort = admin_key): gemeldete Anzeigen, sperren, Zahlen.
5b. Fotos im Chat brauchen die PHP-Erweiterung GD (bei IONOS meist aktiv). Fehlt sie, erscheint "Fotos sind auf diesem Server nicht verfuegbar".
5c. Bestehende Installation aktualisieren: install.php einmal erneut aufrufen (legt neue Tabellen/Spalten an, Daten bleiben).
5d. Anmeldung per E-Mail-Code (optional): funktioniert nur, wenn der Mailversand klappt. Test: in Profil E-Mail eintragen, Code muss ankommen (auch Spam pruefen). Beim Aktualisieren install.php erneut aufrufen (neue Tabellen sessions, logincodes).
6. Vor dem Start: impressum.html und datenschutz.html echt ausfuellen (Platzhalter!), Anwalt pruefen lassen.
