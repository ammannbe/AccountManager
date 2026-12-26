# Avatare (Profilbilder)

Ein quadratisches Profilbild pro Person, gepflegt im Konto und verteilt an Pocket ID (und damit an
die OIDC-Apps über den `picture`-Claim) und an die Emby-User der Person (KONZEPT 5.8).

## 1. Bild setzen und entfernen

- **Selbst im Portal** («Profil» → «Profilbild»): JPEG, PNG oder WebP bis 5 MB
  (`AVATAR_MAX_UPLOAD_KB`), Häkchen «Ich bin einverstanden, dass dieses Bild in meinen Diensten
  angezeigt wird» ist Pflicht. «Bild entfernen» löscht es hier und in den Diensten.
- **Im Admin-Bereich** (Personenseite → «Avatar»): Admins und Moderatoren ab Stufe 2 für die
  Personen, die sie verwalten (nie Admins, sich selbst oder gleiche/höhere Stufen; das eigene Bild
  im Portal). «Avatar hochladen» mit Zuschneiden (Filament-Bildeditor, 1:1) und dem Häkchen «Die
  Person ist einverstanden …» (Hinweis «Nur mit Einwilligung der Person»), «Avatar entfernen»
  (Moderation), «Avatare neu verteilen». Jede Aktion prüft die Berechtigung (`manage-avatars`) auf
  dem Server und steht im Änderungsprotokoll.
- **Prüfung und Neucodierung** (`App\Avatars\AvatarImage`): der Typ kommt aus dem Inhalt (finfo),
  nicht aus Dateiname oder Browser; zu viele Pixel (`AVATAR_MAX_PIXELS`, Standard 25 Mio.) werden vor
  dem Dekodieren abgelehnt; die EXIF-Drehung wird angewendet; dann Mittelquadrat, 512 × 512 px, JPEG
  Qualität 85 mit GD. Vom Original bleibt nichts (kein EXIF/GPS, keine Kommentare, keine angehängten
  Daten); die hochgeladene Datei wird nie gespeichert.
- **Ablage:** privater Disk `local` unter `storage/app/private/avatars/<zufällige-id>.jpg` (kein
  Name im Dateinamen, nie unter `public/`, kein `storage:link`). Ausgeliefert nur über
  `GET /avatars/{user}?v=<version>` mit Login, für die Person selbst und Admins/Moderatoren ab Stufe 2
  (sonst `404`); `Cache-Control: private` (mit aktueller Version `immutable`), ETag, `nosniff`.
  Löschen der Person löscht die Datei.
- **Änderungsprotokoll:** `avatar.set` (Quelle, Einwilligung), `avatar.removed`, `avatar.imported`
  (Dienst- und Zugangs-ID), `avatar.consent_confirmed`, `avatar.synced` (Ziel, Zugangs-ID, Aktion).
  Nie Bildinhalt oder Dateiname.

## 2. Verteilung

Nur Bilder **mit Einwilligung** werden verteilt. Jeder Versand ist eine Zeile in `avatar_syncs`
(Ziel, Aktion, Version, Status, Versuche, Meldung) und ein Job `SyncAvatar` in der Queue (5 Versuche,
Abstände 1 min bis 3 h; abgelehnter Schlüssel oder unbekannter Endpunkt endgültig). Die Personenseite
zeigt den letzten Stand pro Ziel. Ein veralteter Auftrag (inzwischen neues Bild oder entfernt) wird
übersprungen.

Auslöser: Hochladen, Einwilligung bestätigen, Entfernen; eine neue Identität in Pocket ID (`oidc_sub`
gesetzt); ein Emby-Zugang bekommt seinen Emby-User (neu angelegt, von Hand verknüpft oder übernommen).
Nachholen: `php artisan avatars:sync [--user=<id>] [--dry-run] [--force]` (sendet nur, was fehlt:
Ziele mit der aktuellen Version erledigt oder in der Queue zählen nicht, `--force` sendet trotzdem;
nicht durchgegangene Entfernungen werden wiederholt).

### Pocket ID → OIDC-Apps

- `PUT /api/admin/users/{id}/profile-picture` (v3; v2: `/api/users/{id}/profile-picture`) als
  `multipart/form-data` mit dem Feld `file`; Entfernen `DELETE` auf denselben Pfad (Pocket ID zeigt
  dann sein generiertes Initialen-Bild). Der API-Schlüssel braucht `users:write` (hat er schon).
  Personen ohne Identität (`oidc_sub`) oder mit `IDENTITY_DRIVER=manual` werden übersprungen.
- Pocket ID skaliert das Bild selbst auf ein eigenes PNG und liefert es öffentlich unter
  `<POCKET_ID_URL>/api/users/{id}/profile-picture.png` aus (ohne Anmeldung, 15 min Cache). Diese URL
  steht im `picture`-Claim (Scope `profile`, ID-Token und Userinfo). **Wer die User-ID (`sub`) kennt,
  kann das Bild abrufen**; die Apps kennen den `sub`.
- Ob eine App das Bild übernimmt, entscheidet sie selbst:
  - **Forgejo:** `[oauth2_client] UPDATE_AVATAR = true` in `app.ini` übernimmt den `picture`-Claim
    bei jeder Anmeldung (Gitea-Einstellung, gegen die installierte Version prüfen).
  - **Nextcloud** (`user_oidc`): Avatar-Zuordnung über die Provider-Optionen (z. B.
    `--mapping-avatar=picture`, mit `occ user_oidc:provider --help` prüfen); sonst kein Bild.
  - **Shoppinglist, Chorelist, RecipeManager:** nicht Teil dieser Umsetzung; sie könnten den
    `picture`-Claim später beim Login übernehmen.

### Emby

Siehe `docs/emby.md` Abschnitt «Profilbild»: `POST /Users/{id}/Images/Primary` (Base64), Entfernen
`DELETE /Users/{id}/Images/Primary`. Alle Emby-User mit Zugang (erstellt, verknüpft, übernommen;
nicht beantragt, nicht entfernt) bekommen das Bild; es macht einen verknüpften User nicht zum
eigenen. Ein neuer Emby-User bekommt es direkt nach dem Anlegen; schlägt das fehl, bleibt die
Einrichtung erfolgreich (der Bild-Auftrag ist ein eigener Job).

### Ohne Profilbild

- **Vaultwarden** kennt keine Profilbilder (farbiger Kreis mit Initialen): nichts zu verteilen.
- **Apps** (Shoppinglist, Chorelist, RecipeManager): siehe oben, später über den `picture`-Claim.

## 3. Aus Emby übernehmen

Für Personen ohne Avatar mit Emby-Zugang: «Avatar aus Emby übernehmen» (Personenseite, nur Admins)
oder `php artisan avatars:import-emby <dienst> [--dry-run]`. Liest
`GET /Users/{id}/Images/Primary` (`404` = kein Bild), prüft und codiert das Bild wie einen Upload und
speichert es **ohne Einwilligung** («übernommen, Einwilligung offen»). Es wird nicht verteilt, bis
ein Admin «Einwilligung bestätigen» wählt (nachdem die Person zugestimmt hat); erst dann geht es an
Pocket ID und die übrigen Emby-User. Emby wird dabei nur gelesen. Die Person sieht im Portal den
Hinweis und kann jederzeit ein eigenes Bild hochladen oder es entfernen.

## 4. Betrieb

- Migration `add_avatars` (Spalten `users.avatar_*`, Tabelle `avatar_syncs`).
- `storage/app/private` muss beschreibbar sein und ist in der Sicherung (wie die Rechnungs-PDFs).
- PHP mit GD (JPEG, PNG, WebP) und `exif` (für die Drehung; ohne `exif` bleibt die Drehung aus).
- Die Verteilung läuft über die Queue (`queue:work` im Cron, wie die übrigen Jobs).
- Optional `.env`: `AVATAR_MAX_UPLOAD_KB` (Standard 5120), `AVATAR_MAX_PIXELS` (Standard 25000000).
