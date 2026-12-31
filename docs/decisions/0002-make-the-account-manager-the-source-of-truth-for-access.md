# 0002 – Make the AccountManager the source of truth for access through provider groups

- Status: accepted
- Date: 2026-11-01
- Source: `docs/KONZEPT.md` §4 "Pocket ID", §5.3 "Freischaltungen", §9 "Phase 4 (MVP)"; commit `30fd956`; AGENTS.md "Rules" (managed groups). Reconstructed on 2026-12-31 from git history and project docs.

## Context

Several apps log in through the same Pocket ID. Someone has to decide per service who may log in, and self-registration must not fill Pocket ID with bot accounts.

## Decision

Self-registration in Pocket ID is off; identities are created only by the AccountManager (after a double opt-in) or by hand. Each service has an `access_group`; the OIDC client in Pocket ID is restricted to it. `SyncUserGroups` sets a user's groups to the groups of their active accounts, admin groups and feature groups, and keeps every group no service or feature manages (`Service::managedGroups()`).

## Alternatives considered

- SCIM provisioning from Pocket ID to the apps – listed as "zu prüfen" (KONZEPT §4); not adopted. Not recorded why.

## Consequences

A missing group blocks the login at the provider, which led to the service entry (see [0016](0016-route-app-login-buttons-through-the-service-entry.md)). Groups from the token only apply at login; running app sessions need webhooks to react quickly (KONZEPT §10). Groups the admin created by hand must stay untouched.
