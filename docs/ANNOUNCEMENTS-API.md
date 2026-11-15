# Ankündigungen: Schnittstelle für die Apps

Stand: 2026-11-15 · Gilt für `ANNOUNCEMENTS_DRIVER=account-manager` in RecipeManager, Shoppinglist, Chorelist und jeder weiteren App. Hintergrund: `docs/KONZEPT.md`, Phase 11. Webhooks und Authentifizierung sind dieselben wie bei den Haushalten (`docs/HOUSEHOLDS-API.md`, Abschnitte 1, 3.1 und 4).

Der Admin schreibt im Konto Ankündigungen (neue Funktionen, Hinweise, Wartung) für alle oder ausgewählte Dienste und wählt pro Ankündigung die Kanäle. Das Konto liefert die veröffentlichten Ankündigungen eines Dienstes per API und meldet Änderungen per Webhook; **anzeigen und versenden** (Glocke, Banner, Push, E-Mail) tut die App selbst. Gelesen-Status, Einwilligungen und Abmeldungen bleiben in der App, damit alles auch für lokale User ohne Konto funktioniert. Ohne Konto (`ANNOUNCEMENTS_DRIVER=none`; `local` und leer gelten gleich) zeigt die App keine Ankündigungen.

## 1. Einrichtung

Im Konto: Dienst mit Webhook-URL und Secret wie in `HOUSEHOLDS-API.md`, Abschnitt 1 (ohne Webhook-URL funktioniert nur der Abruf). Ankündigungen unter **Ankündigungen** im Admin-Bereich.

In der App (gleiche Variablen wie bei den Haushalten):

| Variable | Inhalt |
|---|---|
| `ANNOUNCEMENTS_DRIVER` | `account-manager` (Standard `none`; `local` und leer gelten gleich) |
| `ANNOUNCEMENTS_SEND_MAX_AGE_DAYS` | Push und E-Mail nur für Ankündigungen, die höchstens so viele Tage alt sind (Standard 7, mindestens 1), damit das erste Einschalten keine alten Neuigkeiten verschickt |
| `ACCOUNT_MANAGER_URL` | Basis-URL des Kontos, z. B. `https://konto.example.com` |
| `ACCOUNT_MANAGER_SERVICE_KEY` | Schlüssel des Dienstes im Konto, z. B. `shoppinglist` |
| `ACCOUNT_MANAGER_SECRET` | Secret des Dienstes (64 Hex-Zeichen) |

## 2. Regeln im Konto

- **Status** (abgeleitet, nicht gespeichert): **Entwurf** (`publish_at` leer), **geplant** (`publish_at` in der Zukunft), **veröffentlicht** (`publish_at` erreicht, `expires_at` leer oder in der Zukunft), **abgelaufen** (`expires_at` erreicht). Die App erhält nur veröffentlichte Ankündigungen.
- **Ziel:** `all` (alle Dienste, auch später angelegte) oder eine Auswahl von Diensten. Ein Dienst sieht nur Ankündigungen mit Ziel `all` oder in denen er ausgewählt ist.
- **Sprachen:** `de` und `en`. Pflicht ist die Grundsprache des Kontos (`APP_LOCALE`, sonst `de`); die andere ist optional (Titel und Text immer zusammen). Fehlt eine Sprache, ist ihr Wert `null` und die App nimmt die andere.
- **Kanäle:** mindestens einer von `in_app`, `banner`, `push`, `email` (Abschnitt 5).
- **Datenschutz:** Ankündigungen enthalten keine Benutzerdaten. Das Konto erfährt von den Apps nur Zahlen (Versand-Protokoll, Abschnitt 3.3), nie wer etwas gelesen oder erhalten hat.

## 3. API (App → Konto)

Basis `{ACCOUNT_MANAGER_URL}/api`, HTTP Basic mit Schlüssel und Secret des Dienstes, `Accept: application/json` (`401` mit `WWW-Authenticate: Basic`, Rate-Limit 120 Anfragen pro Minute und IP, `429`). Zeiten sind UTC im Format ISO 8601 (`2026-11-14T10:00:00Z`).

### 3.1 Ankündigung

```json
{
  "uuid": "019a8c1e-4b2d-7f3a-9e10-5c6d7e8f9a0b",
  "type": "feature",
  "title": { "de": "Neu: Wochenplan", "en": "New: weekly plan" },
  "body": { "de": "Plane die **Woche** …", "en": "Plan your **week** …" },
  "body_html": { "de": "<p>Plane die <strong>Woche</strong> …</p>", "en": "<p>Plan your <strong>week</strong> …</p>" },
  "excerpt": { "de": "Plane die Woche …", "en": "Plan your week …" },
  "channels": ["in_app", "banner", "push"],
  "link": "https://help.example.com/weekly-plan",
  "image_url": "https://konto.example.com/announcements/019a8c1e-…/image?v=3f2a9c0d1e",
  "publish_at": "2026-11-14T09:00:00Z",
  "expires_at": null,
  "updated_at": "2026-11-14T09:00:00Z"
}
```

| Feld | Bedeutung |
|---|---|
| `uuid` | Stabile ID; die App speichert sie z. B. als `account_manager_uuid` (eindeutig) |
| `type` | `feature` (neue Funktion), `info` (Hinweis), `maintenance` (Wartung); unbekannte Werte wie `info` behandeln |
| `title`, `body` | pro Sprache, `null` wenn leer; `body` ist Markdown (max. 10 000 Zeichen, Titel max. 150) |
| `body_html` | `body` als HTML (CommonMark, HTML im Text escaped, unsichere Links entfernt); die App kann es direkt einsetzen |
| `excerpt` | Anfang des Texts ohne Formatierung (max. 160 Zeichen), für Push und Banner |
| `channels` | gewählte Kanäle (Abschnitt 5); unbekannte Werte ignorieren |
| `link` | optionale URL («Mehr erfahren») |
| `image_url` | optional, absolute URL eines Bilds (JPEG, PNG, WebP, GIF, max. 2 MB). Öffentlich ohne Authentifizierung, solange die Ankündigung veröffentlicht oder abgelaufen ist; ändert sich das Bild, ändert sich `v`. PWAs können es für offline zwischenspeichern |
| `publish_at` | Zeitpunkt der Veröffentlichung, für Sortierung und die Regel für neue User (Abschnitt 5) |
| `expires_at` | optional; ab dann blendet die App die Ankündigung aus (das Konto meldet das Ablaufen nicht separat) |
| `updated_at` | Zeitpunkt der letzten Änderung **für die App**: der spätere von Änderung und `publish_at` (Abschnitt 3.2) |

### 3.2 `GET /api/announcements?since={ISO 8601}`

```json
{
  "data": [ { …Ankündigung… } ],
  "deleted": ["019a7b0c-…"],
  "server_time": "2026-11-14T10:15:00Z"
}
```

- **Ohne `since`** (erster Abruf, täglicher vollständiger Abgleich): alle veröffentlichten Ankündigungen des Dienstes, `deleted` ist leer. Die Liste ist vollständig: lokale Kopien, die fehlen, löscht die App.
- **Mit `since`:** nur Ankündigungen, die sich seit `since` geändert haben oder seither veröffentlicht wurden (Änderungszeit = später von `updated_at` und `publish_at`, Vergleich `>=`), dazu in `deleted` die UUIDs, die der Dienst seit `since` **nicht mehr** sieht: gelöscht, zurück auf Entwurf oder in die Zukunft verschoben, Dienst aus der Auswahl entfernt, Ende vorgezogen. Ankündigungen, die der Dienst nie gesehen hat (z. B. geplante, die vor der Veröffentlichung gelöscht wurden), erscheinen nicht.
- **Geplante Ankündigungen** gehen nicht verloren: Ihre Änderungszeit ist `publish_at`, sie erscheinen also im ersten Abruf nach der Veröffentlichung, auch wenn sie vorher angelegt wurden.
- **Nächstes `since`:** immer `server_time` der letzten erfolgreichen Antwort (nicht die eigene Uhr, nicht das grösste `updated_at`). Wegen `>=` kann eine Ankündigung zweimal kommen; die App speichert idempotent über `uuid` (bei gleichem `updated_at` nichts tun).
- `since` mit Zeitzone (`Z` oder `+01:00`, URL-kodiert; ein nicht kodiertes `+` wird toleriert). Ungültig → `422` (`errors.since`).
- Reihenfolge: nach `publish_at` aufsteigend.

### 3.3 `POST /api/announcements/{uuid}/deliveries`: Versand-Protokoll

Die App meldet, wie viele E-Mails bzw. Push-Mitteilungen sie für eine Ankündigung verschickt hat. Das Konto zeigt die Zahlen pro Dienst und Kanal im Admin-Bereich («Versand-Protokoll»).

```json
{ "channel": "email", "sent": 120, "failed": 3, "batch": "42" }
```

| Feld | Regeln |
|---|---|
| `channel` | Pflicht, `email` oder `push`, und muss in `channels` der Ankündigung sein (sonst `422`) |
| `sent` | Pflicht, Ganzzahl 0–1 000 000 |
| `failed` | optional, Ganzzahl 0–1 000 000, Standard 0 |
| `batch` | optional, String bis 100 Zeichen: ID des Pakets in der App. Dasselbe Paket erneut melden **ersetzt** seine Zahlen (sicher bei Wiederholungen); ohne `batch` werden die Zahlen **addiert** |

Antwort `200` mit den Summen des Dienstes für den Kanal:

```json
{ "data": { "channel": "email", "sent": 120, "failed": 3 } }
```

- `404` für unbekannte UUIDs, Entwürfe, geplante Ankündigungen und solche für andere Dienste; abgelaufene sind erlaubt (der Versand darf nach dem Ende fertig werden).
- Empfehlung: pro Paket der Queue (z. B. 100 Empfänger) einmal melden, mit der Paket-ID als `batch`; Fehlschläge sind unkritisch (nur Übersicht).

## 4. Webhook `announcements.changed` (Konto → App)

Zustellung, Header, Signatur und Wiederholungen wie in `HOUSEHOLDS-API.md`, Abschnitt 4.

```json
{
  "event_id": "5b1f0a3e-…",
  "type": "announcements.changed",
  "occurred_at": "2026-11-14T10:00:00.000Z",
  "data": { "announcement": { "uuid": "019a8c1e-…", "change": "published" } }
}
```

- **Auslöser** (`change`): `created` (veröffentlicht angelegt), `updated` (sichtbare Ankündigung geändert, Ziel oder Zeiten geändert, zurück auf Entwurf), `deleted`, `published` (geplante Ankündigung ist live; `announcements:publish` prüft jede Minute). Entwürfe und geplante Ankündigungen lösen nichts aus, solange sich für die Apps nichts ändert.
- **Empfänger:** jeder Dienst mit Webhook-URL und Secret, dessen Liste sich ändert (vorher oder nachher sichtbar).
- **Verarbeitung:** Der Webhook ist nur ein Anstoss. Die App ruft daraufhin 3.2 mit ihrem letzten `server_time` ab und wendet die Antwort an; `data` dient nur dem Log. Unbekannte `change`-Werte gleich behandeln, `2xx` antworten, `event_id` wie bei den Haushalten merken.
- **Fallback:** Abruf mit `since` alle **15 Minuten** (Scheduler), dazu täglich ohne `since`. So heilen verlorene Webhooks und Apps ohne Webhook-URL funktionieren.

## 5. Kanäle und Verhalten der App

| Kanal | Verhalten |
|---|---|
| `in_app` | Glocke mit Zähler (ungelesene) und Liste «Neuigkeiten» (Titel, Text, Bild, Link, Datum). In den PWAs offline lesbar (lokale Kopie, Bild zwischenspeichern) |
| `banner` | Einmal oben in der App (Muster wie der Verknüpfungs-Hinweis): Titel, `excerpt`, Link, schliessen. Geschlossen = für diesen User erledigt |
| `push` | Web Push der App (`VAPID_*`) mit Titel und `excerpt`; nur an User, die Push für Neuigkeiten eingeschaltet haben. Klick öffnet die Neuigkeit in der App (bei `in_app`), sonst `link` |
| `email` | Versand durch die App an ihre User (eigener Mailer), nur an bestätigte Adressen. Einstellung pro User `announcement_emails`: `all` (alle Neuigkeiten), `maintenance` (nur Wartung, **Standard**) oder `none`. Jede Mail hat einen signierten Abmeldelink (Bestätigungsseite, dazu `List-Unsubscribe` für Ein-Klick); er setzt `none`, damit kommen auch keine Wartungshinweise mehr |

Für alle Kanäle:

- **Gelesen/ausgeblendet** speichert die App pro User (`announcement_reads`: `announcement_id`, `user_id`, `read_at`, `dismissed_at`), auch für User ohne Konto.
- **Neue User** sehen keine Ankündigungen mit `publish_at` vor ihrer Registrierung in der App, **ausser** `maintenance` (solange nicht abgelaufen).
- **Versand von Push und E-Mail** genau einmal pro Ankündigung, Kanal und User, sobald die App sie das erste Mal veröffentlicht sieht und sie höchstens `ANNOUNCEMENTS_SEND_MAX_AGE_DAYS` alt ist: Kanal atomar beanspruchen, Empfänger einzeln in `announcement_deliveries` reservieren, per Queue in kleinen Paketen; danach Zahlen per 3.3 melden (eine `batch`-ID pro Paket). Später geänderte Ankündigungen werden nicht erneut versendet; nach `expires_at` nichts mehr versenden.
- Ausblenden: abgelaufene (`expires_at`) und in `deleted` gemeldete bzw. im vollständigen Abruf fehlende Ankündigungen. Die lokale Kopie wird **nur ausgeblendet** (`withdrawn_at`), nie gelöscht: Taucht sie wieder auf, wird sie wieder angezeigt, aber nicht erneut versendet; Gelesen-Status und Versand bleiben erhalten.

## 6. Verhalten bei Ausfall des Kontos

Die App zeigt den letzten gespiegelten Stand weiter an. Fehlgeschlagene Abrufe sind unkritisch; der nächste Abruf mit dem letzten erfolgreichen `server_time` holt alles nach. Ohne Konto bleiben Glocke und Banner leer.

## 7. Checkliste für eine App

- [ ] `.env`: `ANNOUNCEMENTS_DRIVER=account-manager`, `ACCOUNT_MANAGER_URL`, `ACCOUNT_MANAGER_SERVICE_KEY`, `ACCOUNT_MANAGER_SECRET`, für Push `VAPID_SUBJECT`/`VAPID_PUBLIC_KEY`/`VAPID_PRIVATE_KEY` (einmal erzeugen, nie ändern). Queue-Worker und Scheduler müssen laufen.
- [ ] Tabellen `announcements` (lokale Kopie mit `account_manager_uuid`, `updated_at` des Kontos, `withdrawn_at`), `announcement_reads` und `announcement_deliveries`; `server_time` des letzten Abrufs speichern (z. B. Cache).
- [ ] Befehl `account-manager:sync-announcements` alle 15 Minuten (mit `since`) und täglich vollständig; Webhook `announcements.changed` löst ihn sofort aus.
- [ ] Glocke und Liste «Neuigkeiten», Banner einmalig, Regel für neue User (ausser `maintenance`).
- [ ] Push nur mit Einwilligung, E-Mail nach `announcement_emails` (Standard `maintenance`), Abmeldelink setzt `none`, Versand per Queue, Zahlen per 3.3 melden.
- [ ] Tests: Abruf mit/ohne `since`, `deleted` (ausblenden und wieder einblenden ohne erneuten Versand), Signatur des Webhooks, neue User, Einwilligungen, Versandfenster, kein doppelter Versand.
