# 0023 – Manage Emby directly through its API instead of through Wizarr

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §5.5 ("`emby` (2026-12-27, ersetzt Wizarr)"), §11 "Entschieden (2026-12-27, Emby direkt)"; PR #12 (`ee9fb2b`, "Manage Emby directly instead of through Wizarr"; commits `6cb7e25`, `ba30332`, `2e9e9c8`), PR #16 (`64dc343`); `docs/emby.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Supersedes [0005](0005-connect-media-servers-through-wizarr.md): the detour through invitation links produced redemptions that could not be matched, and Wizarr deleted users when disabling failed.

## Decision

The `emby` connector talks to Emby with an API key. The Emby user is named like the person's username (none → no Emby account, nothing invented); an existing Emby user with that name is never taken over silently. Settings come from a disabled template user in Emby (live or snapshot), never its admin right. The password is set only by the person in the portal (fresh login) or handed over once by staff; it is never mailed or stored. Suspend = `IsDisabled` and never deletes; only users the connector created (`origin = created`) are deleted on deprovision. Explicit deletion of other users only by an admin with «Emby-User löschen» (PR #16), never the template user or Emby administrators.

## Consequences

Existing Wizarr accesses are adopted as linked users (`connectors:adopt-wizarr`). Some Emby API assumptions are still unverified against the real server (`docs/emby.md`).
