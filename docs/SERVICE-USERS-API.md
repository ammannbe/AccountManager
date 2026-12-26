# Benutzer pro Dienst: Schnittstelle für die Apps

Stand: 2026-12-26 · Gilt für RecipeManager, Shoppinglist, Chorelist und jede weitere App mit `ACCOUNT_MANAGER_REPORT_USERS=true`. Hintergrund: `docs/KONZEPT.md`, Phase 10. Authentifizierung wie bei Haushalten und Freischaltungen (`docs/HOUSEHOLDS-API.md`, Abschnitt 1).

Die Apps melden dem Konto ihre User, auch lokale ohne Konto bzw. ohne Verknüpfung mit dem Anmeldedienst. Das Konto zeigt sie im Admin-Bereich unter «Benutzer pro Dienst» (wer nutzt noch einen lokalen Login, wer ist verknüpft, wer war lange nicht mehr da). Das Konto schickt nichts davon an andere Dienste; die Daten dienen nur der Übersicht der Admins.

## 1. Einrichtung

Im Konto: Dienst mit Secret (wie für Haushalte und Freischaltungen). Nichts weiter.

In der App:

| Variable | Inhalt |
|---|---|
| `ACCOUNT_MANAGER_REPORT_USERS` | `true` (Standard `false`) |
| `ACCOUNT_MANAGER_URL` | Basis-URL des Kontos, z. B. `https://konto.example.com` |
| `ACCOUNT_MANAGER_SERVICE_KEY` | Schlüssel des Dienstes im Konto, z. B. `shoppinglist` |
| `ACCOUNT_MANAGER_SECRET` bzw. die Variable, die die App schon für Haushalte/Freischaltungen nutzt | Secret des Dienstes (64 Hex-Zeichen) |

Alle Aufrufe: HTTP Basic mit Schlüssel und Secret des Dienstes, `Accept: application/json`, JSON-Body. Der Dienst ergibt sich aus dem Schlüssel; jede Route betrifft nur die User dieses Dienstes. Rate-Limit wie bei den anderen Routen: 120 Anfragen pro Minute und IP (`429` mit `Retry-After`).

## 2. User-Objekt

```json
{
  "id": "123",
  "email": "anna@example.test",
  "name": "Anna",
  "oidc_sub": "4f0c2b9e-7d1a-4c55-9a0e-2b6f8d3c1a77",
  "last_login_at": "2026-11-14T10:00:00+00:00",
  "created_at": "2026-01-01T00:00:00+00:00"
}
```

| Feld | Regeln |
|---|---|
| `id` | Pflicht, ID des Users in der App, String (Zahlen werden angenommen und als String gespeichert), höchstens 100 Zeichen, eindeutig pro Dienst |
| `email` | Pflicht, gültige E-Mail-Adresse, höchstens 255 Zeichen; das Konto speichert sie in Kleinbuchstaben (die Spalte im Konto ist nullable, nur für spätere Konnektoren ohne Adresse; für die Apps bleibt das Feld Pflicht) |
| `name` | optional/`null`, höchstens 255 Zeichen |
| `oidc_sub` | optional/`null`; gesetzt, wenn der User in der App mit dem Anmeldedienst verknüpft ist |
| `last_login_at` | optional/`null`, ISO 8601 |
| `created_at` | optional/`null`, ISO 8601 (Erstellung in der App) |

Jede Meldung ersetzt alle Felder: fehlende oder `null`-Felder werden geleert (z. B. `oidc_sub: null` nach dem Lösen der Verknüpfung).

## 3. Endpunkte

### 3.1 `PUT /api/service-users`: vollständiger Abgleich

```json
{ "users": [ { …User… }, … ], "complete": true }
```

- `users`: Pflicht, Liste (auch leer), höchstens **5000** Einträge, keine doppelte `id`.
- `complete`: optional, Standard `true`.
- Header `X-Sync-Started-At` (ISO 8601): optional, Beginn des Abgleichs.

Das Konto aktualisiert bzw. legt alle gemeldeten User an und setzt bei jedem `synced_at` auf die aktuelle Zeit. Ist `complete` `true`, löscht es danach alle User des Dienstes mit `synced_at` **vor** dem Beginn des Abgleichs. Beginn = `X-Sync-Started-At`, ohne Header die Zeit der Anfrage; ein Zeitpunkt in der Zukunft wird auf die aktuelle Zeit gekürzt.

Antwort `200`:

```json
{ "upserted": 3, "removed": 1 }
```

**Mehr als 5000 User (Teile):** Die App merkt sich vor dem ersten Teil die Startzeit und schickt sie bei **jedem** Teil als `X-Sync-Started-At`. Alle Teile ausser dem letzten mit `"complete": false` (nichts wird gelöscht), der letzte mit `"complete": true`. Gelöscht werden dann genau die User, die seit der Startzeit weder in einem Teil noch per `POST` gemeldet wurden. Bricht ein Abgleich ab, bleibt der alte Stand plus die bereits gemeldeten Teile; der nächste Abgleich räumt auf. Zwischen Startzeit und Uhr des Kontos sollte kein grosser Versatz liegen (die App kann die Startzeit z. B. ein paar Sekunden früher setzen; das verhindert nur das Löschen veralteter Einträge, nie das Behalten gemeldeter).

Bis 5000 User genügt eine Anfrage ohne Header und ohne `complete`.

### 3.2 `POST /api/service-users`: einen User melden

Body: ein User-Objekt (Abschnitt 2). Nach Login, Registrierung, Änderung von Name oder E-Mail sowie Verknüpfen/Lösen. Antwort `200`:

```json
{ "ok": true }
```

### 3.3 `DELETE /api/service-users/{id}`: User gelöscht

`{id}` = ID in der App (URL-kodiert). Antwort `204`, auch wenn das Konto die ID nicht kennt.

### 3.4 Fehler

| Status | Bedeutung |
|---|---|
| `401` | Schlüssel oder Secret fehlt bzw. falsch (`WWW-Authenticate: Basic`) |
| `422` | Validierung: `{"message": "…", "errors": {"users.3.email": ["…"]}}` (bei `POST` ohne Präfix `users.N.`), ungültiger Header unter `X-Sync-Started-At`; es wird nichts gespeichert |
| `429` | Rate-Limit |

## 4. Zuordnung im Konto

Ein gemeldeter User gehört zu einer Person (User des Kontos) in dieser Reihenfolge:

1. **Gespeicherte Zuordnung** (Personenregister, nur durch Admins des Kontos): «Als Person importieren» (automatisch, über die E-Mail-Adresse), «Person zuordnen» bzw. CSV-Abgleich (manuell) oder «Zuordnung lösen» (manuell ohne Person: bleibt ohne Person, bis ein Admin wieder zuordnet oder die App eine Identität meldet, siehe unten).
2. Sonst berechnet: gleiche `oidc_sub`, sonst gleiche E-Mail-Adresse (Gross-/Kleinschreibung egal).

Die gespeicherte Zuordnung ist nicht Teil des User-Objekts: `PUT` und `POST` ersetzen nur die Felder aus Abschnitt 2 und lassen sie stehen, auch wenn sich E-Mail oder Name ändern oder `oidc_sub` geleert wird.

**Die Identität geht der gespeicherten Zuordnung vor.** Meldet eine App (`PUT` oder `POST`) für einen User mit gespeicherter Zuordnung eine **neue** `oidc_sub` (vorher leer oder eine andere), ist das App-Konto nachweislich mit dieser Identität verknüpft:

- Gehört die Identität der zugeordneten Person, fällt die gespeicherte Zuordnung weg; ab dann gilt die berechnete (gleiche Person, Liste «automatisch (berechnet)»).
- Gehört sie einer **anderen** Person, gewinnt die Identität: die gespeicherte Zuordnung fällt ebenfalls weg, die berechnete zeigt auf die Person der Identität. Das Konto schreibt einen Eintrag ins Änderungsprotokoll (ohne handelnde Person; Dienst, ID in der App, bisherige und neue Person-ID, keine Adressen oder Namen) und zeigt in der Liste 30 Tage lang «Zuordnung durch Anmeldedienst ersetzt» (bis ein Admin neu zuordnet, importiert oder löst).
- Das gilt auch für eine **gelöste** Zeile: die verknüpfte Identität ist stärker als das «Zuordnung lösen» eines Admins.
- Hat keine Person im Konto diese Identität, bleibt die gespeicherte Zuordnung; die Liste zeigt «Anmeldedienst-Identität ohne Person».

Eine Meldung mit unveränderter `oidc_sub` ändert die Zuordnung nie: ordnet ein Admin danach von Hand neu zu, überlebt das alle weiteren Abgleiche, bis die App wieder eine andere Identität meldet. Für bestehende Zeilen wendet `php artisan service-users:reconcile-links` (mit `--dry-run` nur anzeigen) dieselbe Regel einmalig auf alle Zeilen mit `oidc_sub` und gespeicherter Zuordnung an (nach dem Deploy; wiederholbar, ein zweiter Lauf ändert nichts mehr, setzt aber spätere Handzuordnungen gegen die Identität wieder zurück). Löscht die App den User (`DELETE` oder nicht mehr gemeldet beim vollständigen Abgleich), verschwindet die Zuordnung mit dem Eintrag; die Person im Konto bleibt. Für die Apps ändert sich nichts. Die Liste im Admin-Bereich zeigt Dienst, Name, E-Mail, «Verknüpft» (`oidc_sub` gesetzt), das zugeordnete Konto (mit Link), letzte Anmeldung und Erstellung; Filter nach Dienst, verknüpft ja/nein, mit/ohne Konto und «seit X Tagen nicht angemeldet» (inkl. nie). Beim Dienst stehen Anzahl und Anteil der verknüpften User.

Wird ein Dienst im Konto gelöscht, werden seine gemeldeten User mitgelöscht.

**Lokale User im Konto löschen:** Für gemeldete User ohne `oidc_sub` gibt es in «Benutzer pro Dienst» «Lokalen App-User löschen» (Admins und Moderatoren der Stufe 3). Das Konto ruft dann die App synchron mit `app_user.deleted` auf (`ENTITLEMENTS-API.md` 5.3, mit `external_id` = `id` aus Abschnitt 2). Bei `deleted` oder `not_found` entfernt es den Eintrag sofort; der nächste vollständige Abgleich bringt ihn nicht zurück, weil die App den User gelöscht hat und ihn nicht mehr meldet. Bei Ablehnung oder Fehler bleibt der Eintrag. Verknüpfte User (mit `oidc_sub`) löscht das Konto nur über die Person (`user.deleted`).

## 5. Verhalten der App

- Einzelmeldungen (`POST`, `DELETE`) über die Queue mit 3 Versuchen und wachsenden Abständen; Fehler dürfen Login, Registrierung und Profil nie stören.
- Vollständiger Abgleich per Befehl `account-manager:report-users`, täglich geplant.
- Nur Felder aus Abschnitt 2 melden, keine weiteren Profildaten.
