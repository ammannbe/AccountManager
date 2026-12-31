# 0024 – Vaultwarden: access by group, account by address, never delete a vault automatically

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §5.5 ("`vaultwarden` (2026-12-27)"), §11 "Entschieden (2026-12-27, Vaultwarden)"; PR #14 (`a15d016`, commits `97c1719`, `eefec42`, `e04f72e`); `docs/vaultwarden.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Vaultwarden logs in through Pocket ID but cannot check groups, and every user needs an own master password. A deleted vault cannot be restored.

## Decision

Access is controlled by the service's `access_group`, to which the Pocket ID OIDC client is restricted. Provisioning invites the verified address or links an existing user with it (`requires_email` on). Deprovision and suspend disable the user and end the sessions (without `SSO_ONLY` the master-password login would otherwise keep working); the vault stays. Deleting is only the explicit admin action «Tresor in Vaultwarden löschen» with `allow_delete`, the typed address and an audit entry; never moderators.

## Alternatives considered

- Enable `SSO_ONLY` now – postponed until the master-password concept (recovery, emergency access) is settled.

## Consequences

Linked users are disabled only with `suspend_linked_users`; otherwise admins get a manual-step mail. The admin token and the `VW_ADMIN` cookie must never be logged or shown.
