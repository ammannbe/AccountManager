# 0009 – Model the app admin as an account flag; entitlements apply only to active accounts

- Status: accepted
- Date: 2026-11-07
- Source: `docs/KONZEPT.md` §11 "Entschieden (2026-11-07, Phase 6a)" ("Admin-Recht in den Apps", "Nur mit aktivem Zugang", "Pläne schalten nur Funktionen frei", "Datenschutz"), §11 "Entschieden (2026-11-01)" ("Admin-Rechte in den Apps"); commits `94a9bf7`, `ecaded7`; `docs/ENTITLEMENTS-API.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Apps may take their admin rights and paid features from the AccountManager (`AUTH_ADMIN_SOURCE`, `ENTITLEMENTS_DRIVER`); by default both stay local in the apps.

## Decision

The app admin right is the field `service_accounts.is_admin` ("Admin im Dienst"), sent as `admin` in the entitlement snapshot and, with an `admin_group`, as a provider group. Apps use the snapshot field, not the group in the token. Subscriptions and direct grants only take effect while the account is `active`; otherwise `features` is empty and `admin` false; the status goes along. Plans unlock only features, never accesses. Apps get only `sub`, service key, status, admin flag and feature keys of their own service.

## Alternatives considered

- A reserved feature `<service>.admin` – rejected in favour of the account flag.

## Consequences

Local emergency admins of the apps always stay admin. Accesses stay with registration and admins; a bundle plan without service unlocks features of several services.
