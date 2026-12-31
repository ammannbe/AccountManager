# 0003 – Build invoicing in-house with Swiss QR-bill, dompdf and settings from .env

- Status: accepted
- Date: 2026-11-01
- Source: `docs/KONZEPT.md` §11 "Entschieden (2026-11-01)" ("Bestehende Tools"), §11 "Entschieden (2026-11-07, Phase 6b)" ("Pakete", "Einstellungen aus `.env`"); commit `e3ccde6`; `config/billing.php`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Paid features (e.g. AI in the Shoppinglist) need invoices with a Swiss QR-bill. The project must stay generic for other hosters.

## Decision

Build-vs-buy was decided on 2026-11-01: invoicing is built into the AccountManager. Packages (2026-11-07): `sprain/swiss-qr-bill` for the QR data (validation, references, QR code) and `dompdf/dompdf` for the PDF; the payment part is drawn as HTML in `invoices/payment-part.blade.php` (dimensions from the style guide), so no further PDF package is needed. Creditor and billing settings come from `BILLING_*` in `.env` (`config/billing.php`) instead of a `settings` table.

## Alternatives considered

- Invoice Ninja instead of own invoicing – checked 2026-11-01 and not used. Not recorded why.
- A `settings` table – rejected to keep configuration like the rest of the app (generic for other hosters).

## Consequences

No IBAN (`BILLING_CREDITOR_IBAN`) means no billing run; an unfitting combination (e.g. QRR without QR-IBAN) stops the run with a message. Not yet: camt.054 import, VAT rates (`tax_rates`), predefined suspension reasons. For own customers invoices later moved to Quitto (see [0014](0014-show-quitto-invoices-as-a-linked-copy.md)).
