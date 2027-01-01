# Emby direkt anbinden

Der AccountManager verwaltet die User eines Emby-Servers direkt über die Emby-REST-API (Konnektor
`emby`, `docs/KONZEPT.md` 5.5). Wizarr wird nicht mehr verwendet. Beim Freigeben legt das Konto den
Emby-User mit dem Benutzernamen der Person (`vorname.nachname`) an und übernimmt die Einstellungen
eines Vorlage-Users, beim Sperren deaktiviert es ihn, beim Entfernen löscht es ihn, aber nur User,
die es selbst erstellt hat. Das Passwort setzt die Person selbst im Portal; es wird nie gemailt
oder gespeichert. Die Emby-User erscheinen unter «Benutzer pro Dienst».

## 1. Emby vorbereiten

1. **API-Schlüssel:** Emby-Dashboard → Erweitert → API-Schlüssel → «Neuer API-Schlüssel», Name z. B.
   «AccountManager». Der Schlüssel hat Admin-Rechte; er gehört nur in den AccountManager (wird dort
   verschlüsselt gespeichert und nie wieder angezeigt).
2. **Vorlage-User:** einen User anlegen, z. B. `0_VORLAGE`, mit allen Einstellungen, die neue User
   erhalten sollen: Bibliotheken, Rechte (Wiedergabe, Downloads, Live-TV, Fernzugriff,
   Transkodierung …), Jugendschutz (Altersfreigabe, gesperrte Tags, Medien ohne Freigabe), Anzahl
   Streams, Sprache von Audio und Untertiteln, Ansichten. Den Vorlage-User **deaktivieren** und mit
   einem langen Passwort versehen; er erscheint nicht unter «Benutzer pro Dienst».
3. Erreichbarkeit: Der AccountManager muss Emby erreichen (intern z. B. `http://emby:8096`, sonst
   die öffentliche Adresse). Emby beantwortet die API je nach Version auch unter `/emby/…`; falls
   die Adresse ohne Pfad nicht geht, die URL mit `/emby` am Ende eintragen.

## 2. Dienst im AccountManager

Admin-Bereich → Dienste → Neu bzw. den bestehenden Emby-Dienst bearbeiten (nur Admins):

| Feld | Wert |
|---|---|
| Typ | Extern |
| URL | öffentliche Adresse von Emby (Ziel von «Öffnen» im Portal) |
| Gruppe | leer (Emby nutzt kein SSO) |
| Selbstregistrierung / Freigabe nötig | nach Wunsch (üblich: aus / an) |
| E-Mail-Adresse nötig | aus, falls auch Personen ohne E-Mail (nur gelistet) Emby erhalten sollen |
| Konnektor | Emby (direkt über die Emby-API) |
| Emby-URL | vom AccountManager aus erreichbar; nur `http`/`https`, ohne Zugangsdaten |
| Öffentliche Emby-URL | optional, falls die Emby-URL intern ist (sonst gilt die URL des Dienstes) |
| API-Schlüssel | aus Schritt 1.1 (leer lassen = behalten; nach einem Wechsel des Konnektors Pflicht) |
| Vorlage-User | Name oder ID des Vorlage-Users, z. B. `0_VORLAGE` |
| Snapshot verwenden | aus: der Vorlage-User wird bei jedem neuen User live gelesen (der Snapshot gilt nur, wenn es ihn nicht mehr gibt); an: immer der gespeicherte Snapshot |
| Ausgeblendete Emby-User | optional, Namen, die nicht unter «Benutzer pro Dienst» erscheinen (z. B. Admin- oder Dienstkonten) |
| Verknüpfte User auch deaktivieren | aus (empfohlen): Sperren lässt verknüpfte User aktiv und mailt den Admins; an: Sperren deaktiviert auch sie (Emby-Administratoren nie) |

Speichern, dann oben:

- **«Verbindung testen»** ruft `GET /System/Info` und `GET /Users` auf und zeigt Servername, Version
  und Anzahl User (keine Schlüssel).
- **«Vorlage übernehmen»** liest den Vorlage-User einmal und speichert seine Einstellungen
  verschlüsselt als Snapshot; das Formular zeigt danach, was übernommen wurde (Bibliotheken, Rechte,
  Jugendschutz, Streams, Sprache). Nach Änderungen an der Vorlage in Emby erneut ausführen. Eintrag
  im Änderungsprotokoll.

Was nie übernommen wird: das Admin-Recht (immer aus), «deaktiviert» (immer aus), Anmelde- und
Passwort-Reset-Anbieter, Sperrstatus und Fehlversuche, die Geräteliste der Vorlage (neue User dürfen
alle Geräte nutzen), das Passwort. Anzeige-Einstellungen und die Startseite speichert Emby pro Gerät
bzw. App (`/DisplayPreferences`); sie werden **nicht** kopiert. Bibliotheken (`EnabledFolders`,
`EnableAllFolders`) werden unverändert übernommen.

## 3. Ablauf

| Im Konto | In Emby (API) |
|---|---|
| Zugang aktiv (freigegeben, aktiv angelegt, Einladung) | User mit dem Benutzernamen der Person erstellen (`POST /Users/New`), sofort ein zufälliges Passwort setzen (nirgends gespeichert), dann Policy und Konfiguration der Vorlage (`POST /Users/{id}/Policy`, `/Configuration`) |
| gesperrt | eigener User: `Policy.IsDisabled = true` und laufende Wiedergaben beenden; verknüpfter User: nur mit «Verknüpfte User auch deaktivieren», sonst Mail an die Admins (Protokoll «Von Hand») |
| entsperrt | nur einen vom Konto deaktivierten User wieder aktivieren; sonst Mail an die Admins bzw. nichts |
| Zugang entfernt oder Person gelöscht | eigenen User löschen (`DELETE /Users/{id}`); verknüpfte User nie (Hinweis im Protokoll; ausdrücklich nur mit «Emby-User löschen», Abschnitt 5) |
| alle 15 Minuten (`connectors:check`) | Emby-User unter «Benutzer pro Dienst» auflisten |

- **Benutzername:** Emby erhält genau den Benutzernamen der Person. Fehlt er (ältere Personen), gibt
  es kein Emby-Konto: der Schritt schlägt einmal endgültig fehl (eine Mail an die Admins), die
  User-Seite zeigt «Benutzername fehlt». Benutzernamen setzen, dann beim Zugang «Erneut versuchen».
- **Name schon vergeben:** Gibt es in Emby schon einen User mit diesem Namen, übernimmt ihn das
  Konto **nicht**: der Schritt schlägt fehl mit dem Hinweis, ihn von Hand zu verknüpfen (unten).
- **Wiederholungen:** Jeder Schritt läuft über die Queue (6 Versuche über rund 5 Stunden); falscher
  Schlüssel, Weiterleitung, fehlende Einstellungen oder Vorlage schlagen sofort fehl. Scheitert das
  Einrichten nach dem Erstellen, löscht das Konto den neuen User wieder; ein späterer Versuch
  erstellt ihn genau einmal. Ging nur die Antwort verloren, macht der nächste Versuch mit diesem User
  weiter (nur solange er sich nie angemeldet hat).
- **Einladungen:** Dienste mit Emby in einer Einladung funktionieren ohne Weiteres: die bestätigte
  Person erhält den Benutzernamen der Einladung und damit den Emby-User.
- **Einladung ohne E-Mail:** Hat der Emby-Dienst «E-Mail-Adresse nötig» aus und enthält die
  Einladung nur solche Dienste, ist sie «ohne E-Mail» (Schalter «E-Mail-Bestätigung verlangen» aus,
  Standard 7 Tage, `INVITATION_LIFETIME_DAYS_NO_EMAIL`). Die eingeladene Person gibt auf der
  Einladungsseite Namen und ihr **Emby-Passwort** ein; das Konto erstellt sofort die Person (nur
  gelistet), den Emby-User wie oben und setzt dann ihr Passwort (`POST /Users/{id}/Password`), alles
  in derselben Anfrage. Ist Emby nicht erreichbar oder lehnt ab, bleibt nichts zurück (ein schon
  erstellter Emby-User wird wieder gelöscht) und der Link bleibt gültig. Danach meldet sie sich in
  Emby mit dem Benutzernamen (`vorname.nachname`, auf der Abschlussseite) und diesem Passwort an;
  vergisst sie es, setzt ein Admin oder Moderator ab Stufe 2 ein Initialpasswort (unten).

### Bestehende User verknüpfen

Hat jemand schon einen Emby-User, beim Zugang unter «ID im Dienst» die **Emby-User-ID** (Emby →
Benutzer → User öffnen, `userId=…` in der Adresse) oder den **Emby-Benutzernamen** eintragen. Der
Konnektor sucht ihn, speichert ID und Namen und behandelt ihn als **verknüpft**: nie löschen, nur mit
«Verknüpfte User auch deaktivieren» deaktivieren. Unbekannte Werte schlagen endgültig fehl; ein
Emby-User gehört höchstens zu einem Zugang.

## 4. Passwort

- **Selbst im Portal:** «Meine Dienste» → Emby → «Passwort für Emby setzen»: neues Passwort zweimal,
  mindestens 12 Zeichen. Nur mit aktivem Zugang und einer Anmeldung über Pocket ID in den letzten
  15 Minuten (sonst erst neu anmelden), höchstens 5 Versuche pro Minute. Das Passwort geht direkt an
  Emby (`POST /Users/{id}/Password`), wird nicht gespeichert, nicht über die Queue geschickt und
  nicht protokolliert; das Änderungsprotokoll vermerkt nur «Passwort im Dienst gesetzt». Die Seite
  dient auch als «Passwort vergessen».
- **«Passwort-Hinweis»** (Admins und Moderatoren, die die Person verwalten; User-Seite beim Zugang):
  Mail an die Person, wie sie das Passwort im Portal setzt. Kein Passwort, kein Zurücksetzen.
- **Auf der Einladungsseite** (Einladung ohne E-Mail, Abschnitt 3): das Passwort zweimal,
  mindestens 12 Zeichen; es geht direkt an Emby, wird nicht gespeichert, nicht über die Queue
  geschickt und nicht protokolliert (auch nicht in Fehlermeldungen oder im Konnektor-Lauf); das
  Änderungsprotokoll vermerkt nur «Passwort im Dienst gesetzt» (Einladung, ohne handelnde Person).
- **Personen ohne Login** (ohne E-Mail bzw. ohne Identität in Pocket ID, «nur gelistet»): Der Dienst
  braucht «E-Mail-Adresse nötig» aus; Admins oder Moderatoren ab Stufe 2 erteilen den Zugang im
  Admin-Bereich, der Emby-User entsteht wie oben, es geht keine Mail an die Person. Beim Zugang gibt
  es dann **«Initialpasswort setzen»**: ein zufälliges, gut abtippbares Passwort (4×5 Zeichen) wird
  sofort in Emby gesetzt und **einmal** angezeigt, um es persönlich zu übergeben. Es wird nirgends
  gespeichert oder protokolliert; das Änderungsprotokoll vermerkt nur, wer es gesetzt hat. Für
  Personen mit Login gibt es diese Aktion nicht (sie setzen es selbst).

## 5. Benutzer pro Dienst

`connectors:check` (alle 15 Minuten) listet alle Emby-User (`GET /Users`) unter «Benutzer pro
Dienst»: ID, Name, letzte Anmeldung, erstellt; ohne E-Mail und ohne Identität. Nicht aufgelistet:
der Vorlage-User und die «Ausgeblendeten Emby-User». In Emby gelöschte User verschwinden (die Person
bleibt). Gehört ein Emby-User zu einem Zugang, ist die Zeile dieser Person zugeordnet; alle anderen
lassen sich wie gemeldete App-User zuordnen oder als Person übernehmen (Personenregister). «Lokalen
App-User löschen» gibt es für Emby-Zeilen nicht (das ist der Webhook an Apps); Emby-User löscht nur
die ausdrückliche Aktion unten.

Die Spalte **«Anmeldedienst»** zeigt bei gemeldeten App-Usern, ob das Konto in der App mit dem
Anmeldedienst (Pocket ID) verknüpft ist (Haken bzw. rotes Kreuz). Emby- und Vaultwarden-Zeilen kennen
keine solche Verknüpfung (der Konnektor listet sie selbst): sie zeigen einen neutralen Strich und
erscheinen beim Filter «Anmeldedienst» weder unter «verknüpft» noch unter «nicht verknüpft».

### Emby-User löschen (nur Admins)

Für Emby-User, die weg sollen, auch für **verknüpfte und aus Wizarr übernommene**, die der Konnektor
nie löscht. Unwiderruflich: Emby löscht den User mit Wiedergabeverlauf, Favoriten und Einstellungen
(`DELETE /Users/{id}`); nur ein Backup des Servers bringt ihn zurück.

- **Wo:** auf der Personenseite beim Emby-Zugang («Emby-User löschen») oder unter «Benutzer pro
  Dienst» bei Emby-Zeilen **ohne Person und ohne Zugang** (die Emby-User, die noch niemandem
  gehören). Zeilen mit Person bzw. Zugang löscht man auf der Personenseite.
- **Bestätigung:** Der Dialog nennt den Emby-User (Name, ID), die Person (falls vorhanden) und ob der
  AccountManager ihn erstellt hat; zur Bestätigung den Emby-Namen eintippen (Gross-/Kleinschreibung
  egal). Unmittelbar vor dem Löschen liest das Konto den User nochmals aus Emby; heisst er inzwischen
  anders, wird nichts gelöscht.
- **«Zugang im Konto ebenfalls entfernen»** (Personenseite, Standard an): entfernt danach den Zugang
  der Person, ohne Emby ein zweites Mal aufzurufen. Aus: Der Zugang bleibt und zeigt «Konto im Dienst
  gelöscht»; «Erneut versuchen» würde einen neuen Emby-User mit dem Benutzernamen erstellen.
- **Nie:** der Vorlage-User (`template_user` bzw. der Snapshot) und Emby-Administratoren (Meldung
  schon beim Öffnen; zuerst in Emby das Administrator-Recht entfernen).
- Danach verschwindet die Zeile unter «Benutzer pro Dienst» (auch beim nächsten Abgleich). Kennt
  Emby den User schon nicht mehr (`404`), räumt das Konto nur auf (kein zweiter Aufruf). Scheitert
  Emby (Fehler, nicht erreichbar), bleibt alles unverändert.
- **Änderungsprotokoll** «Konto im Dienst gelöscht» mit Admin, Dienst, Emby-ID, Person (falls
  vorhanden), Herkunft und ob der Zugang entfernt wurde; keine Schlüssel oder Namen.
- **Nicht angeboten:** Moderatoren (alle Stufen; auch direkte Aufrufe werden auf dem Server
  abgelehnt), Sammelaktion für mehrere User, automatisches Löschen. Das Entfernen eines Zugangs bzw.
  Löschen einer Person löscht weiterhin nur selbst erstellte Emby-User (Abschnitt 3).

### Profilbild

Der Avatar der Person (`docs/avatars.md`) geht an jeden ihrer Emby-User (erstellt, verknüpft oder
aus Wizarr übernommen; das Bild macht einen verknüpften User nicht zum eigenen): `POST
/Users/{id}/Images/Primary` mit dem gespeicherten Bild **Base64-codiert** im Body und seinem Typ als
`Content-Type` (`image/jpeg`, bei transparenten Avataren `image/png`),
Entfernen mit `DELETE /Users/{id}/Images/Primary` (`404` = kein Bild). Ein neuer Emby-User bekommt
es direkt nach dem Anlegen als eigener Job; schlägt das fehl, bleibt die Einrichtung erfolgreich
(Protokoll auf der Personenseite, `avatars:sync` holt es nach). «Avatar aus Emby übernehmen»
(nur Admins) bzw. `avatars:import-emby <dienst>` liest `GET /Users/{id}/Images/Primary` und
speichert das Bild und verteilt es sofort wie einen Upload.

## 6. Umstieg von Wizarr

Wizarr wird nicht mehr aufgerufen. Bestehende Zugänge behalten ihre Emby-User; diese gelten danach
als verknüpft und werden vom AccountManager **nie gelöscht**.

1. Deploy: Die Migration stellt Dienste mit dem Konnektor `wizarr` auf `emby` um und behält nur
   «Verknüpfte User auch deaktivieren»; Wizarr-URL, -Schlüssel und Einladungseinstellungen
   entfallen, offene Wizarr-Läufe werden übersprungen.
2. Beim Emby-Dienst Emby-URL, API-Schlüssel und Vorlage-User eintragen, speichern, «Verbindung
   testen», «Vorlage übernehmen».
3. Probelauf:

   ```bash
   php artisan connectors:adopt-wizarr emby --dry-run
   ```

   Er zeigt pro Zugang den gefundenen Emby-User (gesucht nach dem Wizarr-Benutzernamen, dann dem
   «Benutzernamen im Dienst», exakt und ohne Gross-/Kleinschreibung, nur eindeutige Treffer),
   Zugänge ohne Wizarr-User (offene oder abgelaufene Einladung) und nicht gefundene.
4. Übernehmen:

   ```bash
   php artisan connectors:adopt-wizarr emby
   ```

   Gefundene Zugänge erhalten die Emby-User-ID (statt der Wizarr-ID), gelten als verknüpft, die
   Wizarr-Daten gehen. Zugänge ohne Wizarr-User verlieren die Einladungsdaten; «Erneut versuchen»
   erstellt dann den Emby-User. Nicht gefundene bleiben unverändert: beim Zugang den Emby-User unter
   «ID im Dienst» eintragen. Der Befehl ist wiederholbar (Exit-Code 2, solange etwas nicht gefunden
   wurde). Protokoll pro Zugang und ein Eintrag im Änderungsprotokoll.
5. Wizarr kann danach abgeschaltet werden.

## 7. API-Annahmen (gegen die installierte Emby-Version prüfen)

Umgesetzt nach der öffentlichen Emby-API und dem Emby-Client von Wizarr (`app/services/media/emby.py`
und `jellyfin.py`, Stand 2026-12). Die Tests (`tests/Feature/Emby*`, `tests/Concerns/FakesEmby.php`)
bilden genau diese Antworten nach; gegen einen echten Emby-Server ist noch **nichts** geprüft.

| Annahme | Verwendet für | Geprüft |
|---|---|---|
| Header `X-Emby-Token: <schlüssel>` (zusätzlich `Authorization: MediaBrowser Token="…"`), JSON, Pfade ohne `/emby`-Präfix | alle Aufrufe | nein (Wizarr verwendet dasselbe) |
| `GET /System/Info` → `{ServerName, Version, …}` | «Verbindung testen» | nein |
| `GET /Users` → Liste von UserDto `{Name, Id, Policy, Configuration, LastLoginDate, DateCreated}` (auch `{Items: […]}` wird akzeptiert); enthält auch deaktivierte und ausgeblendete User | Namenssuche, Abgleich, Übernahme | nein |
| `GET /Users/{id}` → UserDto mit `Policy` und `Configuration`; `404` für unbekannte IDs | Vorlage, Sperren | nein |
| `POST /Users/New {Name}` → UserDto mit `Id`, ohne Passwort; `400` bei vergebenem Namen | erstellen | nein (Wizarr verwendet dasselbe) |
| `POST /Users/{id}/Password {Id, CurrentPw: "", NewPw, ResetPassword: false}` setzt mit dem API-Schlüssel ein neues Passwort **ohne** das alte, auch bei einem User, der schon eines hat | zufälliges Passwort, Portal, Initialpasswort, Einladung ohne E-Mail (direkt nach dem zufälligen) | nein; Wizarr nutzt den Aufruf für neue User und zum Zurücksetzen. Falls Emby das alte verlangt: zuerst `ResetPassword: true`, dann setzen (nicht umgesetzt) |
| `POST /Users/{id}/Policy` ersetzt die ganze Policy (`IsDisabled`, `IsAdministrator`, `EnabledFolders` als Guid-Liste, …) | Vorlage, Sperren, Entsperren | nein (Wizarr verwendet dasselbe) |
| `POST /Users/{id}/Configuration` ersetzt die Konfiguration (Sprachen, Ansichten) | Vorlage | nein |
| `DELETE /Users/{id}` → `204`, `404` wenn nicht vorhanden | entfernen, «Emby-User löschen» | nein (Wizarr verwendet dasselbe) |
| Ein deaktivierter User kann mit bestehenden Sitzungen keine Anfragen mehr stellen; `GET /Sessions` (mit `UserId`) und `POST /Sessions/{id}/Playing/Stop` beenden laufende Wiedergaben | Sperren | nein; ob Emby bestehende Tokens eines deaktivierten Users sofort ablehnt, ist ungeprüft |
| `LastLoginDate`/`DateCreated` als ISO-Datum, «nie» als `0001-01-01` | «Benutzer pro Dienst» | nein |
| `401`/`403` bei falschem Schlüssel; Weiterleitungen werden nie befolgt | sofortiger Fehler | nein |
| `POST /Users/{id}/Images/Primary`: Body = Bild **Base64-codiert**, `Content-Type: image/jpeg` oder `image/png` (transparenter Avatar); `204`/`200` | Profilbild setzen | nein; so in der offenen MediaBrowser-Quelle (`ImageService.PostImage`: `Convert.FromBase64String`) und auf dev.emby.media («must be base64 encoded»). Falls die installierte Version rohe Bytes erwartet: Body ohne Base64 (nicht umgesetzt) |
| `DELETE /Users/{id}/Images/Primary` → `204`, `404` ohne Bild | Profilbild entfernen | nein |
| `GET /Users/{id}/Images/Primary` → das gespeicherte Bild (JPEG/PNG), `404` ohne Bild | «Avatar aus Emby übernehmen» | nein |

Kurztest auf dem Server (Schlüssel nur in der Shell, nicht in die History):

```bash
curl -s -H "X-Emby-Token: $EMBY_KEY" http://emby:8096/System/Info | head -c 300
curl -s -H "X-Emby-Token: $EMBY_KEY" http://emby:8096/Users | head -c 300
# Profilbild eines Test-Users (Base64-Body), dann wieder entfernen:
base64 -w0 test.jpg | curl -s -X POST -H "X-Emby-Token: $EMBY_KEY" -H 'Content-Type: image/jpeg' --data-binary @- http://emby:8096/Users/<id>/Images/Primary -w '%{http_code}\n'
# Transparenter Avatar: dasselbe mit einer PNG-Datei und -H 'Content-Type: image/png'
curl -s -X DELETE -H "X-Emby-Token: $EMBY_KEY" http://emby:8096/Users/<id>/Images/Primary -w '%{http_code}\n'
```

## 8. Sicherheit

- Der API-Schlüssel steht nur verschlüsselt in `connector_config`, geht nie an den Browser, in
  Protokolle oder Mails; nur Admins bearbeiten den Dienst, die Vorlage und den Snapshot.
- Nur `http`/`https`-Adressen ohne Zugangsdaten, keine Weiterleitungen (der Schlüssel geht nur an
  die eingetragene Adresse), 10 s Zeitlimit; IDs werden geprüft, bevor sie in einen Pfad kommen.
- Passwörter werden nie gespeichert, gemailt, über die Queue geschickt oder protokolliert.
- Emby-Administratoren werden nie automatisch deaktiviert, das Admin-Recht nie aus der Vorlage
  übernommen.
