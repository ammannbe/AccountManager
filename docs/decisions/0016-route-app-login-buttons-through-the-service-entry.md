# 0016 – Route the apps' login buttons through the AccountManager service entry

- Status: accepted
- Date: 2026-11-15
- Source: `docs/KONZEPT.md` §6 ("Einstieg über das Konto (2026-11-15)"); commit `c9fef10`; `app/Http/Controllers/ServiceEntryController.php`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

The OIDC clients in Pocket ID are restricted to the `access_group` (see [0002](0002-make-the-account-manager-the-source-of-truth-for-access.md)). A person with an account but no access yet landed on a Pocket ID error page after "Mit Konto anmelden".

## Decision

With `AUTH_OIDC_ENTRY_URL` (empty = as before) the apps' login buttons go to `<AccountManager>/services/<key>/open`: the AccountManager logs in if needed, claims the access like the portal for self-registration without approval, syncs the groups synchronously in the request and redirects to the app's `login_url`. Otherwise it shows "requested", "suspended" or "not freely accessible".

## Consequences

Linking an existing app account from the app's profile still goes directly to OIDC. Group sync failures in the entry are only reported, not shown.
