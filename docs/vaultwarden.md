# Vaultwarden anbinden

Der AccountManager verwaltet die User eines Vaultwarden-Servers über dessen Admin-API (Konnektor
`vaultwarden`, `docs/KONZEPT.md` 5.5). Die Anmeldung läuft über Pocket ID (SSO); wer hinein darf,
entscheidet die Zugangsgruppe des Dienstes, die der AccountManager pflegt. Beim Freigeben lädt das
Konto die bestätigte E-Mail-Adresse der Person in Vaultwarden ein (oder verknüpft einen schon
vorhandenen User mit dieser Adresse), beim Sperren und beim Entfernen deaktiviert es den User und
meldet ihn ab. **Ein Tresor wird nie automatisch gelöscht**; dafür gibt es nur die ausdrückliche
Aktion «Tresor in Vaultwarden löschen». Die Vaultwarden-User erscheinen unter «Benutzer pro Dienst».

## 1. Wie der Zugang funktioniert

- **Vaultwarden kann keine Gruppen prüfen.** Die Einschränkung macht Pocket ID: Der OIDC-Client
  von Vaultwarden erlaubt nur die Gruppe des Dienstes (z. B. `svc-vaultwarden`). Der
  AccountManager setzt diese Gruppe wie bei Nextcloud/Forgejo aus dem Zugang (`access_group`,
  `SyncUserGroups`): aktiv = Gruppe, angefragt/gesperrt/entfernt = keine Gruppe.
- **Vaultwarden braucht trotzdem ein Konto mit Master-Passwort.** Das Master-Passwort verschlüsselt
  den Tresor und wird nicht von Pocket ID verwaltet; die Person legt es bei der Registrierung selbst
  fest. Darum lädt der Konnektor die Adresse ein (Vaultwarden schickt die Einladungsmail), die
  Person registriert sich, und der SSO-Login wird danach über die Adresse zugeordnet
  (`SSO_SIGNUPS_MATCH_EMAIL=true`).
- **Ohne `SSO_ONLY` geht auch der Login mit Adresse und Master-Passwort.** Die fehlende Gruppe
  sperrt dann nur den SSO-Login. Deshalb deaktiviert der Konnektor den Vaultwarden-User beim
  Sperren und beim Entfernen des Zugangs (und beendet die Sitzungen). `SSO_ONLY=true` erst setzen,
  wenn das Master-Passwort-Konzept geklärt ist (Wiederherstellung, Notfallzugriff, bestehende User
  ohne SSO-Verknüpfung).

## 2. Vaultwarden vorbereiten

Umgebung von Vaultwarden (Ausschnitt):

```env
DOMAIN=https://vault.<domain>
# Admin-Panel und Admin-API: Argon2-PHC-Hash des Tokens (z. B. mit `vaultwarden hash` erzeugt).
# Der AccountManager bekommt das Token im Klartext, Vaultwarden speichert nur den Hash.
ADMIN_TOKEN='$argon2id$v=19$m=65540,t=3,p=4$…'
SIGNUPS_ALLOWED=false          # keine freie Registrierung
INVITATIONS_ALLOWED=true       # Einladungen (auch die des Admin-Panels)
SMTP_HOST=…                    # SMTP ist nötig, sonst gibt es keine Einladungsmail
SMTP_FROM=vault@<domain>
SSO_ENABLED=true
SSO_AUTHORITY=https://login.<domain>        # Pocket ID (ohne /.well-known/openid-configuration)
SSO_CLIENT_ID=…
SSO_CLIENT_SECRET=…
SSO_SIGNUPS_MATCH_EMAIL=true   # SSO-Login an den eingeladenen bzw. bestehenden User mit gleicher Adresse hängen
SSO_ONLY=false                 # vorerst; siehe Abschnitt 1
```

- `SSO_ALLOW_UNKNOWN_EMAIL_VERIFICATION` auf `false` lassen (Standard): Pocket ID meldet die
  Adresse als bestätigt, der AccountManager setzt sie nur nach einer Bestätigung.
- `SSO_SIGNUPS_ALLOWED` (Standard `true`) erlaubt Personen mit der Gruppe, ein Konto auch ohne
  Einladung über SSO anzulegen. Das ist mit der Gruppeneinschränkung in Pocket ID unkritisch; wer
  nur eingeladene User will, setzt es auf `false` (Verhalten mit eingeladenen Usern ungeprüft,
  siehe Abschnitt 8).
- Der Name im Vaultwarden-Konto kommt beim SSO aus dem Claim `preferred_username`.
- Admin-Logins sind begrenzt (`ADMIN_RATELIMIT_SECONDS` 300, `ADMIN_RATELIMIT_MAX_BURST` 3); der
  AccountManager meldet sich darum nur an, wenn seine Admin-Sitzung (`ADMIN_SESSION_LIFETIME`,
  Standard 20 Minuten) abgelaufen ist.
- Der AccountManager muss die Admin-Seite erreichen (`<DOMAIN>/admin`, intern z. B.
  `http://vaultwarden:80`). Eine Weiterleitung (z. B. von http auf https) wird nicht befolgt: die
  Adresse eintragen, unter der Vaultwarden direkt antwortet.

## 3. Pocket ID: OIDC-Client und Gruppe

1. Administration → User Groups: Gruppe `svc-vaultwarden` anlegen (Name genau so; fehlt sie, legt
   der AccountManager sie beim ersten Abgleich an, für Schritt 2 muss sie aber bestehen).
2. Administration → OIDC Clients → Add OIDC Client:

| Einstellung | Wert |
|---|---|
| Name | Vaultwarden |
| Client-Typ | Confidential |
| Callback URL | `https://vault.<domain>/identity/connect/oidc-signin` |
| PKCE | an (Vaultwarden nutzt `SSO_PKCE=true`) |
| Tab «Access» → Allowed User Groups | **nur** `svc-vaultwarden` («All Users» nicht wählen) |

Client-ID und Client-Secret in `SSO_CLIENT_ID`/`SSO_CLIENT_SECRET` eintragen. Die Gruppe nicht von
Hand zuweisen: Der AccountManager überschreibt sie beim nächsten Abgleich.

## 4. Dienst im AccountManager

Admin-Bereich → Dienste → Neu (nur Admins):

| Feld | Wert |
|---|---|
| Name / Schlüssel | Vaultwarden / z. B. `vault` |
| URL | `https://vault.<domain>` (Ziel von «Öffnen») |
| Typ | Anmeldung über den Anmeldedienst (`oidc`: die Gruppe gilt beim Login; «Öffnen» über den Einstiegslink gleicht die Gruppe vorher ab) |
| Gruppe beim Anmeldedienst | `svc-vaultwarden` |
| Admin-Gruppe | leer (Vaultwarden kennt keine Admins über SSO) |
| Selbstregistrierung / Freigabe nötig | nach Wunsch (üblich: aus / an) |
| E-Mail-Adresse nötig | **an** (die Einladung geht an die bestätigte Adresse) |
| Konnektor | Vaultwarden (Admin-API, Einladung per E-Mail) |
| Vaultwarden-URL | vom AccountManager aus erreichbar; nur `http`/`https`, ohne Zugangsdaten |
| Öffentliche Vaultwarden-URL | optional, falls die Vaultwarden-URL intern ist (sonst gilt die URL des Dienstes) |
| Admin-Token | das `ADMIN_TOKEN` im **Klartext** (nicht der Hash); wird verschlüsselt gespeichert und nie wieder angezeigt; leer lassen = behalten; nach einem Wechsel des Konnektors Pflicht |
| Löschen von Tresoren erlauben | aus (Standard); an: Admins erhalten «Tresor in Vaultwarden löschen» (Abschnitt 6) |
| Verknüpfte User auch deaktivieren | aus (empfohlen): verknüpfte User bleiben beim Sperren/Entfernen aktiv, die Admins erhalten eine Mail; an: sie werden wie eingeladene deaktiviert |

Speichern, dann oben **«Verbindung testen»**: meldet sich an der Admin-API an und zählt die User
(davon eingeladen und noch nicht registriert); zeigt keine Schlüssel.

## 5. Ablauf

| Ereignis | Was der Konnektor in Vaultwarden macht |
|---|---|
| Zugang aktiv (freigegeben, angelegt, selbst aktiviert) | `GET /admin/users/by-mail/<adresse>`: gibt es den User, wird er **verknüpft** (Herkunft «verknüpft»); sonst `POST /admin/invite {email}` (Herkunft «eingeladen», Stand «Einladung offen»). Wiederholungen laden nie doppelt ein (auch nach einer verlorenen Antwort). |
| Person registriert sich | `connectors:check` (alle 15 Minuten, `GET /admin/users`) sieht den User mit Master-Passwort: Stand «Konto aktiv» (Protokolleintrag «Prüfung»). |
| Einladung erneut senden (Aktion beim Zugang, nur Admins) | `POST /admin/users/<id>/invite/resend`; nach der Registrierung nicht mehr angeboten. |
| Zugang gesperrt | `POST /admin/users/<id>/disable` und `POST /admin/users/<id>/deauth` (Geräte und Sitzungen weg). Verknüpfte User nur mit «Verknüpfte User auch deaktivieren», sonst Mail an die Admins. |
| Sperre aufgehoben | `POST /admin/users/<id>/enable`, aber nur, wenn der Konnektor den User selbst deaktiviert hat; sonst Mail an die Admins. |
| Zugang entfernt / Person gelöscht | **Kein Löschen.** Deaktivieren und abmelden wie beim Sperren (auch eine offene Einladung); verknüpfte User nur mit der Einstellung, sonst Mail an die Admins («deaktivieren», nicht «löschen»). Der Tresor bleibt; löschen nur von Hand in Vaultwarden. |
| User in Vaultwarden gelöscht | `connectors:check` merkt es: Stand «Tresor in Vaultwarden entfernt»; «Erneut versuchen» lädt neu ein. |
| User in Vaultwarden deaktiviert (nicht vom Konnektor) | Stand «Gesperrt»; der Konnektor aktiviert ihn nie von sich aus. |

Portal «Meine Dienste»: «Einladung offen – bitte in der Mail registrieren» (mit kurzer Erklärung
zum Master-Passwort), «Konto aktiv» mit «Vaultwarden öffnen», «Gesperrt». Der Admin-Bereich zeigt
zusätzlich die Vaultwarden-Adresse und ob der User eingeladen oder verknüpft ist. Jeder Schritt ist
ein Eintrag im Konnektor-Protokoll; dauerhafte Fehler (falsches Token, Weiterleitung, abgelehnte
Werte) mailen die Admins sofort, Verbindungsfehler, `429` und `5xx` werden wiederholt.

### Bestehende User verknüpfen

Hat die Person in Vaultwarden schon ein Konto mit der gleichen Adresse, wird es beim Freigeben
automatisch verknüpft. Mit einer anderen Adresse: beim Zugang unter «ID im Dienst» die
Vaultwarden-User-ID (Admin-Panel → Users) oder deren Adresse eintragen. Verknüpfte User werden nur
mit «Verknüpfte User auch deaktivieren» deaktiviert und nie automatisch gelöscht; ein
Vaultwarden-User gehört höchstens zu einem Zugang.

## 6. Tresor löschen (ausdrücklich)

Nur wenn beim Dienst «Löschen von Tresoren erlauben» an ist, sehen **Admins** (keine Moderatoren,
auch nicht Stufe 3) beim Zugang der Person «Tresor in Vaultwarden löschen». Der Dialog nennt die
Person und ihre Adresse, sagt, dass der ganze Tresor mit allen Passwörtern, Notizen und Anhängen
unwiderruflich gelöscht wird, und verlangt die **eingetippte E-Mail-Adresse** der Person. Bei
verknüpften Usern (nicht vom Konnektor eingeladen) muss zusätzlich «Auch bei verknüpften Usern»
angekreuzt werden. Danach `POST /admin/users/<id>/delete`; der Zugang im AccountManager bleibt
(Stand «Tresor in Vaultwarden entfernt»). Eintrag im Änderungsprotokoll («Konto im Dienst
gelöscht», mit Admin, Dienst, Person-ID und Vaultwarden-ID, ohne Adresse) und im
Konnektor-Protokoll. Der Server prüft Einstellung, Rolle, Adresse und Häkchen noch einmal.

## 7. Benutzer pro Dienst

`connectors:check` listet alle Vaultwarden-User unter «Benutzer pro Dienst»: Vaultwarden-ID, Name,
Adresse (klein), letzte Aktivität (`lastActive`), Erstellung (`creationDate`), keine `oidc_sub`.
Die Zuordnung zur Person läuft über die Adresse wie bei den App-Usern (Personenregister);
Vaultwarden-User eines Zugangs erhalten dessen Person (automatisch), solange keine von Hand
gesetzte Zuordnung besteht. In Vaultwarden gelöschte User verschwinden aus der Liste, die Person
bleibt. «Lokalen App-User löschen» gibt es für diese Zeilen nicht (es sind keine App-User). Der
Schlüssel-Teil der Vaultwarden-Antwort (`key`, `privateKey`, `accountKeys`, `securityStamp`) wird
nie gespeichert.

## 8. API-Annahmen (gegen die installierte Vaultwarden-Version prüfen)

Umgesetzt nach `src/api/admin.rs` und `src/db/models/user.rs` von Vaultwarden (`main`, Stand
2026-12). Die Tests (`tests/Feature/Vaultwarden*`, `tests/Concerns/FakesVaultwarden.php`) bilden
genau diese Antworten nach; gegen einen echten Server ist noch **nichts** geprüft.

| Annahme | Verwendet für | Geprüft |
|---|---|---|
| `POST /admin` (Formular, Feld `token`) → `200` mit `Set-Cookie: VW_ADMIN=<jwt>; Path=/admin; Max-Age=…`; falsches Token `401`, zu viele Logins `429` | Anmeldung | im Quelltext gelesen, nicht gegen den Server |
| Alle weiteren Aufrufe mit Cookie `VW_ADMIN`; abgelaufene Sitzung `401` (JSON mit `message`, da `Accept: application/json`) | alle | im Quelltext gelesen |
| `GET /admin/users` → JSON-Liste (`id`, `email`, `name`, `_status` 0 = registriert / 1 = eingeladen, `userEnabled`, `creationDate`, `lastActive`); `/admin/users/overview` ist HTML und wird nicht verwendet | Prüfung, Liste | im Quelltext gelesen |
| `GET /admin/users/by-mail/<adresse>` (Vaultwarden vergleicht klein) → User oder `404` | Freigeben | im Quelltext gelesen; URL-Kodierung von `@` und `+` ungeprüft |
| `POST /admin/invite {email}` → neuer User (`_status` 1), `409` wenn es die Adresse schon gibt; ohne SMTP kein Mail-Versand | Einladen | im Quelltext gelesen |
| `POST /admin/users/<id>/invite/resend` → `400`, wenn schon registriert | Einladung erneut senden | im Quelltext gelesen |
| `POST /admin/users/<id>/disable`, `…/enable`, `…/deauth`, `…/delete` mit JSON-Body (`{}`), `404` für unbekannte IDs | Sperren, Entsperren, Löschen | im Quelltext gelesen |
| SSO-Login eines **eingeladenen, noch nicht registrierten** Users mit `SSO_SIGNUPS_MATCH_EMAIL=true` (und mit `SSO_SIGNUPS_ALLOWED=false`) führt zur Registrierung dieses Users | Ablauf | **nein** |
| Ein deaktivierter User kann sich weder per SSO noch mit Master-Passwort anmelden; `deauth` beendet Sitzungen in den Apps sofort | Sperren | **nein** |
| Ob ein deaktivierter, eingeladener User die Einladung noch einlösen kann | Entfernen | **nein** |
| Reverse-Proxy leitet `Set-Cookie` und `/admin` intern ohne Weiterleitung durch | Anmeldung | **nein** |

Kurztest auf dem Server (Token nur in der Shell, nicht in die History):

```bash
curl -s -c /tmp/vw.cookies -o /dev/null -w '%{http_code}\n' --data-urlencode "token=$VW_ADMIN_TOKEN" https://vault.<domain>/admin
curl -s -b /tmp/vw.cookies -H 'Accept: application/json' https://vault.<domain>/admin/users | head -c 300
curl -s -b /tmp/vw.cookies -H 'Accept: application/json' https://vault.<domain>/admin/users/by-mail/<test-adresse>
rm /tmp/vw.cookies
```

Profilbilder gibt es in Vaultwarden nicht (farbiger Kreis mit Initialen): der Avatar des Kontos
(`docs/avatars.md`) wird dorthin nicht verteilt.

## 9. Sicherheit

- Das Admin-Token steht nur verschlüsselt in `connector_config`, geht nie an den Browser, in
  Protokolle oder Mails; die Admin-Sitzung (`VW_ADMIN`) liegt verschlüsselt im Cache und wird nie
  protokolliert. Nur Admins bearbeiten den Dienst.
- Nur `http`/`https`-Adressen ohne Zugangsdaten, keine Weiterleitungen (Token und Sitzung gehen nur
  an die eingetragene Adresse), 10 s Zeitlimit; User-IDs müssen UUIDs sein, bevor sie in einen
  Pfad kommen.
- Von den Vaultwarden-Antworten behält der Client nur ID, Adresse, Name, Status und Daten; die
  verschlüsselten Tresor-Schlüssel und der Security-Stamp verlassen den Client nie.
- Der Konnektor löscht nie einen Tresor. Das Löschen ist eine eigene Aktion für Admins mit
  Einstellung, eingetippter Adresse und Änderungsprotokoll.
