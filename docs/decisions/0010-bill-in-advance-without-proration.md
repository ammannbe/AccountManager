# 0010 – Bill in advance per period without proration; suspended subscriptions keep being billed

- Status: accepted
- Date: 2026-11-07
- Source: `docs/KONZEPT.md` §11 "Entschieden (2026-11-07, Phase 6b)" ("Perioden", "Eine Rechnung pro User und Währung", "Snapshots"), §5.4 ("10 Jahre (OR)"); commit `e3ccde6`; `app/Billing/BillingPeriod.php`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

The billing run needs a rule for periods, partial months, suspended subscriptions and invoice numbers.

## Decision

Periods are billed in advance from the subscription start (anchor = start day, month end without overflow via `addMonthsNoOverflow`), no prorated amounts; the last period starting before `ends_at` is billed in full. Suspended subscriptions keep being billed (the suspension affects the features); whoever should not pay any more is ended. One invoice per user and currency per run, number `<prefix><year>-0001` sequential per year, reference from year and sequence (unique, for a later camt.054 match). Recipient, creditor and lines are stored as snapshots; invoices are never deleted, only cancelled.

## Consequences

Looks wrong but is deliberate: a suspended subscription still produces invoices until an admin ends it. Invoices must be kept 10 years (OR), also after the user is deleted (`user_id` is nulled). A lost PDF renders the same again from the snapshots.
