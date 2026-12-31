# 0013 – Make invoicing switchable with BILLING_ENABLED, default on

- Status: accepted
- Date: 2026-11-14
- Source: `docs/KONZEPT.md` §5.4 ("Schalter `BILLING_ENABLED`"), §11 "Entschieden (2026-11-14)" ("Rechnungen abschaltbar"); commit `c6e2adf`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Not every installation wants the built-in invoices (for own customers they come from Quitto), but plans and entitlements are still needed.

## Decision

`BILLING_ENABLED=false` hides everything invoice related (panel, portal tab, billing address, price fields) independent of the IBAN; invoice routes answer 404, also for users with existing invoices; the billing run, overdue mails and reminders do nothing. Plans, subscriptions, features and entitlements keep working; prices and invoices stay in the database. Default `true` so existing installations stay unchanged.

## Consequences

The switch is independent of `QUITTO_ENABLED`; the portal invoices tab can show Quitto invoices with built-in billing off.
