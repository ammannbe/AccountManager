# 0001 – Use Pocket ID behind a swappable IdentityProvider interface

- Status: accepted
- Date: 2026-11-01
- Source: `docs/KONZEPT.md` §2 "Nicht-Ziele", §5 (intro), §11 "Entschieden (2026-11-01)" ("Passkeys", "Identitätsanbieter im AccountManager", "Bestehende Tools"); commit `30fd956`; `config/identity.php`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Unlike the apps, the AccountManager needs an identity provider with an admin API (create users, set groups, send login codes). The project must also run for other hosters with other providers.

## Decision

No self-built login service: Pocket ID (passkeys, email login code as fallback) is the identity provider. The AccountManager talks to it only through `App\Identity\IdentityProvider`, bound by `IDENTITY_DRIVER`; only `pocket-id` is implemented. Without a fitting driver (`manual`) it runs in a reduced mode: OIDC login works, accesses and groups are maintained by hand in the provider (admins get `ManualSetupNeeded`), subscriptions, invoices and households keep working.

## Alternatives considered

- Authentik instead of Pocket ID – checked 2026-11-01 and not used; reason not recorded beyond "Pocket ID ist gesetzt".
- More drivers (e.g. Authentik) – only on concrete demand.

## Consequences

Passkeys are bound to the Pocket ID domain (`login.<domain>`), which must not change later. A Pocket ID outage blocks every SSO login; each app keeps a local emergency admin (KONZEPT §10).
