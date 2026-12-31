# 0006 – Make the migration to SSO voluntary per user

- Status: accepted
- Date: 2026-11-02
- Source: `docs/KONZEPT.md` §7 "Migration bestehender User" ("Entscheid 2026-11-02"), §9 "Phase 5"; commit `066f44d`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

The apps (RecipeManager, Shoppinglist, Chorelist) have existing local users. Every app must also keep running without SSO and the AccountManager (KONZEPT §1).

## Decision

Nobody has to migrate. Local logins stay active; a user creates an account in the AccountManager with the same address and links the app account through "Anmelden mit …" / "Öffnen" (verified email) or "Mit … verknüpfen" in the app profile. The apps show the SSO button on top of login, registration and profile. Unlinked users keep the locally configured default rights.

## Alternatives considered

- Migrate everyone (export from the apps, merge by verified address, import with `accounts:import`, set `oidc_sub`, announce with login codes) – kept as an option for later.

## Consequences

Local and SSO users coexist for a long time; linking only by verified addresses (account takeover risk, KONZEPT §10). `accounts:import` exists for existing Pocket ID users.
