# 0020 – Add moderators in three cumulative levels with one central permission layer

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §9 "Moderatoren (2026-12-26, Konto)" and the ability matrix there; PR #6 (`c4c2964`, commits `6fbb6e0`, `7e3d9df`, `66aa704`); `app/Auth/Permissions.php`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Trusted helpers should invite and manage persons without becoming admins with access to services, plans, invoices and connectors.

## Decision

`users.moderator_level` 1 «Einladen», 2 «Verwalten», 3 «Löschen», cumulative; a user is either admin or moderator (admin wins). All abilities live in `App\Auth\Permissions` (gates and policies); each moderator action is checked in the UI and on the server and written to the audit log. Moderators never change roles, never touch admins, themselves or the same or a higher level, and grant access only for services with `moderators_may_grant`. Everything outside the person area is admin-only (`AdminOnly`); `ModeratorPermissionsTest` fails for an unclassified resource. The last admin is never removed.

## Consequences

The apps learn nothing about moderators (no entitlements or webhooks change). Roles change only through admins; the model refuses role changes by non-admins, also for crafted requests.
