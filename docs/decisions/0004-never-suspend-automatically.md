# 0004 – Never suspend automatically; suspending and lifting always mail the user

- Status: accepted
- Date: 2026-11-01
- Source: `docs/KONZEPT.md` §5.4 "Zahlungsverzug (von Hand)", §11 "Entschieden (2026-11-01)" ("Zahlungsverzug"), §11 "Entschieden (2026-11-07, Phase 6b)" ("Verzug"), §11 "Entschieden (2026-11-14)" (Quitto); AGENTS.md "Rules". Reconstructed on 2026-12-31 from git history and project docs.

## Context

Overdue invoices (own and Quitto) could block accesses or features automatically.

## Decision

Nothing is suspended automatically. An overdue invoice becomes `overdue`, the admins get one notification per run and the user exactly one reminder; the admin decides whether to send a reminder, suspend or do nothing. Suspending and lifting need a reason (free text for now) and mail the user (`App\Accounts\Suspensions`). The same holds for overdue Quitto invoices.

## Alternatives considered

- Automatic suspension after the due date – rejected 2026-11-01. Reason not recorded.

## Consequences

Admins must act by hand; the panel links from the invoice to the user's suspend actions. Persons without an email address get no mail (the panel says so). Predefined, translated suspension reasons (`suspension_reasons`) are still open.
