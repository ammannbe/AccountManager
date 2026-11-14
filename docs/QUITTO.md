# Rechnungen über Quitto

Stand: 2026-11-14 · Hintergrund: `docs/KONZEPT.md`, 5.4 (Entscheid 2026-11-14). API von Quitto: `docs/api.md` im Quitto-Repo (REST API v1).

Benjamins Rechnungen entstehen in [Quitto](https://quitto.ch), nicht im Konto. Das Konto verknüpft User mit Quitto-Kunden, zeigt ihnen ihre Quitto-Rechnungen im Portal («Rechnungen», PDF über das Konto) und den Admins auf der User-Seite und in der Liste «Quitto-Rechnungen». Unabhängig von den eigenen Rechnungen (`BILLING_ENABLED`): beide lassen sich einzeln ein- und ausschalten; sind beide an, zeigt das Portal zwei Abschnitte.

## 1. Einrichtung

1. **Token in Quitto:** Profil → API → neues Token mit den Fähigkeiten `customers:read`, `customers:write` und `invoices:read` (Ablauf nach Wahl; läuft es ab, schlagen Abgleich und PDF fehl). Ohne `customers:write` funktioniert nur das Verknüpfen mit bestehenden Kunden (ohne externe Referenz zu setzen); Kunden anlegen und ändern braucht zudem ein aktives Quitto-Abo.
2. **Webhook in Quitto:** Profil → API → Webhook-URL `https://<konto-domain>/api/quitto/webhook` (HTTPS, öffentlich erreichbar). Das angezeigte Signing-Secret (`whsec_…`) wird nur einmal angezeigt.
3. **`.env` des Kontos:**

   ```dotenv
   QUITTO_ENABLED=true
   QUITTO_URL=https://app.quitto.ch
   QUITTO_TOKEN=12|quitto_…
   QUITTO_WEBHOOK_SECRET=whsec_…
   # optional, nur vor der ersten Verknüpfung ändern
   QUITTO_EXTERNAL_REF_PREFIX=konto-
   ```

   Danach `php artisan config:cache` (macht das Deploy mit `optimize`).
4. In Quitto «Testereignis senden»: Das Konto antwortet `200` (`ping`). Danach im Admin-Bereich User verknüpfen (Abschnitt 2) oder `php artisan quitto:link` (Probelauf) bzw. `quitto:link --apply`.
5. Erster Abgleich: «Quitto-Rechnungen» → «Jetzt abgleichen» oder `php artisan quitto:sync --full`.

Ohne `QUITTO_ENABLED` oder ohne Token ist alles ausgeblendet (Liste, Abschnitt auf der User-Seite, Aktionen, Portal); ohne Secret antwortet der Webhook `404`.

## 2. Verknüpfen

- `users.quitto_customer_id`: ein Quitto-Kunde gehört zu höchstens einem User (eindeutig).
- **Externe Referenz:** `external_ref` des Quitto-Kunden = `QUITTO_EXTERNAL_REF_PREFIX` + User-ID im Konto, z. B. `konto-42`. Die ID ist stabil und eindeutig; die E-Mail-Adresse kann sich ändern, `oidc_sub` fehlt bei manchen Usern, und `users` hat keine UUID.
- **Admin-Bereich, User-Seite → «Mit Quitto verknüpfen»:** sucht zuerst den Kunden mit der externen Referenz, sonst Kunden mit der E-Mail-Adresse des Users. Zur Wahl: ein gefundener Kunde (bereits mit einem anderen User verknüpfte sind gesperrt), «Neuen Kunden in Quitto anlegen» (Kontakt- und Adressname, E-Mail, Strasse, PLZ, Ort aus der Rechnungsadresse bzw. dem Namen, externe Referenz; Quitto hat kein Land) oder eine Kunden-ID von Hand. Hat ein bestehender Kunde noch keine externe Referenz, setzt das Konto sie (scheitert das, z. B. ohne `customers:write`, bleibt es bei einer Warnung). Danach lädt das Konto die Rechnungen des Kunden.
- **«Verknüpfung mit Quitto lösen»:** entfernt die Verknüpfung und die lokalen Kopien; in Quitto ändert sich nichts.
- **«Quitto-Rechnungen laden»:** lädt alle Rechnungen des verknüpften Kunden neu.
- **`php artisan quitto:link`:** Probelauf für alle nicht verknüpften User (externe Referenz, sonst E-Mail); `--apply` verknüpft eindeutige Treffer, mehrdeutige meldet es zum Verknüpfen von Hand.
- Spätere Änderungen von Name, E-Mail oder Adresse im Konto gehen nicht automatisch an Quitto.

## 3. Rechnungen im Konto

- Tabelle `quitto_invoices`: lokale Kopie pro Rechnung verknüpfter Kunden (`quitto_id`, User, Kunde, Nummer, Titel, Währung, Betrag in Rappen, Status `created|sent|paid`, versendet, fällig, bezahlt, gemahnt, `remote_updated_at`, `payload` nur mit MWST-Satz/-Betrag und QR-Referenz). Positionen und Kundendaten werden nicht gespeichert. Quitto bleibt die Quelle; ältere Daten überschreiben nie neuere (`updated_at`).
- **Status im Konto:** Entwurf (`created`, nur im Admin-Bereich), offen (`sent`), **überfällig** (`sent`, Fälligkeitstag vorbei, nicht bezahlt), bezahlt (`paid`).
- **Portal «Rechnungen»:** sichtbar mit eigenen Rechnungen (wie bisher) oder mit Quitto und Verknüpfung, auch bei `BILLING_ENABLED=false`. Quitto-Rechnungen: Nummer, Titel, Betrag, Status, Daten, PDF. Entwürfe erscheinen nicht.
- **PDF:** `GET /invoices/quitto/{id}/pdf` holt das PDF mit dem Token bei Quitto und streamt es durch; Browser sehen weder Token noch Quitto-URL. `404` für Rechnungen anderer User, Entwürfe, nach einem Wechsel des Kunden und ohne Quitto; ist Quitto nicht erreichbar, zurück zur Liste mit Meldung.
- **Admin-Bereich:** User-Seite «Quitto-Rechnungen» (Kunde, offener Betrag pro Währung, Badge mit der Anzahl überfälliger, PDF); Liste «Quitto-Rechnungen» (Navigation mit Badge der überfälligen) startet gefiltert auf offene inkl. überfällige, weitere Filter überfällig, bezahlt, Entwurf; «Zugang oder Abo sperren» führt zur User-Seite. **Gesperrt wird nur von Hand** (KONZEPT 5.4). Ein Link zur Rechnung in der Quitto-Oberfläche fehlt, weil die API-Doku kein URL-Muster nennt.

## 4. Abgleich

- **Webhook** `POST /api/quitto/webhook` (ohne CSRF wie alle API-Routen, `throttle:120,1`): Signatur `X-Quitto-Signature: sha256=<HMAC-SHA256 über "{X-Quitto-Timestamp}.{roher Body}">` mit `QUITTO_WEBHOOK_SECRET`, Vergleich mit `hash_equals`, Zeitstempel höchstens 5 Minuten alt oder in der Zukunft (Quitto setzt ihn bei jedem Versuch neu), sonst `400`. Idempotent über `X-Quitto-Delivery` (Tabelle `quitto_webhook_deliveries`, zusammen mit der Änderung gespeichert, 30 Tage, `quitto:prune`): Wiederholungen antworten `200` mit `duplicate`. `invoice.sent|paid|updated` speichern die Rechnung aus `data`; unbekannte Kunden und Ereignisse `202` (`ignored`); `ping` `200`.
- **`php artisan quitto:sync`** (stündlich): Änderungen seit dem letzten Lauf (`updated_since`, 10 Minuten Überlappung, Zeitpunkt im Cache; ohne Cache ab einen Tag vor der neuesten Kopie, ohne Kopien vollständig).
- **`php artisan quitto:sync --full`** (täglich 03:30, auch «Jetzt abgleichen»): alle Rechnungen jedes verknüpften Kunden, entfernt Kopien, die Quitto nicht mehr hat oder deren Kunde nicht mehr verknüpft ist. Quitto erlaubt 60 Anfragen pro Minute; der Client wartet bei `429` (`Retry-After`, höchstens 10 s) und wiederholt lesende Anfragen bei Verbindungsfehlern und `5xx` (3 Versuche), schreibende nie.

## 5. Ungetestet gegen eine echte Quitto-Instanz

Alles ist nur mit `Http::fake()` nach `docs/api.md` (Quitto `c6138d6`) getestet. Beim ersten Einrichten prüfen:

- Signatur und Zeitstempel mit einem echten `ping` und einer echten Rechnung (versenden, bezahlt markieren, zurücksetzen).
- `updated_since` mit Zeitzone (das Konto sendet UTC mit `Z`), Paginierung über mehr als 100 Rechnungen.
- Kunde anlegen (Pflichtfelder, `zip` höchstens 10 Zeichen) und `PATCH external_ref` bei bestehenden Kunden.
- PDF-Download (Grösse, Dauer) über das Konto.
