# 0019 – Persons without an email address are only listed; admins always need one

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §9 "Personen ohne E-Mail (2026-12-26 …)"; PR #5 (`062ffe4`, commits `f8941a2`, `642bd1c`, `f1df4b1`). Reconstructed on 2026-12-31 from git history and project docs.

## Context

Some persons (e.g. imported app users, Emby-only users) have no email address but should still be managed.

## Decision

`users.email` is nullable. Such persons are only listed: no login, no identity, no apps, no mail (the mail channel is cancelled; invoices are created but not sent). Imported users without address become one person each and are never merged by email. Services have `requires_email` (default on, also for existing services): without a verified address or identity there is no access to them. An address is added later only through a confirmation link («E-Mail hinzufügen»), which then creates or links the identity; an address or identity of another person is never merged. Admins always need an address (emergency login).

## Consequences

Code must never assume an address (`hasEmail()`, guarded string handling). The apps still always report an address; `service_users.email` is nullable only for connectors such as Emby.
