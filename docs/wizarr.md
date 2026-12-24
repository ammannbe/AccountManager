# Emby über Wizarr anbinden

[Wizarr](https://github.com/wizarrrr/wizarr) legt User per Einladungslink automatisch auf dem
Medienserver an (Emby, Jellyfin, Plex u. a.), mit zeitlich begrenzter Mitgliedschaft und REST-API.
Im AccountManager ist das der Konnektor `wizarr` (Phase 9, `docs/KONZEPT.md` 5.5): Beim Freigeben
erstellt das Konto eine Einladung und mailt den Link, beim Sperren deaktiviert es den User, beim
Entfernen löscht es ihn. Von Hand verknüpfte User (bestehende Wizarr-User) löscht es nie und
deaktiviert sie nur mit der Einstellung «Verknüpfte User auch deaktivieren».

## 1. Wizarr in Portainer starten

Portainer → Stacks → Add stack → Web editor:

```yaml
services:
  wizarr:
    image: ghcr.io/wizarrrr/wizarr:latest
    container_name: wizarr
    restart: unless-stopped
    ports:
      # Nur lokal, der Reverse Proxy leitet z. B. https://einladung.<domain> hierher.
      - "127.0.0.1:5690:5690"
    volumes:
      - wizarr-data:/data
    environment:
      - PUID=1000
      - PGID=1000
      - TZ=Europe/Zurich
      # Eigene Anmeldung von Wizarr behalten: Pocket ID bietet keinen Forward-Auth-Proxy,
      # und mit true meldet /login jeden Besucher als Admin an.
      - DISABLE_BUILTIN_AUTH=false

volumes:
  wizarr-data:
```

Ohne Reverse Proxy auf dem Docker-Host die Zeile `ports` auf `- "5690:5690"` ändern (dann aber nur
im internen Netz erreichbar machen). Update: Stack → «Pull and redeploy».

## 2. Wizarr einrichten

1. `https://einladung.<domain>` öffnen und das Admin-Konto anlegen (Passkey möglich).
2. In Emby einen API-Schlüssel erstellen (Emby-Dashboard → Erweitert → API-Schlüssel).
3. In Wizarr unter den Einstellungen den Medienserver «Emby» mit URL und API-Schlüssel hinzufügen.
4. Optional den Einladungs-Assistenten anpassen (App-Download, Hinweise) und von Hand eine Einladung
   testen.
5. Wizarr → Einstellungen → API-Schlüssel: einen Schlüssel «AccountManager» erstellen und kopieren
   (wird nur einmal angezeigt).
6. Die IDs nachschlagen, die der AccountManager braucht (Swagger-Oberfläche unter
   `https://einladung.<domain>/api/docs/`, oder mit curl):

   ```bash
   curl -s -H "X-API-Key: <schlüssel>" https://einladung.<domain>/api/servers    # id des Emby-Servers
   curl -s -H "X-API-Key: <schlüssel>" https://einladung.<domain>/api/libraries  # optional: ids der Bibliotheken
   curl -s -H "X-API-Key: <schlüssel>" https://einladung.<domain>/api/version    # installierte Version
   ```

## 3. Im AccountManager als Dienst erfassen

Admin-Bereich → Dienste → Neu:

| Feld | Wert |
|---|---|
| Name | Emby |
| Schlüssel | `emby` |
| Typ | Extern (Konten werden dort verwaltet) |
| URL | Adresse des Emby-Servers («Öffnen» im Portal, sobald das Konto besteht) |
| Gruppe | leer (Emby nutzt kein SSO) |
| Selbstregistrierung | aus |
| Freigabe nötig | an |
| Konnektor | Wizarr |
| Wizarr-URL | vom AccountManager aus erreichbar, z. B. `https://einladung.<domain>` |
| Öffentliche Wizarr-URL | nur falls die Wizarr-URL intern ist: Basis der Einladungslinks |
| API-Schlüssel | aus Schritt 2.5 (wird verschlüsselt gespeichert und nie wieder angezeigt; leer lassen = behalten) |
| Server-ID in Wizarr | `id` aus `/api/servers` |
| Bibliotheks-IDs | optional, `id`s aus `/api/libraries`; leer = alle aktivierten Bibliotheken |
| Einladung gültig für | 1, 7 oder 30 Tage oder unbegrenzt (Wizarr kennt nur diese Werte) |
| Dauer des Zugangs | optional, Tage; danach beendet Wizarr den Zugang selbst. Leer = unbegrenzt (empfohlen: Sperren läuft über das Konto) |
| Downloads / Live-TV erlauben | nach Wunsch |
| Verknüpfte User auch deaktivieren | aus (empfohlen, `connector_config.suspend_linked_users`): Sperren lässt von Hand verknüpfte User in Wizarr unverändert und mailt den Admins, sie von Hand zu deaktivieren. An: Sperren deaktiviert auch sie; Wizarr löscht sie dabei unter Umständen (siehe Abschnitt 5) |

## 4. Ablauf

| Im Konto | Beim Konnektor | In Wizarr (API) |
|---|---|---|
| Zugang freigegeben (bzw. aktiv angelegt) | `provision` | Einladung für eine Nutzung erstellen; der User erhält den Link per Mail und sieht ihn im Portal unter «Meine Dienste», bis er ihn benutzt hat |
| alle 15 Minuten (`connectors:check`) | Einladungen prüfen | benutzte Einladung → Wizarr-User suchen, ID und Benutzername am Zugang speichern; abgelaufene Einladung → im Portal «Einladung abgelaufen» |
| gesperrt | `suspend` | eigener User (aus einer Einladung des Kontos): deaktivieren; verknüpfter User: nichts, Mail an die Admins «von Hand deaktivieren» (Protokoll «Von Hand»), ausser mit «Verknüpfte User auch deaktivieren»; noch offene Einladung widerrufen (löschen) |
| entsperrt | `resume` | nur einen vom Konto deaktivierten User wieder aktivieren; hat Wizarr einen vom Konto selbst zugeordneten User gelöscht, neue Einladung; verknüpfter, nicht deaktivierter User: Mail an die Admins «von Hand wieder aktivieren» |
| Zugang entfernt oder User gelöscht | `deprovision` | eigenen User löschen bzw. offene Einladung widerrufen; einen verknüpften User nie löschen (nur die Verknüpfung geht mit dem Zugang, Hinweis im Protokoll) |

- Jeder Schritt läuft über die Queue mit Wiederholungen (6 Versuche über rund 5 Stunden) und steht im
  Konnektor-Protokoll (Admin-Bereich → Konnektor-Protokoll, oder auf der User-Seite beim Zugang).
  Schlägt ein Schritt endgültig fehl, erhalten die Admins eine Mail; «Erneut versuchen» gibt es im
  Protokoll und beim Zugang.
- Fehler, die eine Wiederholung nicht behebt (falscher API-Schlüssel, ungültige Server-ID,
  Weiterleitung, fehlende Einstellungen), schlagen sofort fehl.
- «Erneut versuchen» beim Zugang führt den Schritt zum aktuellen Status nochmals aus: bei offener
  Einladung wird sie nochmals gemailt, nach einer abgelaufenen gibt es eine neue. Ein aktiver User
  wird dabei nicht aktiviert (`enable` nur nach einer Sperre durch das Konto).
- Kann das Konto eine benutzte Einladung keinem Wizarr-User zuordnen, erhalten die Admins einmal
  eine Mail; dann die Wizarr-User-ID beim Zugang unter «ID im Dienst» von Hand eintragen (siehe
  «Bestehende User verknüpfen»).
- Einen Dienst löschen entfernt die Konten in Wizarr nicht (die Zugänge verschwinden ohne Ereignis);
  vorher die Zugänge einzeln entfernen.

### Bestehende User verknüpfen

Hat jemand schon einen User in Emby/Wizarr, beim Hinzufügen (oder Bearbeiten) des Zugangs unter
«ID im Dienst» die **Wizarr-User-ID** (Zahl, Wizarr → Users bzw. `GET /api/users`) oder den
**Wizarr-Benutzernamen** eintragen. Leer lassen sendet eine Einladung.

- Der Konnektor löst den Wert zuerst auf: eine Zahl als Wizarr-User-ID, sonst als Benutzername
  (exakt, `GET /api/users?username=`), danach «Benutzername im Dienst» und die E-Mail-Adresse des
  Users (`?email=`). Nur ein eindeutiger Treffer zählt. Gespeichert werden die numerische ID und,
  falls leer, der Benutzername; es gibt **keine** Einladung und **kein** `enable` (ein bestehender
  User ist schon aktiv; Wizarr meldet bei Emby für solche User sonst «Enable failed or not
  supported …»). Die User-Seite zeigt «Verknüpft mit Wizarr-User juna (ID 10)».
- Ein verknüpfter User gehört nicht dem Konto: Entfernen löscht ihn nie (Protokoll «… not deleted
  (not created by the connector), manage in Wizarr»), Sperren lässt ihn ohne «Verknüpfte User auch
  deaktivieren» unverändert und mailt den Admins (User-Seite: «In Wizarr nicht deaktiviert: … von
  Hand deaktivieren»); beim Entsperren folgt die Mail «wieder aktivieren». Als eigener User gilt nur
  ein User aus einer eingelösten Einladung des Kontos (`connector_data.origin = invitation`, ältere
  Zugänge: `redeemed_at` ohne `matched_at`); ein von Hand eingetragener Wert gilt immer als
  verknüpft, auch nach einer nicht zuordenbaren Einladung.
- Die Emby-User-ID (GUID) ist nicht die Wizarr-User-ID; sie funktioniert nur, falls sie zufällig als
  Benutzername oder die E-Mail passt.
- Ohne Treffer schlägt der Schritt sofort fehl (Mail an die Admins: «Wizarr-User "…" nicht
  gefunden …»); «ID im Dienst» und «Benutzername im Dienst» bleiben unverändert, es wird keine
  Einladung erstellt. Wert korrigieren und «Erneut versuchen».
- Ist noch eine Einladung offen, verknüpft der nächste `connectors:check` (oder «Erneut versuchen»)
  den eingetragenen User und widerruft die Einladung. Ein unbekannter Wert wird dabei nur einmal
  gemeldet.
- Neu eingeladen wird nur, wenn das Konto selbst weiss, dass der User weg ist: ein vom Konto
  zugeordneter User (eingelöste Einladung oder aufgelöster Eintrag, `connector_data.matched_id`), den
  Wizarr beim Sperren gelöscht hat oder der beim Entsperren nicht mehr existiert. Ein von Hand
  eingetragener, nie bestätigter Wert führt nie zu einer Einladung.

## 5. Annahmen zur Wizarr-API (gegen die installierte Version prüfen)

Umgesetzt nach dem Quellcode von Wizarr **v2026.10.1** (`app/blueprints/api/api_routes.py` und
`models.py`; die API gibt es seit v2025.8). Vor dem produktiven Einsatz mit `/api/version` die
Version prüfen und in `/api/docs/` die folgenden Punkte vergleichen. Die Tests
(`tests/Feature/WizarrConnectorTest.php`) bilden genau diese Antworten nach.

| Annahme | Verwendet für |
|---|---|
| Header `X-API-Key: <schlüssel>`, alle Pfade unter `/api`, JSON | alle Aufrufe |
| `POST /api/invitations` mit `server_ids` (Pflicht), `expires_in_days` (nur 1, 7, 30, sonst «nie»), `duration` (Tage als Text oder `"unlimited"`), `unlimited`, `library_ids`, `allow_downloads`, `allow_live_tv` → `201 {message, invitation: {id, code, url, expires, …}}` | Einladung erstellen |
| `unlimited` bedeutet **beliebig oft verwendbar** (in `is_invite_valid`: benutzt und nicht unlimited = ungültig), nicht «unbegrenzter Zugang», wie die API-Beschreibung sagt; Standard der API ist `true`. Das Konto sendet immer `unlimited: false` | Einladung nur einmal nutzbar |
| `invitation.url` ist ein Pfad (`/j/<code>`), kein absoluter Link; `expires` ist UTC ohne Zeitzone | Link = öffentliche URL (bzw. Wizarr-URL) + Pfad |
| `GET /api/invitations` → `{invitations: [{id, code, status (pending/used/expired), used_at, used_by, …}]}` | Einlösung erkennen |
| `used_by` ist ein Text aus dem User-Objekt; bei v2026.10 die Standarddarstellung `<User 12>` (Flask-SQLAlchemy). Das Konto liest daraus die ID, sonst vergleicht es den Text mit dem Benutzernamen, sonst die E-Mail-Adresse des Users mit der in Wizarr | Wizarr-User zuordnen |
| `GET /api/users` (optional `?username=`, `?email=`, je exakt) → `{users: [{id, username, email, server, server_type, expires, created_at}]}`; die Liste enthält **keinen** Einladungscode und keinen Status «deaktiviert» | Zuordnung |
| `POST /api/users/{id}/disable` → `200 {message}`. Bis **v2026.12.2** (geprüft im Quellcode der Tags v2026.10.1 und v2026.12.2): liefert `disable_user()` `False`, **löscht** Wizarr den User (`delete_user()`, auch auf dem Medienserver, ohne Bestätigung) und meldet `… deleted (disable not supported by server)`; `False` heisst *jeder* Fehlschlag (User ohne Server, Emby/Jellyfin-Aufruf `GET /Users/<id>` bzw. `POST /Users/<id>/Policy` mit Fehler oder anderem Status als 200/204), nicht nur ein Servertyp ohne Deaktivieren. Seit `main` vom 2026-12-24 (PR #1585, noch nicht veröffentlicht): löschen nur noch bei Servertypen ohne Deaktivieren (Plex, Navidrome, Drop); ein fehlgeschlagenes Deaktivieren gibt `502` und lässt den User. Emby und Jellyfin unterstützen Deaktivieren (`Policy.IsDisabled`) | Sperren nur eigener User (verknüpfte nur mit «Verknüpfte User auch deaktivieren»); bei «deleted» vergisst das Konto die User-ID (Status «Konto im Dienst gelöscht»), der Zugang bleibt gesperrt und lädt beim Entsperren neu ein; `502` wird wiederholt |
| `POST /api/users/{id}/enable` → `200 {message}`, auch bei Misserfolg (`Enable failed or not supported …`, gleicher Emby-Aufruf wie beim Deaktivieren); Route `/users/<int:user_id>/…`, eine nicht-numerische oder unbekannte ID gibt `404` | Entsperren nur nach einer Sperre durch das Konto (Status `suspended`); Misserfolg = endgültiger Fehler mit Mail an die Admins |
| `DELETE /api/users/{id}`, `DELETE /api/invitations/{id}` → `200`, `404` wenn nicht vorhanden | Entfernen, Einladung widerrufen (404 gilt als erledigt) |
| `401` bei falschem Schlüssel, `400` bei fehlender oder ungültiger Server-ID | sofortiger Fehler |

Bekannte Grenzen: Wizarr synchronisiert die User-Liste bei `GET /api/users` nur, wenn der letzte
Abgleich alt ist; eine eben eingelöste Einladung kann deshalb erst bei einem späteren Lauf zugeordnet
werden (der Lauf wiederholt sich alle 15 Minuten). Der Status «deaktiviert» ist über die API nicht
lesbar; das Konto merkt sich seinen eigenen Stand.

## 6. Ohne API (Rückfall)

Konnektor «Von Hand»: Die Admins erhalten bei jedem Schritt eine Mail (Konto erstellen, sperren,
reaktivieren, löschen), erstellen die Einladung in Wizarr selbst, schicken den Link und tragen den
Benutzernamen beim Zugang ein. Hinweise für die User (z. B. «Die Einladung folgt per Mail») gehen in
«Hinweise für den User» und erscheinen im Portal.
