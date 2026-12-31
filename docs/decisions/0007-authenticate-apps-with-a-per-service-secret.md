# 0007 – Authenticate apps with a per-service secret over HTTP Basic, the same secret signs webhooks

- Status: accepted
- Date: 2026-11-07
- Source: `docs/KONZEPT.md` §11 "Entschieden (2026-11-07, Phase 8)" ("Authentifizierung der Apps", "Webhook-Felder statt Tabelle"); commit `a045190`; `docs/HOUSEHOLDS-API.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Apps call the AccountManager API (households, entitlements, service users, announcements) and receive signed webhooks. The concept called this "client credentials".

## Decision

One secret per service (64 hex characters), stored encrypted, shown once, renewable (`Service::rotateSecret()`). Apps call the API with HTTP Basic (service key as user, secret as password, `AuthenticateService`); the same secret signs the webhooks (HMAC-SHA256 over `{timestamp}.{body}`). Stored encrypted instead of hashed because HMAC needs the plain value; compared with `hash_equals`. Webhook URL and secret are fields of `services`, no `webhooks` table.

## Alternatives considered

- An OAuth server (client credentials grant) – rejected: no new package needed and one value per app suffices.
- A separate `webhooks` table – rejected in favour of `services.webhook_url`.

## Consequences

Rotating the secret affects both API calls and webhook verification of that app at once.
