# 0012 – Return an empty string as auth password for accounts without a password

- Status: accepted
- Date: 2026-11-08
- Source: commit `7c0348c`; `User::getAuthPassword()` in `app/Models/User.php`; `tests/Feature/RememberLoginTest.php`; AGENTS.md "Concepts" (Login). Reconstructed on 2026-12-31 from git history and project docs.

## Context

SSO-only accounts have `password` null. Laravel's `SessionGuard::userFromRecaller()` refuses users whose password is not a string, so these users were signed out whenever the session expired despite remember-me.

## Decision

`User::getAuthPassword()` returns `''` instead of null. The same change is made in all apps (RecipeManager, Shoppinglist, Chorelist).

## Consequences

Looks like a weakened password check but is deliberate; do not "fix" it back to null. `RememberLoginTest` covers it.
