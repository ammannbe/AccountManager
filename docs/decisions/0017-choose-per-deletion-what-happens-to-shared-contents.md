# 0017 – Let the admin choose per deletion what happens to shared contents in the apps

- Status: accepted
- Date: 2026-12-25
- Source: `docs/KONZEPT.md` §11 "Entschieden (2026-11-01)" ("Account löschen"), §11 "Entschieden (2026-11-07, Phase 6a)" ("`user.deleted`"); commit `7be054c`, PR #2 (`620c62a`); `docs/ENTITLEMENTS-API.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

On `user.deleted` each app deletes the user and their private contents; shared contents are either handed over to another household admin/member or deleted. Originally each app decided this by its own setting.

## Decision

The deleting admin chooses per deletion in the dialog «Geteilte Inhalte in den Apps»: hand over, delete or app default (default: app default). The choice goes along as optional `shared_content` (`transfer`|`delete`); with app default, and for deletions in code, the field is omitted so apps that do not know it keep their own setting. `user.deleted` carries only the `sub` plus this field and goes to every service where the user has or had an account.

## Consequences

The panel deletes users only through `DeleteUserAction`. Removing an access is not a deletion (`entitlements.changed` with `status: none`). The same radio is reused for deleting local app users.
