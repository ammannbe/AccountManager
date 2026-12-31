# 0014 – Show Quitto invoices as a local copy, linked by external reference

- Status: accepted
- Date: 2026-11-14
- Source: `docs/KONZEPT.md` §5.4 ("Rechnungen über Quitto"), §11 "Entschieden (2026-11-14)" ("Rechnungen über Quitto"); commit `e6e7459`; `docs/QUITTO.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Invoices for Benjamin's customers are written in Quitto (own invoicing app). Users should still see them in the portal.

## Decision

The AccountManager builds no second invoicing for them; it links users to Quitto customers (`users.quitto_customer_id`, one customer per user) via the external reference `konto-<user id>`, keeps a local copy (`quitto_invoices`, Quitto stays the source; HMAC-signed webhooks plus hourly and daily sync) and shows it in the portal and to admins. PDFs are streamed through the AccountManager so the token stays on the server. No automatic suspension for overdue Quitto invoices.

## Alternatives considered

- Link by email address – rejected as primary key because the external reference is stable, unlike the address (email is only a fallback for finding candidates).

## Consequences

The built-in invoices (see [0003](0003-build-invoicing-in-house-with-swiss-qr-bill.md)) remain an option for other hosters; both switches are independent. Persons without an address match only by `external_ref`.
