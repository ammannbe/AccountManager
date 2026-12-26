# Freischaltungen: Schnittstelle für die Apps

Stand: 2026-12-26 · Gilt für `ENTITLEMENTS_DRIVER=account-manager` und `AUTH_ADMIN_SOURCE=account-manager` in RecipeManager, Shoppinglist, Chorelist und jeder weiteren App. Hintergrund: `docs/KONZEPT.md`, Abschnitte 5.3, 5.4 und 6. Webhooks und Authentifizierung sind dieselben wie bei den Haushalten (`docs/HOUSEHOLDS-API.md`).

Das Konto (AccountManager) ist die Quelle der Wahrheit dafür, was ein User in einer App darf: Zugangsstatus, Admin-Recht und freigeschaltete Funktionen (z. B. `shoppinglist.ai`). Die App speichert den letzten Stand lokal und prüft ihn bei jeder geschützten Aktion. Ohne Konto gilt in der App die lokale Konfiguration (`ENTITLEMENTS_DRIVER=local`, `AUTH_ADMIN_SOURCE=local`).

## 1. Einrichtung

Im Admin-Bereich des Kontos:

1. **Dienste → Dienst bearbeiten:** Webhook-URL und Secret wie in `HOUSEHOLDS-API.md`, Abschnitt 1 (eine URL und ein Secret pro Dienst für alle Ereignisse). Optional **Admin-Gruppe** (z. B. `svc-recipes-admin`) als zusätzliche Information beim Anmeldedienst (z. B. für Regeln in Pocket ID). Mit `AUTH_ADMIN_SOURCE=account-manager` liest die App das Admin-Recht **nicht** aus dem `groups`-Claim, sondern aus dem Feld `admin` des Snapshots (Abschnitt 3).
2. **Dienste → Funktionen:** Funktionen anlegen. Der **Schlüssel** geht an die App und bleibt stabil (Konvention `<dienst>.<name>`, z. B. `shoppinglist.ai`; erlaubt sind Kleinbuchstaben, Ziffern und `.`, `-`, `_` als Trenner). Optional eine **Gruppe** (z. B. `feat-shoppinglist-ai`), die User mit der Funktion beim Anmeldedienst erhalten.
3. **Pläne:** Plan mit Funktionen eines Dienstes oder als Bündel über mehrere Dienste. Preisfelder sind für die spätere Abrechnung vorgesehen; Rechnungen gibt es noch nicht.
4. **User → User bearbeiten:**
   - **Dienste:** Zugang und «Admin im Dienst».
   - **Pläne:** Plan zuweisen (Beginn, optional Ende), beenden, sperren oder reaktivieren (mit E-Mail an den User).
   - **Direkt freigeschaltete Funktionen:** einzelne Funktion ohne Plan freischalten oder entziehen.
   - Abschnitt **Wirksame Freischaltungen:** was die Apps gerade erhalten.

In der App (gleiche Variablen wie bei den Haushalten):

| Variable | Inhalt |
|---|---|
| `ENTITLEMENTS_DRIVER` | `account-manager` |
| `AUTH_ADMIN_SOURCE` | `account-manager`, wenn das Admin-Recht aus dem Konto kommen soll |
| `ACCOUNT_MANAGER_URL` | Basis-URL des Kontos, z. B. `https://konto.example.com` |
| `ACCOUNT_MANAGER_SERVICE_KEY` | Schlüssel des Dienstes im Konto, z. B. `shoppinglist` |
| `ACCOUNT_MANAGER_SECRET` | Secret des Dienstes (64 Hex-Zeichen) |

## 2. Regeln im Konto

Für einen User und einen Dienst gilt:

- **Funktionen** = Funktionen dieses Dienstes aus allen **wirksamen Abos** plus die **direkt freigeschalteten** Funktionen, jeder Schlüssel einmal, alphabetisch sortiert.
  - Ein Abo ist wirksam, wenn sein Status `active` ist, `starts_at` erreicht und `ends_at` leer oder noch nicht erreicht ist. Gesperrte (`suspended`) und beendete (`ended`) Abos zählen nicht.
  - Ein Bündel-Plan schaltet in jedem Dienst nur dessen eigene Funktionen frei.
- **Admin** = Zugang ist aktiv **und** im Konto als «Admin im Dienst» markiert. Unabhängig von den Funktionen.
- **Nur mit aktivem Zugang:** Ist der Zugang `requested` oder `suspended` (oder fehlt er), sind `features` leer und `admin` ist `false`, auch wenn Abos oder direkte Freischaltungen bestehen.
- **Gruppen beim Anmeldedienst** (für Apps, die den Token lesen): Aktive Zugänge erhalten die Zugangsgruppe (`access_group`), Admins zusätzlich die Admin-Gruppe (`admin_group`), dazu die Gruppen der wirksamen Funktionen. Das Konto verwaltet nur diese Gruppen; andere Gruppen eines Users bleiben unberührt. Gruppen im Token gelten erst ab dem nächsten Login; massgebend für die Apps sind Webhook und API (auch für das Admin-Recht).
- **Lokale User ohne Identität** (ohne `oidc_sub`, z. B. Notfall-Admins) kennt die App nicht über das Konto: Für sie gibt es weder Ereignisse noch API-Antworten. Sie erhalten in der App die lokal konfigurierten Standardrechte; lokale Notfall-Admins bleiben immer Admin.

## 3. Datenmodell aus Sicht der App («Snapshot»)

Jede Antwort und jedes Ereignis enthält den vollständigen aktuellen Stand eines Users für **den aufrufenden bzw. empfangenden Dienst**:

```json
{
  "sub": "4f0c2b9e-7d1a-4c55-9a0e-2b6f8d3c1a77",
  "service": "shoppinglist",
  "status": "active",
  "admin": false,
  "features": ["shoppinglist.ai"],
  "version": 7
}
```

| Feld | Bedeutung |
|---|---|
| `sub` | `oidc_sub` des Users (User-ID beim Anmeldedienst). Die App ordnet darüber ihren lokalen User zu. |
| `service` | Schlüssel des Dienstes im Konto (zur Kontrolle; immer der eigene). |
| `status` | Zugang im Konto: `active`, `requested` (beantragt, noch nicht freigegeben), `suspended` (gesperrt) oder `none` (kein Zugang mehr, z. B. vom Admin entfernt). Unbekannte Werte (spätere Erweiterungen) behandelt die App wie `none`. |
| `admin` | `true`, wenn der User in der App Admin sein soll (nur bei `status = active`). |
| `features` | Schlüssel der freigeschalteten Funktionen (nur bei `status = active`, sonst `[]`). Unbekannte Schlüssel ignoriert die App. |
| `version` | Ganzzahl pro User **und** Dienst, steigt bei jeder Änderung des Snapshots um 1. Grundlage für Reihenfolge und Idempotenz (Abschnitt 6). |

**Datenschutz:** Mehr verlässt das Konto nicht, keine Namen, E-Mail-Adressen, Pläne, Preise, Notizen oder Sperrgründe.

## 4. API (App → Konto)

Basis und Authentifizierung wie bei den Haushalten (`HOUSEHOLDS-API.md`, Abschnitt 3.1): HTTP Basic mit Schlüssel und Secret des Dienstes, `401` mit `WWW-Authenticate: Basic realm="AccountManager"` bei falschen Angaben, Rate-Limit 120 Anfragen pro Minute und IP.

### 4.1 `GET /api/entitlements/{sub}`

Der aktuelle Snapshot eines Users für den aufrufenden Dienst. Aufruf beim (OIDC-)Login, wenn ein Ereignis fehlt oder unklar ist, und beim periodischen Abgleich.

```http
GET /api/entitlements/4f0c2b9e-7d1a-4c55-9a0e-2b6f8d3c1a77 HTTP/1.1
Authorization: Basic base64("shoppinglist:<ACCOUNT_MANAGER_SECRET>")
Accept: application/json
```

`200`:

```json
{
  "data": {
    "sub": "4f0c2b9e-7d1a-4c55-9a0e-2b6f8d3c1a77",
    "service": "shoppinglist",
    "status": "active",
    "admin": false,
    "features": ["shoppinglist.ai"],
    "version": 7
  }
}
```

Gesperrter Zugang (`200`, nur Status):

```json
{ "data": { "sub": "4f0c…", "service": "shoppinglist", "status": "suspended", "admin": false, "features": [], "version": 8 } }
```

- `404` (`{"message": "Not found."}`): `sub` unbekannt **oder** der User hat bei diesem Dienst keinen Zugang (mehr). Beides sieht gleich aus, damit kein Dienst erfährt, wer sonst im Konto ist. Die App behandelt `404` wie `status = none`: keine Funktionen, kein Admin-Recht; den User und seine Inhalte **nicht** löschen (dafür gibt es `user.deleted`).
- Das Konto rechnet vor der Antwort neu. Ist z. B. ein Abo seit dem letzten Lauf des Schedulers abgelaufen, enthält die Antwort schon den neuen Stand mit neuer Version (und der Webhook dazu geht ebenfalls raus).
- `Laravel`: `Http::withBasicAuth($key, $secret)->acceptJson()->get("{$url}/api/entitlements/".rawurlencode($sub))`.

## 5. Webhooks (Konto → App)

Zustellung, Header, Signatur und Wiederholungen wie bei den Haushalten (`HOUSEHOLDS-API.md`, Abschnitt 4): `POST` an die Webhook-URL des Dienstes, `X-Account-Manager-Event`, `-Event-Id`, `-Timestamp`, `-Signature` (`sha256=` + HMAC-SHA256 über `"{timestamp}.{body}"`), Toleranz 300 s, 8 Versuche über rund 10,5 h, Protokoll im Konto unter **Webhooks**. Reihenfolge ist **nicht** garantiert. Ausnahme: `app_user.deleted` (5.3) geht synchron, ohne Wiederholung und ohne Protokoll unter **Webhooks**.

Gemeinsames Format:

```json
{
  "event_id": "5b1f0a3e-2c4d-4e6f-8a9b-0c1d2e3f4a5b",
  "type": "entitlements.changed",
  "occurred_at": "2026-11-07T08:15:42.123Z",
  "data": { … }
}
```

### 5.1 `entitlements.changed`

```json
{
  "event_id": "5b1f0a3e-2c4d-4e6f-8a9b-0c1d2e3f4a5b",
  "type": "entitlements.changed",
  "occurred_at": "2026-11-07T08:15:42.123Z",
  "data": {
    "entitlements": {
      "sub": "4f0c2b9e-7d1a-4c55-9a0e-2b6f8d3c1a77",
      "service": "shoppinglist",
      "status": "active",
      "admin": false,
      "features": ["shoppinglist.ai"],
      "version": 7
    }
  }
}
```

- **Empfänger:** nur der betroffene Dienst (ein Ereignis pro Dienst, jedes mit eigener `event_id`), und nur, wenn der User dort einen Zugang hat oder hatte und eine Identität (`oidc_sub`) besitzt.
- **Fremder Dienst:** Stimmt `service` nicht mit dem eigenen Schlüssel (`ACCOUNT_MANAGER_SERVICE_KEY`) überein, wendet die App nichts an und antwortet `422`. Das Konto behandelt das wie jede Antwort ausser `2xx`: Es protokolliert Status und Antwort in der Zustellung und wiederholt nach der normalen Regel (alle Antworten ausser `2xx`, auch `4xx`, insgesamt 8 Versuche, danach «fehlgeschlagen»; `HOUSEHOLDS-API.md` 4.1). Ein solcher Fehler deutet auf eine falsch eingetragene Webhook-URL hin und fällt im Protokoll unter **Webhooks** auf.
- **Auslöser:** jede Änderung, die den Snapshot dieses Dienstes ändert, u. a.
  - Zugang erstellt, beantragt, freigegeben, gesperrt, reaktiviert, gelöscht (`status: "none"`), «Admin im Dienst» geändert;
  - Abo zugewiesen, geändert, gesperrt, reaktiviert, beendet oder abgelaufen; Abo beginnt (Scheduler, siehe unten);
  - Funktion direkt freigeschaltet oder entzogen;
  - Funktionen eines Plans geändert, Funktion umbenannt (neuer Schlüssel) oder gelöscht;
  - Identität verknüpft (`oidc_sub` gesetzt): erster Snapshot für die App.
- **Nichts** wird gesendet, wenn sich der Snapshot nicht ändert (z. B. Notiz geändert, Abo eines gesperrten Zugangs zugewiesen). Die Version steigt nur mit einer tatsächlichen Änderung.
- **Zeitgesteuert:** `entitlements:refresh` läuft alle 15 Minuten, beendet Abos nach `ends_at` und meldet Abos, deren `starts_at` erreicht ist. Zwischen zwei Läufen liefert die API bereits den aktuellen Stand.

### 5.2 `user.deleted`

```json
{
  "event_id": "9d2c6e1b-0a4f-4b3e-8c7d-6e5f4a3b2c1d",
  "type": "user.deleted",
  "occurred_at": "2026-11-07T09:00:00.000Z",
  "data": {
    "user": { "sub": "4f0c2b9e-7d1a-4c55-9a0e-2b6f8d3c1a77" },
    "shared_content": "transfer"
  }
}
```

- **Auslöser:** Ein Admin löscht den User im Konto (Entscheid KONZEPT 11, «Account löschen»).
- **`shared_content`** (optional, `"transfer"` | `"delete"`): Wahl des Admins für **diese** Löschung im Dialog «Geteilte Inhalte in den Apps» (Panel, User-Seite → Löschen): `transfer` = geteilte Inhalte an ein anderes Mitglied übergeben («Übergeben (an ein anderes Mitglied)»), `delete` = geteilte Inhalte löschen («Löschen»). Bei «Standard der App» (Vorgabe im Dialog) und bei Löschungen ohne Dialog (Code, Konsole) **fehlt das Feld**; dann gilt die Einstellung der App (z. B. `USER_DELETION_SHARED_HANDOVER` im RecipeManager). Private Inhalte werden in jedem Fall gelöscht.
  - **Abwärtskompatibel:** Das Feld ist neu und optional; Apps, die es nicht kennen, ignorieren es und folgen weiter ihrer Einstellung. Andere Felder kommen nicht dazu.
  - Unbekannte Werte (spätere Erweiterungen) behandelt die App wie ein fehlendes Feld (eigene Einstellung), nicht als Fehler.
  - `transfer` ohne geeignetes Mitglied (niemand sonst hat Zugriff): die App löscht den Inhalt, wie sie es auch nach ihrer Einstellung täte.
- **Empfänger:** jeder Dienst mit Webhook, in dem der User einen Zugang hat (beliebiger Status) oder früher einen hatte; ein Ereignis mit derselben `event_id` für alle. User ohne Identität lösen nichts aus.
- **Vorher** verlässt der User alle Haushalte (`household.member_removed` bzw. `household.deleted`, siehe `HOUSEHOLDS-API.md` 4.5); diese Ereignisse kommen unabhängig von `user.deleted` an.
- **Was die App tut:**
  1. Lokalen User mit dieser `sub` suchen; unbekannt → mit `2xx` quittieren, nichts tun.
  2. **Private Inhalte löschen** (nur dem User gehörend und mit niemandem geteilt), z. B. eigene Rezepte und Kochbücher ohne Freigaben, eigene Listen ohne weitere Mitglieder, Tokens und Sitzungen, Verknüpfungen (Passport-Clients/-Tokens), hochgeladene Dateien.
  3. **Geteilte Inhalte** nach `shared_content` (falls vorhanden), sonst nach App-Einstellung an einen anderen Admin des Haushalts bzw. ein anderes Mitglied übertragen oder löschen; Einzelfreigaben an den User entfernen.
  4. Den lokalen User löschen. Ein lokaler Notfall-Admin (ohne `sub`) ist nie betroffen.
  5. Idempotent: Ein erneut zugestelltes `user.deleted` findet keinen User mehr und wird quittiert.
- Den Zugang zu einem Dienst entfernen ist **kein** `user.deleted`, sondern `entitlements.changed` mit `status: "none"`: Die App sperrt den User, löscht aber keine Daten.

### 5.3 `app_user.deleted` (synchron, lokale App-User)

`user.deleted` erreicht nur User mit Identität (`sub`). Lokale App-User (in der App ohne Verknüpfung mit dem Anmeldedienst, von der App über `SERVICE-USERS-API.md` gemeldet und im Konto unter «Benutzer pro Dienst» gelistet) löscht ein Admin oder Moderator der Stufe 3 im Konto mit «Lokalen App-User löschen». Das Konto fragt die App dann **direkt** an:

- **Aufruf:** `POST` an dieselbe Webhook-URL, dieselben Header und dieselbe Signatur wie alle Ereignisse (`X-Account-Manager-Event: app_user.deleted`, `-Event-Id`, `-Timestamp`, `-Signature` = `sha256=` + HMAC-SHA256 über `"{timestamp}.{body}"`, `Content-Type: application/json`, User-Agent `AccountManager-Webhooks`, keine Weiterleitungen).
- **Synchron:** Das Konto wartet höchstens **10 s** (Verbindung 5 s) auf die Antwort, **ohne** Wiederholung und **ohne** Queue (kein Eintrag unter **Webhooks**). Jeder Aufruf hat eine neue `event_id`; ein erneuter Versuch kommt nur von Hand im Konto.

```json
{
  "event_id": "2a7e4c1d-5b3f-4e8a-9c0d-1f2e3a4b5c6d",
  "type": "app_user.deleted",
  "occurred_at": "2026-12-26T20:15:00.000Z",
  "data": {
    "user": { "external_id": "123", "email": "anna@example.test" },
    "shared_content": "transfer"
  }
}
```

| Feld | Bedeutung |
|---|---|
| `data.user.external_id` | ID des Users in der App (das `id`, das die App unter `SERVICE-USERS-API.md` gemeldet hat), immer String |
| `data.user.email` | gemeldete Adresse in Kleinbuchstaben oder `null` (zur Kontrolle, siehe `mismatch`) |
| `data.shared_content` | optional, `"transfer"` \| `"delete"` wie bei `user.deleted` (5.2); fehlt bei «Standard der App», unbekannte Werte wie fehlend behandeln |

**Antworten der App** (immer JSON):

| Antwort | Bedeutung im Konto |
|---|---|
| `200` `{"result": "deleted"}` | gelöscht: der Eintrag unter «Benutzer pro Dienst» verschwindet |
| `200` `{"result": "not_found"}` | User war schon weg: gilt als erledigt, Eintrag verschwindet (idempotent) |
| `409` `{"result": "refused", "reason": "linked"}` | User ist in der App mit dem Anmeldedienst verknüpft: nur über die Person löschen (`user.deleted`) |
| `409` `{"result": "refused", "reason": "protected"}` | Notfall-Admin oder letzter Admin der App |
| `409` `{"result": "refused", "reason": "mismatch"}` | `email` passt nicht zum User mit dieser ID in der App (Empfehlung: Vergleich ohne Gross-/Kleinschreibung; `null` passt nur zu einem User ohne Adresse) |
| alles andere | Fehler: Zeitüberschreitung, keine Verbindung, `5xx`, `401`/`403` (Signatur), anderer Status (auch `202`/`204`), kein JSON, `200` ohne oder mit unbekanntem `result`. Das Konto entfernt nichts und zeigt den Fehler |

Bei Ablehnung und Fehler bleibt der Eintrag im Konto; jede Anfrage steht im Änderungsprotokoll (wer, Dienst, `external_id`, Ergebnis, Grund, Wahl der geteilten Inhalte; keine Adressen oder Namen). Die Person im Konto (falls zugeordnet) wird nie gelöscht, nur das Konto in der App. `409` mit einem unbekannten `reason` zeigt das Konto als Ablehnung ohne Grund.

**Was die App tut:**

1. Signatur und Zeitstempel wie bei allen Ereignissen prüfen (`401` bei Fehler).
2. User mit dieser ID suchen; unbekannt → `200` `{"result": "not_found"}`.
3. Hat der User eine `sub` (verknüpft) → `409` `linked`; ist er geschützt (lokaler Notfall-Admin, letzter Admin) → `409` `protected`; passt `email` nicht → `409` `mismatch`. Dabei nichts ändern.
4. Sonst wie bei `user.deleted` (5.2, Schritte 2 bis 4): private Inhalte löschen, geteilte nach `shared_content` bzw. App-Einstellung übertragen oder löschen, den User löschen; danach `200` `{"result": "deleted"}`. Innerhalb von 10 s antworten (sonst gilt es im Konto als fehlgeschlagen, auch wenn die App fertig löscht; ein erneuter Versuch bekommt dann `not_found`).
5. **Der App-User erhält keine E-Mail** (keine Löschbestätigung, kein Hinweis): die Löschung veranlasst das Konto, und lokale User haben oft keine bestätigte Adresse.
6. Den User nicht mehr melden (`DELETE /api/service-users/{id}` ist nicht nötig; das Konto hat den Eintrag schon entfernt, ein `DELETE` schadet aber nicht).

Apps, die `app_user.deleted` noch nicht kennen, quittieren es nach 5.4 mit `2xx` ohne `result`; das Konto zeigt dann «vermutlich noch nicht unterstützt» und entfernt nichts.

### 5.4 Unbekannte Typen

Spätere Ereignistypen mit `2xx` quittieren und ignorieren.

## 6. Reihenfolge und Idempotenz

Die App speichert pro lokalem User (mit `oidc_sub`) die zuletzt angewendeten Werte. Referenz ist eine eigene Tabelle `user_entitlements` (statt Spalten auf `users`):

| Spalte | Inhalt |
|---|---|
| `user_id` | lokaler User (eindeutig, Fremdschlüssel, beim Löschen des Users mitlöschen) |
| `status` | `active`, `requested`, `suspended` oder `none` |
| `admin` | bool |
| `features` | JSON-Liste der Schlüssel |
| `version` | zuletzt angewendete Version (nullable, solange nur ein `404` bekannt ist) |
| `synced_at` | Zeitpunkt des letzten Abgleichs (optional) |

1. **Snapshot statt Delta:** Jedes `entitlements.changed` und jede API-Antwort ersetzt den gespeicherten Stand vollständig.
2. **API-Antworten sind massgebend:** Eine Antwort von 4.1 wird **immer** angewendet, unabhängig von der gespeicherten Version, und setzt die gespeicherte Version auf ihre `version` (auch wenn sie kleiner ist). Das deckt z. B. eine Wiederherstellung des Kontos aus einem Backup ab, nach der die Versionen wieder tiefer liegen.
3. **Webhooks nur mit höherer Version:** Ein `entitlements.changed` wird nur angewendet, wenn `version` **grösser** als die gespeicherte Version ist (oder noch keine gespeichert ist); sonst wird es ignoriert (trotzdem `2xx`). Im Zweifel (z. B. nach einem Backup des Kontos) gleicht der periodische Abgleich über 4.1 aus.
4. **Versionen laufen weiter:** Wird ein Zugang gelöscht und später neu erstellt, setzt das Konto die Version fort; im Normalbetrieb sieht eine App für denselben User nie wieder eine kleinere Nummer (Ausnahme: Wiederherstellung aus einem Backup, siehe 2).
5. **`404` der API** = kein Zugang: Status `none` setzen (Funktionen leer, kein Admin), Version unverändert lassen.
6. **Unbekannter `status`:** wie `none` behandeln (keine Funktionen, kein Admin), Version trotzdem übernehmen.
7. **Unbekannte `sub`** im Ereignis (User hat die App noch nie benutzt): Snapshot merken (z. B. Tabelle `account_manager_pending_entitlements`) und beim ersten Login anwenden, oder beim Login einfach 4.1 aufrufen.
8. **`event_id`** wie bei den Haushalten einige Tage merken und Doppelte ohne erneute Verarbeitung quittieren.
9. **Nach dem Anwenden** laufende Sitzungen prüfen: Bei `status != active` die Sitzungen des Users beenden bzw. die App sperren; bei entzogener Funktion die Funktion sofort ausblenden (in PWAs beim nächsten Sync).

**Prüfung in der App** (Empfehlung):

- Zugriff auf die App: `status === 'active'` (zusätzlich zum `groups`-Claim beim Login).
- Funktion: `in_array('shoppinglist.ai', $features, true)`.
- Admin mit `AUTH_ADMIN_SOURCE=account-manager`: `admin === true`; lokale Notfall-Admins bleiben Admin. Ohne gespeicherten Stand (noch nie abgeglichen) gilt: kein Admin, keine kostenpflichtigen Funktionen.

## 7. Verhalten bei Ausfall des Kontos

- Die App arbeitet mit dem **letzten gespeicherten Stand** weiter (Funktionen, Admin-Recht, Status). Ein Ausfall sperrt niemanden aus und schaltet nichts frei.
- Webhooks, die das Konto nicht zustellen konnte, wiederholt es (Abschnitt 5); was danach fehlt, holt der Abgleich.
- **Täglicher Abgleich empfohlen:** 4.1 für alle lokalen User mit `oidc_sub` (bei vielen Usern verteilt oder nur für in den letzten Tagen aktive). Fehler (Timeout, `5xx`) ändern nichts am gespeicherten Stand; `404` setzt `status = none`.
- Rückbau (`ENTITLEMENTS_DRIVER=local`, `AUTH_ADMIN_SOURCE=local`): Es gilt wieder die lokale Konfiguration; die gespeicherten Werte dürfen bleiben.

## 8. Checkliste für eine App

- [ ] Tabelle `user_entitlements` für den gespeicherten Stand (Abschnitt 6).
- [ ] `.env`: `ENTITLEMENTS_DRIVER=account-manager`, optional `AUTH_ADMIN_SOURCE=account-manager`, `ACCOUNT_MANAGER_URL`, `ACCOUNT_MANAGER_SERVICE_KEY`, `ACCOUNT_MANAGER_SECRET`; im Konto Webhook-URL, Secret, Funktionen und ggf. Admin-Gruppe gesetzt.
- [ ] Webhook-Route (dieselbe wie für die Haushalte) verarbeitet `entitlements.changed`, `user.deleted` und `app_user.deleted`, Signaturprüfung nach `HOUSEHOLDS-API.md` 4.3, Antwort `2xx`.
- [ ] Beim OIDC-Login 4.1 aufrufen und anwenden.
- [ ] Täglicher Abgleich (Scheduler).
- [ ] Prüfung bei jeder geschützten Aktion aus dem gespeicherten Stand (nicht nur aus dem Token).
- [ ] `user.deleted`: private Inhalte löschen, geteilte nach `shared_content` (optional, `transfer`|`delete`) bzw. ohne das Feld nach App-Einstellung übertragen oder löschen, User löschen.
- [ ] `app_user.deleted` (5.3): synchron antworten mit `deleted`/`not_found` bzw. `409` `refused` (`linked`, `protected`, `mismatch`), keine E-Mail an den User.
- [ ] Tests: Signatur, veraltete Version (Webhook ignoriert, API-Antwort mit kleinerer Version angewendet), fremder `service` (`422`), unbekannter `status`, `status` `suspended`/`none`, Admin-Flag mit beiden `AUTH_ADMIN_SOURCE`, `404` der API, `user.deleted` (auch doppelt und für unbekannte `sub`), `app_user.deleted` (jede Antwortklasse, doppelt = `not_found`), Verhalten bei nicht erreichbarem Konto.
