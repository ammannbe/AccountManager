# Konzept: AccountManager (SSO, Dienste, Abos, Haushalte)

Stand: 2026-12-27 · Status: Phasen 1–5 umgesetzt (Phase 4 als MVP); Phase 7, Phase 8 und Phase 6a/6b (je Konto-Teil) umgesetzt; Phase 9 (externe Dienste: Konnektoren, Emby direkt (statt Wizarr), Vaultwarden, Nextcloud/Forgejo) umgesetzt; Phase 10 (Benutzer pro Dienst, Konto-Teil) umgesetzt; Phase 11 (Ankündigungen, Konto und Apps) umgesetzt; Rechnungen per `BILLING_ENABLED` abschaltbar; Rechnungen aus Quitto (verknüpfte User) umgesetzt; Personenregister (gemeldete User als Personen übernehmen und zuordnen) umgesetzt; Personen ohne E-Mail (nur gelistet) umgesetzt; Moderatoren umgesetzt; Vor-/Nachname und Benutzernamen umgesetzt; lokale App-User löschen (Konto-Teil) umgesetzt; Einladungen per Link umgesetzt; Avatare (Profilbilder, an Pocket ID und Emby verteilt) umgesetzt

**Namen:** Die zentrale App heisst **AccountManager** (Repo und Projektordner), für User erscheint sie als «Konto» unter `konto.<domain>`. Pocket ID läuft unter `login.<domain>`. Im Text steht «Konto» für den AccountManager.

## 1. Ziele

- Ein Login für alle eigenen Dienste (RecipeManager, Shoppinglist, später Nextcloud, Forgejo und weitere).
- Ein zentraler Ort («Konto»), an dem User ihre Dienste, Abos und Rechnungen sehen und Admins Dienste registrieren, Zugänge und Abos verwalten.
- Abrechnung kostenpflichtiger Funktionen (z. B. KI in der Shoppinglist) per Swiss QR-Bill.
- **Alles optional:** Jede App muss weiterhin allein und ohne SSO betreibbar sein, auch von anderen Hostern. Lokale Logins bleiben möglich.
- **Rückbaubar:** SSO und Konto lassen sich wieder entfernen, ohne Datenverlust in den Apps.

## 2. Nicht-Ziele (vorerst)

- Kein selbst gebauter Login-Dienst. Die Identität übernimmt Pocket ID.
- Keine automatische Zahlungsabwicklung (Kreditkarte, TWINT) in der ersten Version.
- Keine zentrale Datenhaltung von App-Inhalten. Rezepte, Listen usw. bleiben in den Apps; zentral sind nur Haushalte und ihre Mitglieder (siehe 5.6).

## 3. Architektur

```
                 ┌────────────────────────┐
                 │  Pocket ID (OIDC)      │  Identität, Passkeys, Gruppen, Claims
                 └───────▲───────▲────────┘
          OIDC-Login     │       │  Admin-API (User, Gruppen, Claims)
   ┌─────────────────────┤       │
   │                     │  ┌────┴──────────────────┐
   │                     │  │  Konto (Laravel)      │  Source of Truth für
   │                     │  │  Dienste, Abos,       │  Dienste, Zugänge, Abos,
   │                     │  │  Rechnungen           │  Freischaltungen
   │                     │  └────┬─────────┬────────┘
   │                     │       │ Webhooks│ Konnektoren
┌──┴───────────┐ ┌───────┴─────┐ │         ▼
│ RecipeManager│◄┤ Shoppinglist│◄┘   Externe Dienste (Emby …)
│ (Passport-API)│ │             │
└──────────────┘ └─────────────┘   Nextcloud, Forgejo: OIDC via Pocket ID
     ▲  «Mit RecipeManager verbinden» (OAuth, Passport) bleibt
```

### Rollen der Bausteine

| Baustein | Aufgabe | Pflicht? |
|---|---|---|
| **Pocket ID** | Login (Passkeys, E-Mail-Login-Code), Profilbasis, Gruppen, Custom Claims, pro OIDC-Client erlaubte Gruppen | Nein, nur für SSO |
| **Konto** (neue Laravel/Filament-App) | Dienstekatalog, Zugänge, Selbstregistrierung pro Dienst, Pläne und Abos, Freischaltungen, Rechnungen mit QR-Bill, Self-Service für User | Nein |
| **Apps** | Eigene User-Tabelle bleibt; lokaler Login und/oder OIDC-Login; Freischaltungen lokal oder vom Konto | — |
| **Passport im RecipeManager** | Bleibt für den API-Zugriff von App zu App, unabhängig vom Login | Ja, wie heute |

### Grundsatz: Login und App-zu-App-Zugriff trennen

- **Login (wer bin ich):** OIDC, generisch umgesetzt (beliebiger Anbieter über `.env`), nicht fest an Pocket ID gebunden.
- **App-zu-App (was darf die Shoppinglist im RecipeManager):** bleibt OAuth mit Passport. Nur so funktionieren Installationen verschiedener Hoster miteinander.
- Nutzen beide Apps denselben OIDC-Anbieter, läuft «Mit RecipeManager verbinden» ohne Eingabe und ohne Zustimmungsseite durch (der User ist im RecipeManager bereits per SSO angemeldet; der Client ist als vertrauenswürdig markiert).

## 4. Pocket ID

- Betrieb als Docker-Container mit SQLite oder PostgreSQL, eigene Subdomain `login.<domain>`. Passkeys sind an diese Domain gebunden, sie darf sich später nicht mehr ändern.
- **Selbstregistrierung in Pocket ID: aus.** Accounts entstehen nur über das Konto (API `POST /api/users`) oder von Hand. So entscheidet das Konto pro Dienst, wer sich registrieren darf.
- **Gruppen pro Dienst:** z. B. `svc-recipes`, `svc-shoppinglist`, `svc-nextcloud`, `svc-forgejo`. Pro OIDC-Client wird festgelegt, welche Gruppen sich anmelden dürfen. Damit bekommt nur Zugang, wer im Konto für den Dienst freigeschaltet ist.
- **Funktions-Gruppen** für Freischaltungen: z. B. `feat-shoppinglist-ai`. Apps lesen sie aus dem `groups`-Claim.
- **Custom Claims** nur für wenige, stabile Werte (z. B. `locale`). Profildaten wie Geburtstag liegen im Konto.
- **Weitere Funktionen nutzen (zu prüfen):** Pocket ID kann User und Gruppen per SCIM an Apps übertragen und unterstützt Back-Channel-Logout. SCIM könnte einen Teil der eigenen Synchronisation ersetzen, Back-Channel-Logout ein zentrales Abmelden ermöglichen.
- **Notfallzugang:** Jede App behält mindestens einen lokalen Admin-Login, damit ein Ausfall von Pocket ID nicht aussperrt.

## 5. AccountManager («Konto», zentrale App)

Laravel 13, Filament 5, DDEV, MariaDB, wie die anderen Apps. Öffentliches Repo auf GitHub, generisch für andere Hoster (Domain, Gläubiger, Preise, Texte über Konfiguration). Mehrsprachig (de/en) wie die Apps. Login für User und Admins über Pocket ID, dazu ein lokaler Notfall-Admin.

Anders als die Apps braucht der AccountManager einen Identitätsanbieter mit Admin-API, weil er User und Gruppen anlegt. Das wird als Schnittstelle (`IdentityProvider`: User anlegen, Gruppen setzen, Login-Code senden, User sperren/löschen) gebaut; umgesetzt wird zuerst nur Pocket ID.

### 5.1 Datenmodell (Entwurf)

| Tabelle | Zweck | Wichtige Felder |
|---|---|---|
| `users` | Spiegel der Pocket-ID-User plus Profil; auch nur gelistete Personen | `oidc_sub`, `email` (nullable: ohne Adresse nur gelistet), `name` (Anzeigename, aus Vor- und Nachname), `first_name`, `last_name`, `username` (`vorname.nachname`, eindeutig, klein; siehe «Benutzernamen»), `is_admin`, `moderator_level` (1–3, nullable, siehe «Moderatoren»), `birthday` (optional), `address` (für Rechnungen; 6b: `billing_name`, `billing_street`, `billing_postal_code`, `billing_city`, `billing_country`), `locale` |
| `services` | Dienstekatalog | `key` (z. B. `recipes`), `name`, `url`, `type` (`oidc`, `external`), `pocket_client_id`, `access_group`, `admin_group` (optional, umgesetzt in 6a), `self_signup` (bool), `signup_requires_approval` (bool), `requires_email` (bool, Standard an: nur Personen mit bestätigter Adresse bzw. Identität), `moderators_may_grant` (bool, Standard aus: Moderatoren dürfen Zugänge erteilen), `invitation_default` (bool, Standard aus: in Einladungen vorausgewählt), `connector` (`oidc-group` = Standard, `emby`, `vaultwarden`, `manual`; Phase 9) mit `connector_config` (verschlüsseltes JSON: URL, API-Schlüssel, Optionen), `mailer_id` (optional), `visible` |
| `audit_logs` | Änderungsprotokoll des Personenbereichs | `actor_id` (nullable, Konsole), `action`, `subject_type`/`subject_id`, `context` (JSON nur mit IDs, Zählern, alt/neu; keine Adressen, Geheimnisse oder Mailtexte), `created_at`; 24 Monate (`audit:prune`) |
| `mailers` | E-Mail-Versand pro Dienst | `name`, SMTP-Host, Port, Benutzer, Passwort (verschlüsselt), Absender; ohne Zuordnung gilt der Standard aus `.env` |
| `service_accounts` | Zugang eines Users zu einem Dienst | `user_id`, `service_id`, `status` (`requested`, `active`, `suspended`), `is_admin` (Admin in der App, 6a), `external_id` (z. B. Emby-User-ID, 9), `external_username`, `connector_data` (verschlüsseltes JSON des Konnektors, z. B. Herkunft des Emby-Users, 9), `notes` |
| `connector_runs` | Protokoll der Konnektor-Aufrufe (Phase 9) | `service_id`, `service_account_id` und `user_id` (bleiben leer nach dem Löschen), `connector`, `action` (`provision`, `suspend`, `resume`, `deprovision`, `check`), `status` (`pending`, `succeeded`, `manual`, `skipped`, `failed`), `attempts`, `message`, `snapshot` (verschlüsselt: User und externe Daten für das Entfernen), `finished_at` |
| `features` | Freischaltbare Funktionen | `service_id`, `key` (z. B. `shoppinglist.ai`, eindeutig pro Dienst), `name`, `description`, `group` (optional, z. B. `feat-shoppinglist-ai`) |
| `plans` | Angebote | `service_id` (leer = Bündel), `name`, `description`, `price_cents`, `currency`, `tax_rate_id`, `prices_include_tax` (bool), `interval` (`month`, `year`, `once`), `active` (6a: ohne `tax_rate_id`/`prices_include_tax`, Preise noch ungenutzt) |
| `tax_rates` | MWST-Sätze (konfigurierbar, auch «keine MWST») | `name`, `rate`, `active` |
| `plan_features` | Was ein Plan freischaltet | `plan_id`, `feature_id` (6a: nur Funktionen; Zugänge vergibt weiterhin der Admin bzw. die Registrierung) |
| `subscriptions` | Abo eines Users | `user_id`, `plan_id`, `status` (`active`, `suspended`, `ended`; kein `past_due`, überfällig ist die Rechnung), `starts_at`, `ends_at`, `billed_periods` (6b), `note`, `created_by` |
| `announcements` | Ankündigungen an die Apps (Phase 11), dazu `announcement_service` (Auswahl), `announcement_removals` (für `deleted` der API), `announcement_deliveries` (Versand-Protokoll) | `uuid`, `title`/`body` (JSON de/en, Markdown), `type`, `target`, `channels`, `publish_at`, `expires_at`, `link_url`, `image_path`, `announced_at` |
| `service_users` | Von den Apps gemeldete User (Phase 10), auch lokale ohne Konto | `service_id`, `external_id` (ID in der App, eindeutig pro Dienst), `email` (klein), `name`, `oidc_sub`, `last_login_at`, `external_created_at`, `synced_at`, `user_id` + `link_source` (`auto`, `manual`; gespeicherte Zuordnung, siehe Personenregister), `link_replaced_at` (Identität hat die Zuordnung ersetzt, nur Hinweis); sonst Zuordnung zu `users` über `oidc_sub`, dann E-Mail |
| `feature_grants` | Direkt freigeschaltete Funktionen (ohne Plan) | `user_id`, `feature_id`, `note`, `granted_by` |
| `entitlement_states` | Letzter Stand der Freischaltungen pro User und Dienst | `user_id`, `service_id`, `version`, `hash` |
| `invoices`, `invoice_lines` | Rechnungen (6b) | `number` (`2026-0001`), `user_id`, `recipient` und `creditor` (Snapshots), `currency`, `total_cents`, `status` (`draft`, `open`, `paid`, `overdue`, `cancelled`), `period_start`/`period_end`, `issued_at`, `due_at`, `reference_type`, `reference`, `pdf_path`, `paid_at`, `payment_note`, `cancel_reason`; Positionen pro Abo-Periode mit Text und Betrag zum Zeitpunkt der Rechnung (Snapshot). Noch ohne MWST-Beträge |
| `quitto_invoices` | Lokale Kopie der Quitto-Rechnungen verknüpfter User (Verknüpfung `users.quitto_customer_id`, siehe 5.4 und [`docs/QUITTO.md`](QUITTO.md)) | `quitto_id`, `user_id`, `quitto_customer_id`, `number`, `title`, `currency`, `total_cents`, `status` (`created`, `sent`, `paid`; überfällig = versendet und fällig), `sent_at`, `due_at`, `paid_at`, `remote_updated_at`, `payload` (nur MWST und QR-Referenz); dazu `quitto_webhook_deliveries` (Idempotenz) |
| `suspensions` | Sperren von Zugängen oder Abos | `user_id`, `service_account_id` bzw. `subscription_id`, `reason` (6a: Freitext; `reason_id` mit den Rechnungen), `suspended_by`, `suspended_at`, `lift_message`, `lifted_by`, `lifted_at` |
| `suspension_reasons` | Vordefinierte Begründungen (mehrsprachig), folgt mit den Rechnungen | `key`, `text` (z. B. «Offene Rechnung»), `active` |
| `households` | Haushalte | `uuid`, `name`, `created_by`, `version` (steigt bei jeder Änderung) |
| `household_members` | Mitglieder | `household_id`, `user_id`, `role` (`admin`, `member`), `joined_at` |
| `household_invitations` | Einladungen per E-Mail | `household_id`, `email`, `token_hash`, `role`, `invited_by`, `expires_at`, `accepted_at` |
| `household_imports` | Vorschläge der Apps beim Umstieg lokal → Konto | `service_id`, `local_id`, `name`, `members` (JSON: `sub`, `role`), `status` (`pending`, `confirmed`, `rejected`), `household_id`, `resolved_by` |
| `household_shares` (optional) | Übersicht, was in welcher App geteilt ist (von den Apps gemeldet) | `household_id`, `service_id`, `resource_type`, `resource_id`, `label` |
| `webhooks` | Benachrichtigung der Apps | umgesetzt als Felder von `services`: `webhook_url`, `secret` (verschlüsselt), `secret_created_at` |
| `settings` | Gläubiger und Abrechnung | 6b: keine Tabelle, sondern `config/billing.php` aus `.env` (`BILLING_*`): QR-IBAN bzw. IBAN, Name, Adresse, MWST-Nummer und -Hinweis, Referenzart, Standardwährung, Nummernpräfix, Zahlungsfrist, Erinnerung, Admin-E-Mail für Benachrichtigungen |
| `webhook_deliveries` | Zustellprotokoll | `service_id`, `event_id`, `event`, `payload` (signierter Body), `attempts`, `status` (`pending`, `delivered`, `failed`), `response_status`, `last_error`, `delivered_at` |
| Audit-Log | Wer hat wann was freigeschaltet | |

### 5.2 Selbstregistrierung pro Dienst

- `services.self_signup = true` (z. B. RecipeManager): Öffentliche Seite «Für RecipeManager registrieren». Zuerst bestätigt der User seine E-Mail über einen Link (Double-Opt-in im Konto). Erst danach legt das Konto den Pocket-ID-User an (falls neu), fügt ihn der Gruppe `svc-recipes` hinzu und schickt einen Login-Code zum Einrichten des Passkeys. So landen keine Bot-Accounts in Pocket ID. Schutz: Honeypot, Rate-Limit, unbestätigte Registrierungen nach 7 Tagen löschen.
- **Lokale Registrierung in angebundenen Apps:** Ist eine App am Konto angebunden, führt «Registrieren» in der App zur Registrierungsseite des Kontos (bzw. ist ausgeblendet). Sonst entstehen doppelte Identitäten. Lokale Registrierung bleibt nur für eigenständig betriebene Apps.
- `self_signup = false` (z. B. Nextcloud): User können den Zugang nur beantragen (`status = requested`), oder ein Admin erteilt ihn direkt.
- Bestehende Konto-User sehen im Self-Service alle sichtbaren Dienste mit «Zugang aktivieren» bzw. «Zugang beantragen».

### 5.3 Freischaltungen (Source of Truth: Konto)

1. Änderung im Konto (Zugang, Abo aktiv/beendet, Rechnung überfällig).
2. Das Konto berechnet die Gruppen des Users neu und setzt sie per API in Pocket ID.
3. Das Konto schickt einen signierten Webhook (`entitlements.changed`, HMAC) an die betroffenen Apps.
4. Apps übernehmen die Gruppen beim nächsten Login aus dem Token. Per Webhook bzw. API `GET /api/entitlements/{sub}` (Client-Credentials: HTTP Basic mit Schlüssel und Secret des Dienstes, wie bei den Haushalten) aktualisieren sie sofort, z. B. um eine laufende Sitzung zu sperren.

Ohne Konto gilt in jeder App die lokale Konfiguration (`ENTITLEMENTS_DRIVER=local`, z. B. KI für alle an oder aus).

Regeln für `ENTITLEMENTS_DRIVER=account-manager`:

- Apps speichern den letzten Stand lokal. Ist das Konto nicht erreichbar, gilt dieser Stand weiter; die Apps funktionieren also auch bei einem Ausfall des Kontos.
- Zusätzlich gleichen die Apps periodisch ab (z. B. täglich), falls ein Webhook verloren ging.
- Lokale User ohne `oidc_sub` (z. B. der Notfall-Admin) erhalten die lokal konfigurierten Standardrechte.

Umsetzung im Konto (Phase 6a): Freischaltungen pro User und Dienst = Funktionen aus wirksamen Abos plus direkt freigeschaltete Funktionen, Admin-Recht über «Admin im Dienst» beim Zugang; beides nur bei aktivem Zugang. Jede Änderung erhöht die Version des Snapshots und schickt `entitlements.changed` an den betroffenen Dienst; beim Löschen eines Users geht `user.deleted` an alle Dienste, in denen er einen Zugang hat oder hatte. Vertrag: [`docs/ENTITLEMENTS-API.md`](ENTITLEMENTS-API.md).

### 5.4 Abos und Rechnungen

- Pläne pro Dienst oder Funktion, z. B. «Shoppinglist KI» CHF x/Monat oder ein Bündel.
- Rechnungslauf per Scheduler: erzeugt Rechnungen mit Swiss QR-Bill (QR-Referenz bei QR-IBAN, sonst SCOR-Referenz). Kandidat: `sprain/php-swiss-qr-bill`, dazu ein PDF-Generator (Paketwahl offen, Installation nur nach Freigabe).
- Zahlungen: anfangs von Hand als bezahlt markieren. Später Import der Bankgutschriften (camt.054) mit Abgleich über die Referenz.
- Preise, MWST-Sätze und Währung sind konfigurierbar. Einschränkung: Die Swiss QR-Bill erlaubt nur CHF und EUR; für andere Währungen gibt es eine Rechnung ohne QR-Teil.
- **Zahlungsverzug (von Hand):** Nach Ablauf der Zahlungsfrist wird die Rechnung `overdue` und der Admin erhält eine Benachrichtigung (E-Mail und Liste im Admin-Bereich). Der Admin entscheidet: Erinnerung senden, Zugang oder Funktion sperren oder nichts tun. Beim Sperren wählt er eine vordefinierte Begründung oder schreibt eine eigene; der User erhält eine E-Mail mit dieser Begründung. Entsperren läuft genauso (mit E-Mail). Nichts wird automatisch gesperrt.
- Rechnungen und Buchungsbelege werden 10 Jahre aufbewahrt (OR), auch nach Löschung des Users.
- **Umgesetzt (6a):** Pläne, Abos von Hand (zuweisen mit Beginn und optionalem Ende, beenden, sperren, reaktivieren), Sperren und Entsperren von Zugängen und Abos mit Begründung per E-Mail, Protokoll in `suspensions`.
- **Umgesetzt (6b):** Rechnungslauf `billing:run` (täglich, im Admin-Bereich auch von Hand): Abos von Plänen mit Preis und Intervall werden pro Periode im Voraus verrechnet, eine Rechnung pro User und Währung, PDF (A4) mit QR-Zahlteil per E-Mail, privat gespeichert. Admin-Bereich: Liste und Detail, PDF, «Als bezahlt markieren» (Datum, Notiz), stornieren mit Begründung, erneut senden, Sprung zum User zum Sperren. Überfällige Rechnungen: Status `overdue`, eine E-Mail an die Admins (bzw. `BILLING_ADMIN_EMAIL`), eine Erinnerung an den User nach `BILLING_REMINDER_DAYS`. Portal «Rechnungen» mit PDF, Rechnungsadresse im Profil. Noch nicht: Import camt.054, MWST-Sätze (nur Hinweistext), vordefinierte Sperrgründe, CSV-Export (Rückbau).
- **Schalter `BILLING_ENABLED` (2026-11-14, Standard `true`):** Mit `false` gibt es keine Rechnungen, unabhängig von der IBAN: Rechnungslauf, Überfällig-Mails und Erinnerungen tun nichts, Rechnungen (Admin-Bereich, Portal, Tab), Rechnungsadresse (Profil, User-Seite) und Preisfelder der Pläne sind ausgeblendet, die Portal-Routen antworten `404`, auch für User mit bestehenden Rechnungen. Pläne, Abos, Funktionen und Freischaltungen laufen unverändert; Preise und Rechnungen bleiben in der Datenbank.
- **Rechnungen über Quitto (2026-11-14):** Benjamins Rechnungen entstehen in Quitto (eigene Rechnungs-App). Das Konto verknüpft User mit Quitto-Kunden (`users.quitto_customer_id`, externe Referenz `konto-<User-ID>`; im Admin-Bereich suchen nach Referenz bzw. E-Mail, bestehenden Kunden wählen oder neu anlegen, lösen; `quitto:link` als Probelauf), hält eine lokale Kopie der Rechnungen (Webhooks `invoice.sent|paid|updated` mit HMAC-Signatur, `quitto:sync` stündlich, vollständig täglich) und zeigt sie im Portal «Rechnungen» (auch bei `BILLING_ENABLED=false`; PDF über das Konto, das Token bleibt auf dem Server) sowie den Admins (User-Seite mit offenem Betrag, Liste «Quitto-Rechnungen» mit überfälligen). Überfällig = versendet, Fälligkeit vorbei, nicht bezahlt; gesperrt wird weiterhin von Hand. Schalter `QUITTO_ENABLED` (Standard `false`). Einrichtung und Grenzen: [`docs/QUITTO.md`](QUITTO.md).
- Zu klären vor dem Verkauf: AGB, Datenschutzerklärung, Kündigungsfristen.

### 5.5 Externe Dienste (z. B. Emby)

- Typ `external` mit Konnektor:
  - `manual`: Das Konto zeigt den Zugang und die Zugangsdaten-Hinweise. Der Admin legt den Account von Hand an und erfasst `external_username`.
  - `wizarr` (ursprünglicher Plan, 2026-12-27 durch die direkte Emby-Anbindung ersetzt): Medienserver (Emby, Jellyfin, Plex u. a.) laufen über [Wizarr](https://github.com/wizarrrr/wizarr) statt über eine eigene Emby-Anbindung. Wizarr legt User per Einladungslink automatisch auf dem Medienserver an und unterstützt zeitlich begrenzte Mitgliedschaften und eine REST-API. Zuerst verlinkt das Konto nur auf Wizarr bzw. zeigt dem User einen vom Admin erstellten Einladungslink; später erstellt das Konto Einladungen und sperrt User über die Wizarr-API (Umfang der API vor der Umsetzung prüfen).
- Konnektoren als Interface (`provision`, `suspend`, `deprovision`), damit weitere Dienste ohne Umbau dazukommen.

**Umgesetzt (Phase 9):**

- Interface `App\Connectors\ServiceConnector` (`provision`, `suspend`, `resume`, `deprovision`, `status`), Auswahl pro Dienst über `services.connector` (`ConnectorRegistry`): `oidc-group` (Standard, nur der Gruppen-Abgleich wie bisher, keine Aufrufe), `emby` (bis 2026-12-27 `wizarr`), `manual`. Einstellungen pro Dienst verschlüsselt in `connector_config`, im Admin-Bereich beim Dienst; der API-Schlüssel geht nie an den Browser.
- Lebenszyklus: Zugang aktiv (freigegeben, aktiv angelegt, Selbstregistrierung) → `provision`, gesperrt → `suspend`, entsperrt → `resume`, Zugang entfernt oder User gelöscht → `deprovision` (aus einem verschlüsselten Snapshot, weil Zugang und User dann fehlen). Jeder Aufruf ist ein Eintrag in `connector_runs` und läuft über die Queue (`RunConnector`, 6 Versuche über rund 5 Stunden; Konfigurationsfehler sofort). Endgültige Fehler mailen den Admins (`ConnectorFailed`); «Erneut versuchen» im Konnektor-Protokoll und beim Zugang. Veraltete Aufrufe (Status inzwischen anders) werden übersprungen.
- `manual`: Die Admins erhalten bei jedem Schritt eine Mail (`ManualSetupNeeded` mit Aktion); optionale Hinweise für die User erscheinen im Portal.
- `wizarr` (2026-11-07 bis 2026-12-27): Einladungen über Wizarr; ersetzt durch `emby` (unten), bestehende Zugänge mit `connectors:adopt-wizarr` übernommen.
- `emby` (2026-12-27, ersetzt Wizarr): Das Konto verwaltet den Emby-Server direkt über die Emby-REST-API (URL und API-Schlüssel verschlüsselt beim Dienst). Freigeben erstellt den Emby-User mit dem **Benutzernamen der Person** (ohne Benutzernamen kein Konto, eine Mail an die Admins; ein schon vorhandener Emby-User gleichen Namens wird nie übernommen, sondern von Hand verknüpft), setzt sofort ein zufälliges, nirgends gespeichertes Passwort und übernimmt die Einstellungen eines **Vorlage-Users** (z. B. deaktivierter `0_VORLAGE`: Bibliotheken, Rechte, Jugendschutz, Sprache; live oder aus dem verschlüsselten Snapshot «Vorlage übernehmen»; Admin-Recht nie). Sperren deaktiviert (`IsDisabled`) und beendet Wiedergaben, Entsperren aktiviert, Entfernen löscht nur selbst erstellte User; verknüpfte (von Hand oder aus Wizarr übernommen) nie, deaktiviert nur mit «Verknüpfte User auch deaktivieren». Das Passwort setzt die Person im Portal («Passwort für Emby setzen», frische Anmeldung, nie gespeichert oder gemailt); Personen ohne Login erhalten von Admins/Moderatoren ein einmal angezeigtes Initialpasswort. Die Emby-User erscheinen unter «Benutzer pro Dienst» (ohne E-Mail, Zuordnung über das Personenregister). Einrichtung, Umstieg und ungeprüfte API-Annahmen: [`docs/emby.md`](emby.md).
- `vaultwarden` (2026-12-27): Vaultwarden über die Admin-API (URL und `ADMIN_TOKEN` verschlüsselt beim Dienst). Login über Pocket ID (SSO); den Zugang regelt die Zugangsgruppe des Dienstes, auf die der OIDC-Client beschränkt ist (Vaultwarden selbst prüft keine Gruppen). Freigeben verknüpft einen bestehenden Vaultwarden-User mit der bestätigten Adresse der Person oder lädt sie ein (Vaultwarden mailt, die Person registriert sich mit eigenem Master-Passwort, der SSO-Login hängt sich über die Adresse an); der geplante Abgleich erkennt die Registrierung. Sperren und Entfernen deaktivieren den User und beenden die Sitzungen (verknüpfte nur mit «Verknüpfte User auch deaktivieren»), Entsperren aktiviert; **der Konnektor löscht nie einen Tresor**. Löschen nur über die Aktion «Tresor in Vaultwarden löschen» (nur Admins, nur mit «Löschen von Tresoren erlauben», eingetippte Adresse, bei verknüpften Usern ein zusätzliches Häkchen, Änderungsprotokoll). Die Vaultwarden-User erscheinen unter «Benutzer pro Dienst» (mit Adresse). Einrichtung und ungeprüfte Annahmen: [`docs/vaultwarden.md`](vaultwarden.md).

### 5.6 Haushalte

Ziel: Ein Haushalt (z. B. «Familie Muster») teilt app-übergreifend Inhalte, z. B. ein Kochbuch im RecipeManager, zwei Einkaufslisten in der Shoppinglist und später eine Liste mit Haushaltsaufgaben in einer weiteren App. Wer dem Haushalt beitritt, sieht alles automatisch; wer austritt, verliert den Zugriff überall.

**Grundsätze**

- **Haushalt und Mitglieder zentral, Inhalte in den Apps.** Das Konto verwaltet Haushalte, Mitglieder, Rollen und Einladungen. Was geteilt wird, entscheidet jede App selbst («Mit Haushalt teilen» beim Kochbuch bzw. bei der Liste).
- **Teilen mit dem Haushalt, nicht mit einzelnen Mitgliedern.** Die App speichert eine Freigabe `resource ↔ household` (mit Rechten, z. B. beim Kochbuch `can_read`, `can_update`). Der Zugriff wird zur Laufzeit über die Mitgliedschaft aufgelöst. Neue Mitglieder brauchen deshalb keine einzelnen Freigaben.
- **Bestehende Einzelfreigaben bleiben.** Kochbuch-Freigaben pro Person (`cookbook_user`) und Listen-Mitgliedschaften (`shopping_list_user`) funktionieren weiter. Haushalte sind eine zusätzliche Art von Freigabe.
- **Eigentum bleibt beim Ersteller.** Wird ein Mitglied entfernt oder der Haushalt gelöscht, entfallen nur die Freigaben; die Inhalte bleiben beim Eigentümer.
- **Rollen:** `admin` (Mitglieder einladen und entfernen, Haushalt umbenennen oder löschen), `member`. Mindestens ein Admin pro Haushalt.

**Ablauf**

1. Ein User erstellt im Konto einen Haushalt und lädt Personen per E-Mail ein.
2. Die eingeladene Person nimmt an. Hat sie noch keinen Account, kann sie sich über den Link registrieren; für Dienste ohne Selbstregistrierung braucht es trotzdem eine Freigabe (siehe 5.2).
3. Das Konto meldet die Änderung per Webhook (`household.created`, `household.updated`, `household.deleted`, `household.member_added`, `household.member_updated`, `household.member_removed`) an die angebundenen Apps, in denen ein betroffenes Mitglied einen Zugang hat.
4. Die Apps aktualisieren ihre lokale Kopie der Mitgliedschaften (abgeglichen über `oidc_sub`). Mitglieder, die eine App noch nie benutzt haben, werden beim ersten Login in dieser App zugeordnet.
5. Optional melden die Apps ihre Haushalts-Freigaben an das Konto zurück, damit der Haushalt im Konto eine Übersicht zeigt («Kochbuch Familienrezepte, Listen Wocheneinkauf und Getränke»).

**Webhooks allgemein** (gilt auch für 5.3)

- Zustellung über die Queue mit Wiederholungen (exponentiell), Protokoll in `webhook_deliveries`.
- Jedes Ereignis hat eine `event_id` und einen Zeitstempel; Apps verarbeiten Ereignisse idempotent und ignorieren veraltete.
- Signatur per HMAC mit Secret pro Dienst, Schutz gegen Wiederholung über den Zeitstempel.
- Umsetzung (Haushalte): `X-Account-Manager-Signature: sha256=<HMAC-SHA256 über "{timestamp}.{body}">`, `X-Account-Manager-Timestamp`, Toleranz 300 s; 8 Versuche über rund 10 h; jedes Ereignis enthält den vollständigen Stand des Haushalts mit `version`, die Apps ignorieren Ereignisse mit kleinerer oder gleicher Version. Details: [`docs/HOUSEHOLDS-API.md`](HOUSEHOLDS-API.md).

**Schnittstelle für «haushaltsfähige» Apps**

- Webhook-Empfang (signiert) für die Haushalts-Ereignisse oben.
- Abgleich beim Start und als Fallback: `GET /api/households?sub=<oidc_sub>` am Konto (Client-Credentials).
- Optional: `PUT /api/households/{uuid}/shares` am Konto für die Übersicht.
- Umstieg: `POST /api/households/import` (Vorschläge) und `GET /api/households/import` (Stand, Zuordnung lokale ID → UUID).
- Jede neue App (z. B. Haushaltsaufgaben) implementiert dieselbe Schnittstelle und bekommt Haushalte damit ohne Änderungen am Konto.
- Vertrag für die Apps (Authentifizierung, Beispiele, Signatur, Ereignisse, Reihenfolge): [`docs/HOUSEHOLDS-API.md`](HOUSEHOLDS-API.md).

> **Notiz (2026-11-01): Chorelist.** In Arbeit unter `~/Projekte/Chorelist`, die geplante App für Haushaltsaufgaben, aufgebaut auf der Codebasis der Shoppinglist (Laravel, offline-first PWA mit RxDB). Sie soll von Anfang an haushaltsfähig sein (Schnittstelle oben, `HOUSEHOLDS_DRIVER`) und dieselben Auth-Einstellungen wie die anderen Apps bekommen (lokaler Login, optional OIDC, siehe Abschnitt 6). Damit ist sie der dritte Dienst im Konto (`svc-chorelist`).

**Ohne Konto (eigenständiger Betrieb)**

- Die Apps behalten eine lokale Haushaltsverwaltung (`HOUSEHOLDS_DRIVER=local`): Haushalt anlegen, per E-Mail einladen, wie heute bei Kochbüchern. Diese Haushalte gelten nur in der jeweiligen App.
- Mit `HOUSEHOLDS_DRIVER=account-manager` ist die lokale Verwaltung schreibgeschützt; die App spiegelt nur die Haushalte aus dem Konto.
- Umstieg von lokal auf Konto: Die App exportiert ihre lokalen Haushalte an das Konto (Zusammenführung über Namen und Mitglieder, mit manueller Bestätigung durch einen Admin des Kontos unter «Haushaltsvorschläge») und speichert danach die `account_manager_household_uuid`.
- Rückbau: Die gespiegelten Haushalte werden zu lokalen Haushalten; Freigaben bleiben erhalten.

**Besonderheiten**

- **Shoppinglist offline (RxDB):** Ändert sich eine Mitgliedschaft, müssen die betroffenen Listen für alle Mitglieder neu synchronisiert werden (wie heute `touchForMembers()`). Entfernte Mitglieder müssen die Liste beim nächsten Sync lokal verlieren.
- **Verschiedene Hoster:** Haushalte über Apps verschiedener Hoster hinweg funktionieren nur, wenn alle Apps am selben Konto hängen. Sonst bleiben es lokale Haushalte pro App.
- **Datenschutz:** Apps erhalten nur Haushalts-UUID, Name sowie `oidc_sub` und Rolle der Mitglieder, keine weiteren Profildaten.

### 5.7 Nextcloud, Forgejo

- Beide per OIDC an Pocket ID, Zugang nur mit Gruppe (`svc-nextcloud`, `svc-forgejo`), keine Selbstregistrierung.
- Nextcloud: App `user_oidc`. Forgejo: OAuth2-Authentifizierungsquelle. Wie sich dort die Anmeldung auf eine Gruppe einschränken lässt und wie bestehende Accounts verknüpft werden, ist vor der Umsetzung zu prüfen.
- **Geprüft (Phase 9):** Kein eigener Konnektor, Standard `oidc-group`: Pocket ID lässt pro Client nur die erlaubten Gruppen zu; Nextcloud prüft zusätzlich mit `--group-restrict-login-to-whitelist`, Forgejo mit «Required claim» `groups` = `svc-forgejo`. Benutzer-ID in Nextcloud aus `sub` oder einem Custom Claim, nicht aus `preferred_username` (Übernahme fremder Konten möglich); Forgejo verknüpft bestehende Konten mit `ACCOUNT_LINKING = login`. Gesperrt wird nur beim nächsten Login; laufende Sitzungen, App-Passwörter (Nextcloud) sowie SSH und Tokens (Forgejo) laufen weiter, sofortige Sperre von Hand in der App. Anleitung: [`docs/nextcloud-forgejo.md`](nextcloud-forgejo.md).
- **Benutzername im Dienst:** Pro OIDC-Dienst einstellbar («Nicht anzeigen» oder «Benutzername im Konto»): verwendet der Dienst den Pocket-ID-Benutzernamen als Benutzer-ID (z. B. Forgejo mit `USERNAME = nickname`), zeigen Portal und Panel ihn an (nur berechnet, ein eingetragener «Benutzername im Dienst» hat Vorrang); Nextcloud mit `sub` bleibt aus.

### 5.8 Avatare

- **Ein Bild pro Person im Konto:** die Person lädt es im Portal hoch, Admins und Moderatoren ab Stufe 2 im Admin-Bereich für Personen, die sie verwalten; mit dem Hochladen ist die Verteilung bestätigt (kein eigener Einwilligungsschritt); beide können es entfernen (Moderation). Gespeichert wird nur eine neu codierte quadratische Kopie (512 px, ohne Metadaten; JPEG, bei transparenten PNG/WebP ein PNG mit Transparenz) auf dem privaten Speicher, ausgeliefert nur mit Login an die Person und das Team.
- **Verteilung sofort:** an Pocket ID als Profilbild (die OIDC-Apps erhalten es als `picture`-Claim und entscheiden selbst, ob sie es zeigen) und an alle Emby-User der Person, über die Queue mit Protokoll (`avatar_syncs`) und Wiederholungen; ein Fehler beim Bild lässt die Einrichtung eines Emby-Kontos nie scheitern. Vaultwarden hat keine Profilbilder; die eigenen Apps könnten den `picture`-Claim später übernehmen.
- **Bestehende Emby-Bilder** kann ein Admin übernehmen; sie werden wie ein Upload sofort verteilt. Anleitung: [`docs/avatars.md`](avatars.md).

## 6. Änderungen in den Apps

Für RecipeManager, Shoppinglist und Chorelist gleich aufgebaut, alles über `.env` schaltbar:

| Einstellung | Bedeutung | Standard |
|---|---|---|
| `AUTH_LOCAL_ENABLED` | Lokaler Login mit Passwort | `true` |
| `AUTH_LOCAL_REGISTRATION` | Lokale Selbstregistrierung | `true` |
| `AUTH_OIDC_ENABLED`, `AUTH_OIDC_ISSUER`, `AUTH_OIDC_CLIENT_ID`, `AUTH_OIDC_CLIENT_SECRET`, `AUTH_OIDC_LABEL` | «Anmelden mit …» | aus |
| `AUTH_OIDC_REQUIRED_GROUP` | Zusätzliche Prüfung des `groups`-Claims | leer |
| `AUTH_ADMIN_SOURCE` | Admin-Rechte `local` (in der App) oder `account-manager` (Feld `admin` des Freischaltungs-Snapshots aus API und Webhook, siehe [`ENTITLEMENTS-API.md`](ENTITLEMENTS-API.md); die Gruppe `admin_group`, z. B. `svc-recipes-admin`, ist nur eine zusätzliche Information beim Anmeldedienst, z. B. für die Login-Einschränkung in Pocket ID); lokale Notfall-Admins bleiben immer Admin | `local` |
| `ENTITLEMENTS_DRIVER` | `local` oder `account-manager` | `local` |
| `HOUSEHOLDS_DRIVER` | `local` oder `account-manager` | `local` |

- **User-Tabelle:** neue Spalte `oidc_sub` (eindeutig, nullable). Passwort wird nullable für reine SSO-User.
- **Verknüpfen:** Beim ersten OIDC-Login wird ein lokaler Account mit gleicher, bestätigter E-Mail verknüpft. Sonst entsteht ein neuer Account (nur wenn die Registrierung erlaubt ist). Zusätzlich im Profil «Konto verknüpfen» bzw. «Verknüpfung lösen».
- **RecipeManager:** Filament-Login um Button «Anmelden mit …» erweitern; Registrierung, Passwort-Reset und Honeypot bleiben für den lokalen Login. Passport bleibt. Vertrauenswürdige Clients überspringen die Zustimmungsseite.
- **Shoppinglist:** Login-Seite (auch PWA, offline bleibt die Sitzung gültig) um OIDC erweitern. KI-Wochenplanung über eine Freischaltung `shoppinglist.ai` absichern.
- **Haushalte:** neue Tabellen `households`, `household_user` (lokal oder gespiegelt, mit `account_manager_household_uuid`) und eine Freigabe-Tabelle pro App (RecipeManager: `cookbook_household` mit denselben Rechten wie `cookbook_user`; Shoppinglist: `shopping_list_household`). `Recipe::visibleTo()`, `RecipePolicy` und die Listen-Abfragen der Shoppinglist berücksichtigen zusätzlich die Haushalts-Freigaben.
- **Einstieg über das Konto (2026-11-15):** Die OIDC-Clients in Pocket ID sind auf die `access_group` beschränkt; wer ein Konto, aber noch keinen Zugang zum Dienst hat, landete mit «Mit Konto anmelden» auf einer Fehlerseite von Pocket ID. Mit `AUTH_OIDC_ENTRY_URL` (leer = wie bisher) führen die Login-Buttons der Apps auf `<Konto>/services/<key>/open`: Das Konto meldet an (falls nötig), schaltet bei Selbstregistrierung ohne Freigabe den Zugang frei wie im Portal, gleicht die Gruppen sofort ab und leitet auf die `login_url` der App weiter. Sonst zeigt es «Zugang beantragt», «Zugang gesperrt» oder «nicht frei zugänglich». Das Verknüpfen eines bestehenden App-Accounts im Profil der App geht weiter direkt zu OIDC.
- **OIDC-Library:** Kandidaten Laravel Socialite mit OIDC-Provider oder `league/oauth2-client`; Wahl und Installation nur nach Freigabe.

## 7. Migration bestehender User

Der Umstieg ist **freiwillig und pro User** (Entscheid 2026-11-02). Lokale Logins bleiben aktiv, niemand muss migrieren.

1. Der User erstellt im Konto ein Konto (`/register`), mit derselben E-Mail-Adresse wie in der App, und erhält den Dienst.
2. In der App verknüpft er sein bestehendes Konto: entweder «Anmelden mit …» bzw. «Öffnen» im Portal (Verknüpfung über die bestätigte E-Mail-Adresse) oder im Profil der App «Mit … verknüpfen» (auch bei anderer Adresse). Daten und Freigaben bleiben erhalten.
3. Die Apps zeigen den SSO-Knopf zuoberst bei Login, Registrierung und Profil, darunter «Noch kein …-Konto?» mit Link zur Registrierung im Konto (`AUTH_OIDC_SIGNUP_URL`). Den Namen des Anbieters holen sie aus Pocket ID (`APP_NAME`), sofern `AUTH_OIDC_LABEL` leer ist.
4. User ohne Verknüpfung erhalten in den Apps weiterhin die lokal konfigurierten Standardrechte (Abschnitt 4).

Option für später, falls doch alle umgestellt werden sollen: Export aus den Apps (E-Mail, Name, bestätigt ja/nein), Zusammenführen über die bestätigte E-Mail-Adresse (Konflikte manuell), Import ins Konto mit Anlage in Pocket ID (`accounts:import` für bestehende Pocket-ID-User), `oidc_sub` in den Apps setzen, Ankündigung und Login-Codes per Mail.

## 8. Rückbau

- Apps: `AUTH_OIDC_ENABLED=false`, `AUTH_LOCAL_ENABLED=true`, `ENTITLEMENTS_DRIVER=local`, `HOUSEHOLDS_DRIVER=local` (gespiegelte Haushalte werden lokal). Reine SSO-User setzen per Passwort-Reset ein Passwort. Keine Daten gehen verloren, weil die User-Tabellen in den Apps bleiben.
- Konto: Export von Usern, Abos, Haushalten und Rechnungen (CSV). Rechnungen 10 Jahre aufbewahren.
- Pocket ID: Export der User über die API, danach abschalten.

## 9. Umsetzung in Phasen

| Phase | Inhalt | Ergebnis | Abhängig von |
|---|---|---|---|
| 0 | Entscheidungen aus Abschnitt 11 | Freigegebenes Konzept | — |
| 1 | OIDC-Login optional im RecipeManager, Tests | Login mit beliebigem OIDC-Anbieter, lokal unverändert | 0 |
| 2 | Pocket ID aufsetzen (Testinstanz), RecipeManager anbinden | SSO für den RecipeManager | 1 |
| 3 | OIDC-Login in der Shoppinglist, Verbinden ohne Rückfrage | SSO für beide Apps | 2 |
| 4 | Konto MVP: Dienste, User, Zugänge, Gruppen-Sync, Selbstregistrierung pro Dienst | Zentrale Verwaltung | 2 |
| 5 | Freiwillige User-Migration (Abschnitt 7) | Bestehende User wechseln selbst auf SSO | 3, 4 |
| 6 | Abos, Freischaltungen, Webhooks, QR-Rechnungen; KI-Freischaltung in der Shoppinglist (6a: Freischaltungen und Abos ohne Rechnungen; 6b: Rechnungen) | Kostenpflichtige Funktionen | 4 |
| 7 | Haushalte lokal in Shoppinglist, RecipeManager und Chorelist (`HOUSEHOLDS_DRIVER=local`) | Haushalte pro App, auch ohne Konto | — (jederzeit möglich) |
| 8 | Haushalte im Konto, Webhooks, Spiegelung in den Apps, Übersicht der Freigaben | App-übergreifende Haushalte | 4, 7 |
| 9 | Externe Dienste (Emby, zuerst über Wizarr, seit 2026-12-27 direkt über die Emby-API), Nextcloud, Forgejo | Weitere Dienste | 4 |
| 10 | Apps melden ihre User an das Konto (Benutzer pro Dienst), Registrierung nur über das Konto, Hinweis «Mit … verknüpfen» in den Apps | Übersicht über lokale und verknüpfte User | 4, 5 |
| 11 | Ankündigungen (neue Funktionen, Wartung, Hinweise) aus dem Konto an alle oder ausgewählte Dienste, Kanäle pro Ankündigung wählbar | Neuigkeiten an die User bringen | 4, 10 |

Jede Phase in einem eigenen Feature-Branch, mit Tests und einzeln deploybar.

**Stand 2026-11-01:** Phasen 1–3 umgesetzt. OIDC-Login optional in RecipeManager, Shoppinglist und Chorelist (`config/login.php`, gleiche `AUTH_*`-Variablen; in den Fortify-Apps Notfallzugang über `AUTH_LOCAL_EMERGENCY_EMAILS` statt Admin-Flag), Pocket ID produktiv unter `login.<domain>`, «Mit RecipeManager verbinden» ohne Eingabe über `PASSPORT_TRUSTED_CLIENTS`.

**Phase 4 (MVP):** Dienstekatalog, User, Zugänge (beantragt/aktiv/gesperrt) mit Freigabe im Admin-Bereich, Gruppen-Abgleich mit Pocket ID (nur verwaltete Gruppen), Selbstregistrierung pro Dienst mit Double-Opt-in, Honeypot und Login-Code, Portal «Meine Dienste», Import bestehender Pocket-ID-User (`accounts:import`). Dazu (2026-11-03): Konto ohne Dienst erstellen (`/register`), Profil (Name, E-Mail mit Bestätigung, Abgleich mit Pocket ID), Link zu den Passkeys, «Öffnen» startet den SSO-Login der App. **Phase 5 (2026-11-02):** freiwilliger Umstieg pro User, SSO-Knopf zuoberst bei Login, Registrierung und Profil aller Apps, Name des Anbieters aus Pocket ID. **Phase 7 (2026-11-06, live):** lokale Haushalte in RecipeManager (`cookbook_household`, Zugriff zur Laufzeit über `Cookbook::grants()`), Shoppinglist (`shopping_list_household`) und Chorelist (`task_list_household`); in den PWAs wird der Haushaltszugriff als Listen-Mitgliedschaft mit `direct = false` gespiegelt, damit der Sync den Entzug mitbekommt. Einladungen brauchen immer eine Zusage, `HOUSEHOLDS_DRIVER=account-manager` sperrt nur die lokale Verwaltung. Noch nicht: Webhooks an die Apps, Mailer pro Dienst, Profilfelder, Abos/Rechnungen, Haushalte.

**Phase 8, Konto-Teil (2026-11-07, live):** Haushalte im Konto (Portal `/households`: erstellen, umbenennen, löschen, per E-Mail mit Rolle einladen, Einladung zurückziehen, annehmen/ablehnen, Rolle ändern, entfernen, austreten; mindestens ein Admin; Einladungen nur für die eingeladene, bestätigte Adresse, Link funktioniert auch für Gäste über Login bzw. Registrierung). Webhooks per Queue mit Protokoll, API für die Apps (`GET /api/households?sub=`, `GET /api/households/{uuid}`, `PUT …/shares`, Import-Vorschläge), Webhook-URL und Secret pro Dienst im Admin-Bereich, Übersichten für Admins (Haushalte, Haushaltsvorschläge, Webhooks). Wird ein User gelöscht, verlässt er alle Haushalte (ohne Admin wird das am längsten beigetretene Mitglied Admin, leere Haushalte werden gelöscht). Vertrag: [`docs/HOUSEHOLDS-API.md`](HOUSEHOLDS-API.md). Offen: die App-Seite (`HOUSEHOLDS_DRIVER=account-manager` in RecipeManager, Shoppinglist, Chorelist).

**Phase 6a, Konto-Teil (2026-11-07, live):** Funktionen pro Dienst (Schlüssel wie `shoppinglist.ai`, optional Gruppe beim Anmeldedienst), Pläne pro Dienst oder als Bündel (Preisfelder für später), Abos von Hand mit Beginn und Ende, direkt freigeschaltete Funktionen, «Admin im Dienst» pro Zugang mit optionaler Admin-Gruppe (`admin_group`). Wirksame Freischaltungen nur bei aktivem Zugang, versionierte Snapshots pro User und Dienst, Webhooks `entitlements.changed` und `user.deleted`, API `GET /api/entitlements/{sub}`, Gruppen-Abgleich um Admin- und Funktionsgruppen erweitert, `entitlements:refresh` alle 15 Minuten (Beginn und Ende von Abos). Sperren und Entsperren von Zugängen und Abos mit Begründung per E-Mail. Portal «Meine Dienste» zeigt aktive Pläne und freigeschaltete Funktionen. Vertrag: [`docs/ENTITLEMENTS-API.md`](ENTITLEMENTS-API.md). Offen: die App-Seite (`ENTITLEMENTS_DRIVER`/`AUTH_ADMIN_SOURCE=account-manager`, KI-Freischaltung in der Shoppinglist); Rechnungen siehe Phase 6b.

**Phase 6b, Konto-Teil (2026-11-07, live):** Rechnungen mit Swiss QR-Bill (`sprain/swiss-qr-bill`, PDF mit `dompdf/dompdf`). Gläubiger und Einstellungen über `BILLING_*`; ohne IBAN bleibt die Abrechnung aus. Rechnungslauf täglich (Perioden ab Abo-Beginn im Voraus, Nummern pro Jahr fortlaufend, Referenz QRR mit QR-IBAN bzw. SCOR, Snapshots von Empfänger und Gläubiger), PDF per E-Mail, Zahlungen von Hand, überfällige Rechnungen mit Benachrichtigung der Admins und einer Erinnerung, Stornieren statt Löschen (10 Jahre). Portal «Rechnungen», Rechnungsadresse im Profil und im Admin-Bereich. Später: Import camt.054 mit Abgleich über die Referenz.

**Phase 9 (2026-11-07, live):** Konnektoren für externe Dienste (Interface, Auswahl und verschlüsselte Einstellungen pro Dienst, Aufrufe über die Queue mit Protokoll, Wiederholungen, Mail an die Admins bei Fehlern, «Erneut versuchen»), Konnektor `manual` (Mail an die Admins pro Schritt, Hinweise im Portal) und `wizarr` für Emby (Einladung per Mail und im Portal, Erkennung der Einlösung, Deaktivieren/Aktivieren, Löschen), Portal «Meine Dienste» mit dem Stand im Dienst. Nextcloud und Forgejo über OIDC mit Gruppeneinschränkung ohne eigenen Konnektor (Anleitung). **Emby direkt (2026-12-27):** Wizarr entfällt, der Konnektor `emby` verwaltet die Emby-User direkt (siehe 5.5). **Vaultwarden (2026-12-27):** Konnektor `vaultwarden` (Einladung bzw. Verknüpfung über die Adresse, Sperren = Deaktivieren, nie automatisch löschen, ausdrückliches Löschen für Admins; siehe 5.5). Offen: Emby-API gegen den echten Server prüfen (`docs/emby.md`, Abschnitt 7), Vaultwarden-Admin-API und SSO-Zuordnung prüfen (`docs/vaultwarden.md`, Abschnitt 8); bei Bedarf Konnektoren für die sofortige Sperre in Nextcloud/Forgejo.

**Phase 10, Konto-Teil (2026-11-14):** Die Apps melden ihre User (auch lokale ohne Konto) per API: vollständiger Abgleich `PUT /api/service-users` (bis 5000 pro Anfrage, sonst in Teilen mit `X-Sync-Started-At` und `complete`), einzelne Meldung `POST`, Löschen `DELETE /api/service-users/{id}`; Tabelle `service_users`, Zuordnung zu Konto-Usern über `oidc_sub`, sonst E-Mail. Admin-Bereich «Benutzer pro Dienst» (nur lesen, Filter Dienst, verknüpft, mit/ohne Konto, inaktiv seit X Tagen), Anzahl und Anteil verknüpfter User beim Dienst. Vertrag: [`docs/SERVICE-USERS-API.md`](SERVICE-USERS-API.md). Offen: die App-Seite (`ACCOUNT_MANAGER_REPORT_USERS`).

**Personenregister (2026-12-26, Konto, nur Admins):** Alle gemeldeten User (auch lokale) lassen sich in «Benutzer pro Dienst» als Person (User des Kontos) übernehmen: «Als Person importieren» (einzeln oder mehrere, Bestätigung mit Probelauf: neu/zugeordnet/übersprungen; gleiche E-Mail in mehreren Diensten = eine Person, bestehende Person mit der Adresse wird zugeordnet statt doppelt angelegt; die Person ist unbestätigt, ohne Identität in Pocket ID, ohne Zugänge, es geht keine Mail raus), «Person zuordnen» (Suche; widerspricht der User der Person, z. B. andere `oidc_sub` oder Adresse einer anderen Person, nur mit «Trotzdem zuordnen») und «Zuordnung lösen». Vorrang: gespeicherte Zuordnung (`service_users.user_id`, `link_source` `auto` beim Import bzw. `manual` von Hand; manuell ohne Person = gelöst) vor der berechneten (`oidc_sub`, dann E-Mail). Die Abgleiche der Apps ändern die Zuordnung nicht, ausser sie melden eine neue `oidc_sub` (2026-12-27): die Identität gewinnt. Gehört sie der zugeordneten Person, wird die Zuordnung berechnet; gehört sie einer anderen Person (oder war die Zeile gelöst), ersetzt sie die Zuordnung mit Eintrag im Änderungsprotokoll (ohne handelnde Person) und Hinweis «Zuordnung durch Anmeldedienst ersetzt» (30 Tage, `service_users.link_replaced_at`); ohne Person mit der Identität bleibt die Zuordnung mit Hinweis «Anmeldedienst-Identität ohne Person». Das macht der Abgleich als System, keine Moderatoren-Aktion. Bestehende Zeilen: `service-users:reconcile-links {--dry-run}` einmalig nach dem Deploy. Spalte «Zuordnung» (manuell/automatisch/berechnet/gelöst), Hinweis «Vorschlag» (gleiche E-Mail bzw. gleicher Name, nie automatisch), Filter «Ohne Person», auf der Personenseite «Konten in Diensten». CSV-Abgleich: Export der gefilterten Liste (Dienst, `external_id`, E-Mail und Name in der App, E-Mail und Name der Person; Zellen mit `=`, `+`, `-`, `@` am Anfang mit Apostroph), Import der bearbeiteten Datei mit Probelauf (Panel oder `service-users:import-csv {file} {--dry-run}`; strenge Prüfung mit Zeilennummern, bei einem Fehler wird nichts geändert). Folgt: Einladungen (Moderatoren siehe unten).

**Personen ohne E-Mail (2026-12-26, Konto, nur Admins):** Eine Person ohne E-Mail-Adresse ist **nur gelistet**: keine Anmeldung (kein Passwort, keine Identität in Pocket ID, keine Apps), keine E-Mails (der Mail-Kanal wird übersprungen, Rechnungen werden erstellt, aber nicht versendet). Entsteht im Admin-Bereich («Neue Person» ohne E-Mail, Hinweis «Nur gelistet») oder beim Import gemeldeter User ohne Adresse (eine Person pro User, nie über die E-Mail zusammengeführt). Admins brauchen immer eine Adresse (Notfall-Login). Dienste haben `requires_email` (Standard an, bestehende Dienste an): Ohne bestätigte Adresse bzw. Identität gibt es keinen Zugang zu solchen Diensten (Auswahl im Panel gesperrt, Code verweigert), nur zu Diensten mit `requires_email = false` (z. B. manuelle). Braucht die Person einen solchen Dienst, trägt ein Admin mit «E-Mail hinzufügen» die Adresse ein: Bestätigungslink per E-Mail (Double-Opt-in über die Registrierung, `registrations.user_id`, 7 Tage, ein neuer Link ersetzt den alten); nach der Bestätigung gilt die Adresse als bestätigt, das Konto legt die Identität an bzw. verknüpft eine bestehende (wie bei der Selbstregistrierung, mit Login-Code) und der Zugang kann freigegeben werden. Gehört die Adresse (oder die gefundene Identität) schon einer anderen Person, gibt es eine klare Meldung und nichts wird zusammengeführt. Personen mit unbestätigter Adresse ohne Identität (z. B. aus dem Import) erhalten gleich «Bestätigung anfordern». Liste und Personenseite zeigen «Anmeldung»: «Nur gelistet», «E-Mail ausstehend», «Mit Konto» (Identität oder Notfall-Passwort eines Admins; Filter). Die Apps melden weiterhin immer eine Adresse (Vertrag unverändert); `service_users.email` ist nur für spätere Konnektoren (z. B. Emby) nullable. Moderatoren ab Stufe 2 dürfen E-Mails hinzufügen (siehe «Moderatoren»).

**Moderatoren (2026-12-26, Konto):** Neben den Admins (`users.is_admin`, dürfen alles wie bisher) gibt es Moderatoren in drei aufbauenden Stufen (`users.moderator_level`): **1 «Einladen»** (Einladungen erstellen und die eigenen verwalten, siehe «Einladungen»; das Dashboard zeigt «Einladung erstellen»), **2 «Verwalten»** (zusätzlich Personen und Personenregister sehen, Personen ergänzen, «E-Mail hinzufügen»/«Bestätigung anfordern», importieren, zuordnen, lösen, CSV, Zugänge erteilen und Anfragen freigeben, aber nur für Dienste mit «Moderatoren dürfen freigeben»), **3 «Löschen»** (zusätzlich Personen löschen, mit Bestätigung, die die Person nennt; Ablauf wie bei Admins mit Konnektoren und Webhooks). Ein User ist entweder Admin oder Moderator (Admin gewinnt, `accounts:make-admin` entfernt die Stufe); Moderatoren brauchen eine bestätigte Adresse bzw. eine Identität und melden sich wie Admins über Pocket ID an (Panel `/admin`, Navigation nur mit dem, was die Stufe darf). Nie für Moderatoren: Rollen, Admin-Flag und Stufen ändern (auch nicht mit gefälschten Anfragen; das Modell lehnt Rollenänderungen durch Nicht-Admins ab), Dienste, Pläne, Funktionen, Abos, Rechnungen, Quitto, Konnektoren, Ankündigungen, Webhooks, Haushalte, Einstellungen und das Änderungsprotokoll; Admins, sich selbst und Moderatoren der gleichen oder einer höheren Stufe bearbeiten oder löschen (auch keine App-User solcher Personen zuordnen oder lösen); «Admin im Dienst», Benutzernamen und IDs im Dienst, Sperren. Der letzte Admin bleibt (weder entfernen noch löschen). Die Rechte stehen zentral in `App\Auth\Permissions` (Gate-Fähigkeiten und Policies); jede Moderatoren-Aktion prüft die Fähigkeit in der Oberfläche und auf dem Server und schreibt einen Eintrag ins Änderungsprotokoll (`audit_logs`, nur Admins: Liste mit Filter nach Person und Aktion; Person erstellt/gelöscht, Import, CSV, zuordnen/lösen, Zugang erteilt/freigegeben, E-Mail-Bestätigung angefordert, Admin-Rolle und Stufe geändert). Die Apps erfahren nichts davon (Freischaltungen und Webhooks unverändert, Moderatoren sind keine App-Admins). Einladungen und lokale App-User löschen siehe unten.

**Benutzernamen (2026-12-26, Konto):** Jede **neue** Person braucht Vor- und Nachname (`users.first_name`, `users.last_name`); `users.name` bleibt der Anzeigename und ist immer «Vorname Nachname», sobald beide gesetzt sind (ändert jemand nur den Anzeigenamen, z. B. im Profil, folgen die Teile bei genau zwei Wörtern, sonst werden sie geleert). Der Benutzername (`users.username`, eindeutig, klein gespeichert, also unabhängig von Gross-/Kleinschreibung) hat das Format `vorname.nachname`: klein, ASCII (ä→ae, ö→oe, ü→ue, ß→ss, Akzente ohne Akzent, sonst ASCII-Ersatz), Apostrophe und Punkte entfallen, vom Vornamen nur das erste Wort, beim Nachnamen alle Wörter mit `-` (`van der Berg` → `van-der-berg`), Regex `^[a-z0-9]+([._-][a-z0-9]+)*$`, 3–50 Zeichen (Pocket ID erlaubt 50), reservierte Namen in `config/identity.php` (`usernames.reserved`). Ist er vergeben (andere Person oder anderer User in Pocket ID), gibt es **keine** Nummer: das Konto meldet «vergeben» und ein Admin setzt ihn von Hand (`App\Accounts\UsernameGenerator`, Regel `App\Rules\UsernameRules`). Im Formular «Neue Person» erscheint der Vorschlag live; **nur Admins** setzen oder ändern ihn (Fähigkeit `set-username`, auch gefälschte Anfragen von Moderatoren werden abgelehnt), Moderatoren sehen ihn nur und erhalten den erzeugten, bei einer Kollision wird die Person ohne Benutzernamen gespeichert. Der Benutzername geht als `username` an Pocket ID: beim Anlegen der Identität («E-Mail hinzufügen», Bestätigung) genau dieser (vergeben → Fehler, alles wird zurückgerollt), eine Änderung durch einen Admin sofort (lehnt Pocket ID ab, bleibt der lokale Wert). Ohne Benutzername (Selbstregistrierung, bestehende Personen) bleibt der aus der Adresse abgeleitete. **Die Apps verknüpfen nie über den Benutzernamen** (weiter über `sub` bzw. bestätigte Adresse); Freischaltungen, Webhooks und Claims bleiben unverändert. Bestehende Personen werden nicht gezwungen: Liste mit Spalte «Benutzername», Hinweis «Name unvollständig», Filter «Name unvollständig» und «Ohne Benutzernamen»; Personenregister und CSV übernehmen Vor-/Nachname (CSV-Spalten `person_first_name`, `person_last_name`, `person_username` nur von Admins) bzw. teilen einen Namen aus genau zwei Wörtern, sonst ohne Benutzernamen mit Hinweis. `accounts:backfill-usernames` (Standard Probelauf, `--apply` setzt) schlägt für bestehende Personen mit genau zwei Wörtern im Namen den freien Benutzernamen vor und listet alle anderen; überschreibt nie einen Benutzernamen und ändert nichts in Pocket ID (bestehende Pocket-ID-Benutzernamen bleiben). Änderungen am Benutzernamen (mit Quelle) und an Namen durch Admins/Moderatoren stehen im Änderungsprotokoll. Folgt: Konnektoren, die den Benutzernamen verwenden (z. B. Emby).

| Fähigkeit | Admin | Stufe 1 «Einladen» | Stufe 2 «Verwalten» | Stufe 3 «Löschen» |
|---|---|---|---|---|
| Panel öffnen (`canAccessPanel`) | ja | ja (nur Dashboard) | ja | ja |
| Einladen (`invite`): Einladungen erstellen, eigene verwalten (neuer Link, verlängern, widerrufen, Bestätigung erneut senden) | ja, alle Einladungen, alle Dienste, ohne Kontingent | ja, nur Dienste mit «Moderatoren dürfen freigeben», höchstens `INVITATION_MAX_OPEN_PER_MODERATOR` offene | wie Stufe 1 | wie Stufe 1 |
| Alle Einladungen sehen (`view-all-invitations`) | ja | – (nur die eigenen) | ja (handeln nur bei den eigenen) | ja (handeln nur bei den eigenen) |
| Benutzername in einer Einladung vorgeben (`set-username`) | ja | – | – | – |
| Personen und Personenregister sehen (`view-persons`) | ja | – | ja | ja |
| Personen erstellen und ergänzen, E-Mail-Bestätigung, importieren/zuordnen/lösen, CSV (`manage-persons`) | ja | – | ja, nur Personen unter der eigenen Stufe | ja, nur Personen unter der eigenen Stufe |
| Zugang erteilen und freigeben (`grant-access`) | ja, alle Dienste | – | nur Dienste mit «Moderatoren dürfen freigeben» | nur Dienste mit «Moderatoren dürfen freigeben» |
| Personen löschen (`delete-persons`) | ja, ausser dem letzten Admin | – | – | ja, keine Admins, nicht sich selbst, keine gleiche oder höhere Stufe |
| Lokale App-User löschen (`delete-persons`, nur ohne `oidc_sub`) | ja | – | – | ja, nur ohne Person oder mit einer Person unter der eigenen Stufe |
| Rollen und Stufen, Dienste, Pläne, Abos, Rechnungen, Quitto, Konnektoren, Ankündigungen, Webhooks, Haushalte, Änderungsprotokoll (`administer`) | ja | – | – | – |

**Einladungen (2026-12-26, Konto):** Ein Admin oder Moderator (ab Stufe 1) erstellt im Panel unter «Einladungen» eine Einladung **ohne E-Mail-Adresse**: Notiz (nur für Admins und die einladende Person), optional Vor- und Nachname, optional E-Mail (bindet die Einladung an diese Adresse: vorausgefüllt, nicht änderbar), optional Benutzername (nur Admins, z. B. wenn `vorname.nachname` vergeben ist), die Dienste, die nach der Registrierung **automatisch aktiv** werden (Checkboxen, vorausgewählt nach `services.invitation_default`, Schalter «In Einladungen vorausgewählt» im Dienst; Moderatoren sehen und dürfen nur Dienste mit «Moderatoren dürfen freigeben», auch serverseitig geprüft) und die Gültigkeit (1, 3, 7, 14, 30 Tage, 3 oder 6 Monate; Standard `INVITATION_LIFETIME_DAYS`, 14). Das Ergebnis ist ein Link `/join/{token}` (48 Zeichen, gespeichert nur als SHA-256), der **einmal** in einem Dialog zum Kopieren erscheint; die einladende Person schickt ihn selbst (Chat usw.). «Neuer Link» macht den alten (und eine offene E-Mail-Bestätigung) ungültig und zeigt den neuen einmal.

- **Ablauf:** Die eingeladene Person öffnet den Link, sieht wer einlädt und welche Dienste eingerichtet werden, gibt Vor- und Nachname ein (falls nicht vorgegeben) und ihre E-Mail-Adresse (Honeypot, Zeitfalle, `throttle:10,1` wie bei der Registrierung) → Bestätigungsmail (`registrations` mit `account_invitation_id`, gehashter Token, höchstens bis zum Ablauf der Einladung bzw. 7 Tage) → der Link der Mail zeigt nur einen Knopf (Mail-Scanner) → `Registrar::confirm()` legt erst jetzt die Person an (Namen, bestätigte Adresse, Benutzername `vorname.nachname` bzw. der vorgegebene), die Pocket-ID-Identität mit **genau diesem Benutzernamen**, die Zugänge der Einladung **aktiv** (die Einladung ist die Freigabe; Konnektoren und Gruppen-Sync wie bei jeder Aktivierung, gesperrte Zugänge bleiben gesperrt) und schickt den Login-Code. Ist der Benutzername vergeben oder reserviert, sagt die Seite «wende dich an die Person, die dich eingeladen hat» (nie eine Nummer); ein Admin gibt dann in einer neuen Einladung einen anderen vor.
- **Bestehende Adresse:** Gehört die eingegebene Adresse schon einer Person, wird **nichts zusammengeführt**: Die Mail sagt «Du hast bereits ein Konto, melde dich an» mit dem Einladungslink (die Seite antwortet gleich wie bei einer neuen Adresse). Angemeldet zeigt der Link «Zu meinem Konto hinzufügen» (Zustimmung per Knopf): die Dienste kommen dazu, Benutzername und Namen bleiben; weichen die Namen von der Vorgabe ab, bekommen die Admins einen Hinweis (Mail und Spalte «Eingelöst von»). Eine vorgegebene Adresse gilt auch hier: andere Konten können die Einladung nicht einlösen.
- **Ungültige Links:** Unbekannte, abgelaufene, widerrufene und eingelöste Links zeigen dieselbe neutrale Seite «Dieser Link ist nicht (mehr) gültig. Frag die Person, die dich eingeladen hat.» mit demselben Status (404).
- **Ohne E-Mail (2026-12-27):** Brauchen **alle** Dienste der Einladung keine Adresse (`requires_email = false`, z. B. Emby), ist die Einladung automatisch «ohne E-Mail»: Schalter «E-Mail-Bestätigung verlangen» im Formular (Standard an, sobald ein gewählter Dienst eine Adresse braucht oder keiner gewählt ist, sonst aus; einschalten geht immer, ausschalten lehnt der Server bei solchen Diensten und bei einer vorgegebenen Adresse ab; `account_invitations.requires_email`). Die Einladungsseite zeigt dann die Namen (vorgegeben oder abgefragt), die Dienste und ein **Passwort** (zweimal, mindestens 12 Zeichen wie im Portal) für die Dienste mit eigenem Passwort; beim Absenden entsteht **in einem Schritt ohne Mail** eine nur gelistete Person (keine Adresse, keine Identität, kein Login), Benutzername wie oben (vorgegeben oder `vorname.nachname`, vergeben → «wende dich an die Person»), die Zugänge aktiv über die Einladung, und der Konnektor legt den Emby-User an und setzt das Passwort **in derselben Anfrage** (nicht über die Queue; nie gespeichert, protokolliert, gemailt, nicht im Änderungsprotokoll und nicht in den Konnektor-Läufen). Reihenfolge: Einladung sperren (Zeilensperre, ein zweites Absenden findet sie eingelöst und sieht die neutrale Seite), Person und Zugänge schreiben, Emby-User anlegen und Passwort setzen, Einladung abschliessen, Commit. Scheitert Emby oder etwas danach, wird lokal alles zurückgerollt, der in diesem Versuch erstellte Emby-User sofort wieder gelöscht (gelingt das nicht, ein Lauf «Entfernen» über die Queue mit Mail an die Admins nach dem letzten Versuch), die Seite meldet neutral «bitte später nochmals» und der Link bleibt gültig; die Admins erhalten keine Fehler-Mail für den synchronen Schritt. Optional «E-Mail (für weitere Dienste, später)»: unbestätigt bei der Person gespeichert, die normale Bestätigungsmail (wie «E-Mail hinzufügen»; die Bestätigung legt die Identität mit dem Benutzernamen an); gehört die Adresse einer anderen Person, lehnt die Seite neutral ab und nichts wird zusammengeführt. Angemeldete Personen sehen wie bisher «Zu meinem Konto hinzufügen». Braucht ein Dienst inzwischen eine Adresse, gilt wieder der Ablauf mit Bestätigung. Gültigkeit standardmässig `INVITATION_LIFETIME_DAYS_NO_EMAIL` (7) Tage, der Link ist der einzige Nachweis (Kopierdialog weist darauf hin); Liste mit Badge «ohne E-Mail»; Änderungsprotokoll «erstellt» mit `requires_email`, «eingelöst» mit `without_email`, «Passwort im Dienst gesetzt» (ohne Werte); Mails an die Admins beim Erstellen und Einlösen wie sonst.
- **Grenzen:** ein Link, eine Einlösung; höchstens 3 Bestätigungsmails pro Einladung (Eingabe und «Bestätigung erneut senden»); Moderatoren höchstens `INVITATION_MAX_OPEN_PER_MODERATOR` (10) offene Einladungen, Admins unbegrenzt. Unabhängig von `AUTH_SIGNUP_ENABLED`, braucht aber einen verwalteten Anmeldedienst (`IDENTITY_DRIVER=pocket-id`; sonst ist «Einladung erstellen» gesperrt und jeder Link ungültig).
- **Aufräumen:** `invitations:prune` (täglich) löscht nicht eingelöste Einladungen `INVITATION_PRUNE_GRACE_DAYS` (14) Tage nach Ablauf bzw. Widerruf (bis dahin verlängern oder neuer Link möglich) samt offenen Bestätigungen. Eingelöste Einladungen bleiben ein Jahr als Protokoll, danach wird nur der Token-Hash geleert. Personen, Identitäten und Zugänge werden nie gelöscht.
- **Rechte und Protokoll:** Stufe 1 sieht nur die eigenen Einladungen, Stufe 2 und 3 alle (handeln nur bei den eigenen), Admins alle. Erstellen, neuer Link, verlängern, widerrufen, Bestätigung erneut senden und das Einlösen stehen im Änderungsprotokoll (ohne Token, Adressen oder Mailtexte). Die Admins (nicht die einladende Person) bekommen eine Mail beim Erstellen und beim Einlösen.

**Lokale App-User löschen (2026-12-26, Konto-Teil):** `user.deleted` erreicht nur User mit Identität. Lokale App-User (von der App gemeldet, ohne `oidc_sub`) löscht ein Admin oder Moderator der Stufe 3 in «Benutzer pro Dienst» mit «Lokalen App-User löschen» (einzeln oder bis 25 auf einmal; Bestätigung nennt App und User, Wahl «Geteilte Inhalte in den Apps» wie beim Löschen einer Person). Das Konto ruft die App **synchron** über ihre Webhook-URL mit `app_user.deleted` auf (gleiche Signatur, 10 s, keine Wiederholung, keine Queue; nur `external_id`, E-Mail und optional `shared_content`). `deleted`/`not_found` entfernt den Eintrag (die Person bleibt), `409 refused` (`linked`, `protected`, `mismatch`) und Fehler lassen ihn stehen und werden erklärt; ein neuer Versuch nur von Hand. Jede Anfrage steht im Änderungsprotokoll. Verknüpfte User gehen weiter über die Person (`user.deleted`). Die Apps schicken dem User keine E-Mail. Vertrag: [`docs/ENTITLEMENTS-API.md`](ENTITLEMENTS-API.md) 5.3. Offen: die App-Seite (Shoppinglist, Chorelist, RecipeManager).

**Phase 11 (Ankündigungen), Konto-Teil (2026-11-14):** Der Admin schreibt im Konto Ankündigungen und die Apps zeigen sie an.
- **Konto (umgesetzt):** Tabelle `announcements` (`uuid`, `title` und `body` als Markdown in de/en, `type` `feature`|`info`|`maintenance`, Ziel `all` oder Auswahl in `announcement_service`, `channels` 1..n aus `in_app`, `banner`, `push`, `email`, `publish_at`, `expires_at`, optional Link und Bild, `announced_at`). Status abgeleitet (Entwurf, geplant, veröffentlicht, abgelaufen). Admin-Bereich «Ankündigungen» mit Vorschau pro Kanal und Sprache, Status-Filter und Versand-Protokoll (`announcement_deliveries`, von den Apps gemeldet).
- **API und Webhook (umgesetzt):** `GET /api/announcements?since=` (Service-Auth) liefert die veröffentlichten Ankündigungen des Dienstes beider Sprachen (auch als HTML und Kurztext), dazu `deleted` (UUIDs, die der Dienst seit `since` nicht mehr sieht, aus `announcement_removals`) und `server_time` für den nächsten Abruf; Änderungszeit = später von `updated_at` und `publish_at`, damit geplante nicht verloren gehen. `POST /api/announcements/{uuid}/deliveries` für das Versand-Protokoll. Webhook `announcements.changed` an die Dienste, deren Liste sich ändert, auch wenn eine geplante live geht (`announcements:publish` jede Minute); sonst Abruf alle 15 Minuten. Vertrag: [`docs/ANNOUNCEMENTS-API.md`](ANNOUNCEMENTS-API.md). Offen: die App-Seite.
- **Apps:** `ANNOUNCEMENTS_DRIVER=account-manager` (wie bei den Haushalten), lokale Kopie plus `announcement_reads` (gelesen/ausgeblendet pro User). Der Gelesen-Status bleibt in der App, damit es auch für User ohne Konto funktioniert. Neue User sehen keine Ankündigungen von vor ihrer Registrierung (ausser `maintenance`).
- **Kanäle:** `in_app` = Glocke mit Zähler und Liste «Neuigkeiten» (in den PWAs offline lesbar); `banner` = einmalig oben in der App (Muster wie der Verknüpfungs-Hinweis); `push` = Web Push der App (alle drei Apps, nur mit Zustimmung); `email` = über die App an ihre User, Einstellung `alle` / `nur Wartung` (Standard) / `keine`, Abmeldelink setzt `keine`. Versand per Queue in kleinen Paketen, nur für Ankündigungen bis 7 Tage alt; zurückgezogene werden in den Apps nur ausgeblendet (umgesetzt in den Apps 2026-11-15).
- **Quitto** ist ein eigenes Produkt und verwaltet seine Ankündigungen selbst (eigener Admin-Bereich), mit derselben Struktur und denselben Kanälen; keine Abhängigkeit vom Konto.
- Aufwand grob: Konto 1–1,5 Tage, pro App 0,5–1 Tag (Push in Shoppinglist/RecipeManager zusätzlich), Quitto 1,5 Tage.

In den Phasen 2–3 gibt es noch kein Konto und in Pocket ID keine Selbstregistrierung. SSO wird dort nur mit von Hand angelegten Test- und Admin-Accounts genutzt; alle anderen User melden sich weiter lokal an. Ab Phase 5 wechseln bestehende User freiwillig (Abschnitt 7).

**Lokale Entwicklung:** Passkeys brauchen HTTPS und eine feste Domain. Pocket ID läuft lokal als zusätzlicher DDEV-Dienst (z. B. `login.<projekt>.ddev.site`); für automatisierte Tests wird der OIDC-Anbieter gemockt.

## 10. Risiken

- **Passkey-only:** Für weniger technikaffine User eine Hürde. Ausweg: Login-Codes per E-Mail, lokaler Login bleibt möglich.
- **Zentraler Ausfallpunkt:** Fällt Pocket ID aus, geht kein SSO-Login. Abhilfe: Backups, Monitoring, lokaler Notfall-Admin pro App.
- **Veraltete Freischaltungen:** Gruppen aus dem Token gelten nur beim Login; danach laufen die Sitzungen der Apps weiter. Abhilfe: Webhooks, periodischer Abgleich und Prüfung der lokal gespeicherten Freischaltungen bei jeder geschützten Aktion.
- **Ausfall des Kontos:** Apps arbeiten mit dem letzten bekannten Stand weiter (Freischaltungen, Haushalte); neue Registrierungen und Änderungen sind bis zur Wiederherstellung nicht möglich.
- **Account-Übernahme beim Verknüpfen:** Nur über bestätigte E-Mail-Adressen verknüpfen.
- **Haushalte und Rechte:** Freigaben werden über zwei Wege aufgelöst (Einzelperson und Haushalt). Policies und Abfragen müssen beide konsequent berücksichtigen; dafür braucht es gezielte Tests, auch für das Entfernen von Mitgliedern und den Offline-Sync.
- **Aufwand:** Konto mit Abrechnung ist ein eigenes Projekt. Die Phasen 1–3 bringen schon ohne Konto Nutzen.

## 11. Entscheidungen

### Entschieden (2026-11-01)

- **Namen und Subdomains:** AccountManager, für User «Konto» unter `konto.<domain>`; Pocket ID unter `login.<domain>`.
- **Server:** Pocket ID läuft auf Benjamins privatem Server (Portainer); der AccountManager läuft auf KeyHelp wie die anderen Apps (Forgejo-Deploy).
- **Passkeys:** Passkeys mit E-Mail-Login-Code als Ausweg sind in Ordnung, Pocket ID ist gesetzt.
- **Fremde Hoster:** Auch der AccountManager muss von anderen Hostern betrieben werden können, also generisch, ohne feste Bezüge zu einer Domain oder einem Server (alles über Konfiguration).
- **Reihenfolge:** zuerst SSO (Phasen 1–3), direkt danach AccountManager (Phase 4 ff.). Die Aufgabenliste entsteht in einer separaten Session.
- **Haushalte:** Ein User kann in mehreren Haushalten sein; Rechte werden pro geteiltem Inhalt vergeben (wie bei Kochbüchern).

- **Repo:** öffentlich auf GitHub wie die anderen Apps.
- **Preise, MWST, Währung:** konfigurierbar (siehe 5.4).
- **Zahlungsverzug:** keine automatische Sperre. Benachrichtigung an den Admin, Sperre von Hand mit vordefinierter oder eigener Begründung, E-Mail an den User (siehe 5.4).

- **Account löschen:** Das Konto schickt `user.deleted`; jede App löscht den User und seine privaten Inhalte, geteilte Inhalte gehen an einen anderen Haushalts-Admin bzw. ein anderes Mitglied über oder werden gelöscht. Der löschende Admin wählt das pro Löschung im Dialog («Geteilte Inhalte in den Apps»: Übergeben, Löschen oder Standard der App, Vorgabe Standard); die Wahl geht als optionales `shared_content` (`transfer`|`delete`) mit, ohne Wahl gilt die Einstellung der App (2026-12-25).
- **Admin-Rechte in den Apps:** standardmässig lokal. Optional zentral über das Konto (`AUTH_ADMIN_SOURCE=account-manager`: massgebend ist das Feld `admin` des Freischaltungs-Snapshots, nicht die Gruppe im Token; siehe 6).
- **E-Mail-Versand:** standardmässig derselbe SMTP-Server wie die Apps, pro Dienst im Konto überschreibbar (`mailers`).
- **Identitätsanbieter im AccountManager:** austauschbare Schnittstelle `IdentityProvider`, zuerst nur mit Pocket ID umgesetzt. Ohne passenden Treiber läuft ein reduzierter Betrieb: Login per OIDC, Zugänge und Gruppen pflegt der Admin von Hand im Identitätsanbieter; Abos, Rechnungen und Haushalte funktionieren weiter. Weitere Treiber (z. B. Authentik) erst bei konkretem Bedarf.

- **Bestehende Tools (geprüft 2026-11-01):** Wizarr wird für Medienserver übernommen (2026-12-27 ersetzt durch die direkte Emby-Anbindung). Authentik (statt Pocket ID) und Invoice Ninja (statt eigener Abrechnung) werden nicht verwendet; Login bleibt Pocket ID, die Abrechnung wird selbst gebaut.

### Entschieden (2026-11-07, Phase 8)

- **Authentifizierung der Apps:** Die «Client-Credentials» sind ein Secret pro Dienst (64 Hex-Zeichen, im Konto verschlüsselt gespeichert, einmal angezeigt, erneuerbar). Die Apps rufen die API mit HTTP Basic auf (Schlüssel des Dienstes als Benutzer, Secret als Passwort); dasselbe Secret signiert die Webhooks. Kein OAuth-Server und kein neues Paket nötig; ein Wert pro App genügt. Das Secret muss im Klartext verfügbar sein (HMAC), daher verschlüsselt statt gehasht, Vergleich mit `hash_equals`.
- **Webhook-Felder statt Tabelle `webhooks`:** pro Dienst eine URL (`services.webhook_url`), Protokoll in `webhook_deliveries` mit Bezug zum Dienst.
- **Empfänger und Sichtbarkeit:** Ereignisse und API-Antworten nur an bzw. für Dienste, in denen mindestens ein betroffenes Mitglied einen Zugang hat. Der Snapshot enthält trotzdem alle Mitglieder (nur `sub` und Rolle), damit alle Dienste denselben Stand pro Version sehen.
- **Reihenfolge:** Jedes Ereignis trägt den vollständigen Stand mit einer Versionsnummer pro Haushalt; die Apps setzen ihren Stand darauf und ignorieren ältere Versionen. Unbekannte Haushalte bestätigen sie per API (`404` = gelöscht).
- **Rollenwechsel:** eigenes Ereignis `household.member_updated`.
- **Import beim Umstieg:** bestätigt ein Admin des Kontos (nicht die Haushalts-Admins), weil dabei Mitglieder aus der App in einen bestehenden Haushalt kommen können.
- **Mitglieder ohne Identität** (lokale Notfall-Admins) können Haushalten beitreten, erscheinen aber nicht in den Snapshots.

### Entschieden (2026-11-07, Phase 6a)

- **Admin-Recht in den Apps:** Feld «Admin im Dienst» (`service_accounts.is_admin`) statt einer reservierten Funktion `<dienst>.admin`. Es geht als `admin` in den Snapshot und, falls der Dienst eine `admin_group` hat, als Gruppe an den Anmeldedienst (wie die Zugangsgruppe). Gilt nur bei aktivem Zugang; lokale Notfall-Admins der Apps bleiben immer Admin.
- **Nur mit aktivem Zugang:** Abos und direkte Freischaltungen wirken nur, solange der Zugang zum Dienst `active` ist; sonst sind `features` leer und `admin` ist `false`. Der Status geht mit (`active`, `requested`, `suspended`, `none`).
- **Snapshot pro User und Dienst mit Version:** wie bei den Haushalten vollständiger Stand statt Delta; die Version steigt nur bei einer tatsächlichen Änderung (Vergleich über einen Hash) und läuft nach einem gelöschten Zugang weiter. Die API rechnet vor der Antwort neu.
- **Datenschutz:** Apps erhalten nur `sub`, Dienstschlüssel, Status, Admin-Flag und Funktionsschlüssel ihres eigenen Dienstes; keine Pläne, Preise, Notizen oder Sperrgründe. `404` der API für unbekannte User und User ohne Zugang gleich.
- **`user.deleted`:** an alle Dienste mit Webhook, in denen der User einen Zugang hat (beliebiger Status) oder hatte; nur die `sub`, dazu optional `shared_content` (`transfer`|`delete`, Wahl des Admins beim Löschen; fehlt bei «Standard der App»). Den Zugang entfernen ist kein Löschen (`entitlements.changed` mit `status: none`).
- **Pläne schalten nur Funktionen frei,** keine Zugänge: Zugänge bleiben bei Registrierung und Admin (Selbstregistrierung, Freigabe). Bündel-Pläne ohne Dienst schalten Funktionen mehrerer Dienste frei.
- **Zeitgesteuerte Abos:** `starts_at`/`ends_at`, `entitlements:refresh` alle 15 Minuten; abgelaufene Abos werden `ended`.
- **Sperrgründe:** vorerst Freitext; vordefinierte, mehrsprachige Begründungen (`suspension_reasons`) folgen mit den Rechnungen.

### Entschieden (2026-11-07, Phase 6b)

- **Pakete:** `sprain/swiss-qr-bill` für die QR-Daten (Validierung, Referenzen, QR-Code) und `dompdf/dompdf` für das PDF; den Zahlteil zeichnet das Konto selbst als HTML (Masse nach Style Guide), damit kein weiteres PDF-Paket nötig ist.
- **Einstellungen aus `.env` statt Tabelle `settings`:** wie die übrige Konfiguration, generisch für andere Hoster. Ohne `BILLING_CREDITOR_IBAN` gibt es keinen Rechnungslauf; eine unpassende Kombination (z. B. QRR ohne QR-IBAN) stoppt den Lauf mit Meldung.
- **Perioden:** im Voraus ab dem Beginn des Abos (Stichtag = Starttag, Monatsende ohne Überlauf), keine anteiligen Beträge; die letzte Periode vor `ends_at` wird voll verrechnet. Gesperrte Abos laufen weiter (die Sperre betrifft die Funktionen); wer nicht mehr zahlen soll, wird beendet.
- **Eine Rechnung pro User und Währung pro Lauf,** Nummer `<Präfix><Jahr>-0001` fortlaufend pro Jahr; die Referenz entsteht aus Jahr und Laufnummer (eindeutig, für den späteren camt.054-Abgleich).
- **Snapshots:** Empfänger, Gläubiger und Positionen werden mit der Rechnung gespeichert; das PDF lässt sich jederzeit gleich neu erzeugen. Rechnungen werden nie gelöscht (auch nicht mit dem User), nur storniert.
- **Verzug:** eine Benachrichtigung an die Admins pro Lauf, genau eine Erinnerung an den User; Sperren bleibt von Hand (Sprung von der Rechnung zum User).
- **MWST:** vorerst kein Satz, nur ein optionaler Hinweis (`BILLING_VAT_NOTE`) und die MWST-Nummer; `tax_rates` folgt bei Bedarf.

### Entschieden (2026-11-07, Phase 9)

- **Konnektor pro Dienst** (`services.connector`) statt pro Typ; Standard `oidc-group` lässt bestehende Dienste unverändert (nur Gruppen-Abgleich, keine Protokolleinträge). Der Gruppen-Abgleich läuft für alle Konnektoren weiter.
- **Einstellungen in der Datenbank** (`connector_config`, verschlüsselt) statt `.env`: pro Dienst verschieden, im Admin-Bereich pflegbar; der API-Schlüssel wird nur geschrieben, nie angezeigt.
- **Auslöser im Observer** der Zugänge (Statuswechsel), beim Löschen des Users in `User::deleting` (die Zugänge gehen per Kaskade ohne Ereignisse). Requested-Zugänge waren nie eingerichtet und lösen nichts aus.
- **Protokoll und Wiederholung** wie bei den Webhooks: eigene Tabelle `connector_runs`, Job mit wachsenden Abständen, endgültige Fehler per Mail an die Admins; erfolgreiche Einträge werden nach 90 Tagen gelöscht (`connectors:prune`), fehlgeschlagene bleiben.
- **Wizarr (bis 2026-12-27):** Einladungen immer für eine Nutzung (`unlimited: false`); die Einlösung erkennt ein geplanter Abgleich (Wizarr hat keine Webhooks an das Konto); ohne Zuordnung trägt der Admin die Wizarr-User-ID von Hand ein. Sperren = Deaktivieren (Emby/Jellyfin unterstützen es); löscht Wizarr den User mangels Unterstützung, lädt das Entsperren neu ein.
- **Nextcloud, Forgejo:** kein eigener Konnektor; Sperre über die Gruppe beim nächsten Login, sofortige Sperre von Hand (bekannte Grenze, siehe Anleitung).

### Entschieden (2026-12-27, Emby direkt)

- **Wizarr entfällt:** Der Umweg über Einladungslinks brachte unzuordenbare Einlösungen, und Wizarr löschte User bei fehlgeschlagenem Deaktivieren. Das Konto spricht direkt mit Emby (API-Schlüssel), Sperren ist nur noch `IsDisabled` und löscht nie.
- **Benutzername = Login in Emby:** Der Emby-User heisst wie die Person (`vorname.nachname`); ohne Benutzernamen gibt es kein Emby-Konto, es wird nie einer erfunden. Bestehende Emby-User gleichen Namens werden nie still übernommen.
- **Vorlage statt Einstellungen im Konto:** Bibliotheken, Rechte, Jugendschutz und Sprache pflegt Benjamin an einem deaktivierten Vorlage-User in Emby; das Konto kopiert ihn (live oder Snapshot), das Admin-Recht nie.
- **Passwort nur bei der Person:** nie gemailt oder gespeichert; die Person setzt es im Portal (frische Anmeldung), Personen ohne Login erhalten ein einmal angezeigtes Initialpasswort, das ein Admin oder Moderator persönlich übergibt.
- **Herkunft entscheidet über das Löschen:** nur selbst erstellte Emby-User (`origin = created`) werden gelöscht; verknüpfte und aus Wizarr übernommene nie. Ausdrücklich löschen kann nur ein Admin mit «Emby-User löschen» (auch verknüpfte, übernommene und Emby-User ohne Person; eingetippter Name, Änderungsprotokoll; nie der Vorlage-User oder Emby-Administratoren, nie Moderatoren).

### Entschieden (2026-12-27, Vaultwarden)

- **Zugang über die Gruppe, Konto in Vaultwarden über die Adresse:** Vaultwarden prüft keine Gruppen; der OIDC-Client in Pocket ID ist auf die Zugangsgruppe beschränkt, die das Konto pflegt. Weil Vaultwarden ein eigenes Master-Passwort braucht, lädt das Konto die bestätigte Adresse ein bzw. verknüpft einen vorhandenen User mit dieser Adresse (`requires_email` an).
- **Nie automatisch löschen:** Entfernen deaktiviert und meldet ab (ohne `SSO_ONLY` ginge sonst der Login mit Master-Passwort weiter); der Tresor bleibt. Löschen ist eine ausdrückliche Admin-Aktion, nur mit der Dienst-Einstellung, eingetippter Adresse und Änderungsprotokoll; Moderatoren nie.
- **`SSO_ONLY` später:** erst, wenn das Master-Passwort-Konzept (Wiederherstellung, Notfallzugriff) geklärt ist.

### Entschieden (2026-12-28, Avatare)

- **Konto als Quelle:** das Bild entsteht im Konto und geht an Pocket ID und Emby, nie umgekehrt automatisch; Übernahmen aus Emby nur ausdrücklich durch einen Admin, danach sofort verteilt.
- **Neu codieren statt speichern:** keine Originaldatei, keine Metadaten (GPS), Typ aus dem Inhalt, Pixel-Obergrenze vor dem Dekodieren.
- **Öffentlich nur bei Pocket ID:** das Konto liefert das Bild nie öffentlich aus; Pocket ID stellt es unter einer öffentlichen URL mit der User-ID bereit (für den `picture`-Claim), das ist mit dem Hochladen abgedeckt.
- **Ohne Einwilligungsschritt:** das Hochladen (selbst oder durch das Team) bestätigt die Verteilung an alle Dienste; Häkchen und «Einwilligung bestätigen» entfallen, `avatar_consent_at` hält nur noch fest, wann das Bild freigegeben wurde.

### Entschieden (2026-11-14)

- **Rechnungen abschaltbar:** `BILLING_ENABLED=false` blendet alles zu Rechnungen aus (auch bestehende Rechnungen für die User), ohne Daten zu löschen; Pläne und Freischaltungen funktionieren weiter. Standard `true`, damit bestehende Installationen unverändert bleiben.
- **Rechnungen über Quitto:** Rechnungen für Benjamins Kunden schreibt Quitto; das Konto baut keine zweite Rechnungsstellung dafür, sondern zeigt die Quitto-Rechnungen verknüpfter User an (Kopie, Quitto bleibt die Quelle). Verknüpfung über die externe Referenz `konto-<User-ID>` (stabil, im Gegensatz zur E-Mail-Adresse), ein Quitto-Kunde pro User. Die eigenen Rechnungen (6b) bleiben als Option für andere Hoster; beide Schalter sind unabhängig. Kein automatisches Sperren bei überfälligen Quitto-Rechnungen.
- **Ankündigungen (Konto-Teil umgesetzt, Phase 11):** Quelle für die NarrenApps ist das Konto, Quitto verwaltet seine eigenen. Ziel: alle Dienste oder eine Auswahl. Kanäle pro Ankündigung frei wählbar (1..n aus In-App, Banner, Push, E-Mail); E-Mail und Push respektieren die Einstellung des Users. Anzeigen und Versenden übernehmen die Apps (auch Gelesen-Status und Einwilligungen), das Konto erhält nur Versandzahlen. Bilder liefert das Konto selbst aus (öffentlich erst ab Veröffentlichung), damit kein `storage:link` nötig ist.
- **Benutzer pro Dienst:** Die Apps melden ihre User mit derselben Authentifizierung wie die übrigen APIs; das Konto speichert nur ID, E-Mail, Name, `oidc_sub`, letzte Anmeldung und Erstellung und gibt nichts davon an andere Dienste weiter. Ein vollständiger Abgleich löscht nicht mehr gemeldete User (über `synced_at` und den Beginn des Abgleichs, damit Teile und gleichzeitige Einzelmeldungen nichts verlieren). Löschen des Dienstes löscht seine gemeldeten User. Die Zuordnung zu Personen hält das Konto selbst (Personenregister): eine von Hand gesetzte Zuordnung geht der berechneten vor und überlebt jeden Abgleich ohne neue Identität; meldet die App eine neue `oidc_sub` einer bekannten Person, gewinnt die Identität (auch gegen «gelöst»), weil das App-Konto dann nachweislich dieser Person gehört; nichts davon geht an die Apps.

### Offen

Keine Grundsatzfragen mehr. Details klären die Aufgabenliste und die einzelnen Phasen.
