# 0011 – Configure connectors per service, stored encrypted, run through a logged queue

- Status: accepted
- Date: 2026-11-07
- Source: `docs/KONZEPT.md` §5.5 "Umgesetzt (Phase 9)", §11 "Entschieden (2026-11-07, Phase 9)"; commits `6e95d1a`, `a4fc586`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

External services (Emby, later Vaultwarden) need accounts created, suspended and removed when an access changes; others (Nextcloud, Forgejo) only need the group.

## Decision

A connector per service (`services.connector`) instead of per type, behind `ServiceConnector` (`provision`, `suspend`, `resume`, `deprovision`, `status`); default `oidc-group` keeps existing services unchanged (group sync only, no runs). Settings live encrypted in `connector_config` in the database, editable in the panel; API keys are write-only. Triggers are the account observer (status changes) and `User::deleting` (accounts go by cascade without events); requested accounts trigger nothing. Every call is a `connector_runs` row run by `RunConnector` with growing backoff, final failures mail the admins; successful runs are pruned after 90 days, failed ones stay.

## Alternatives considered

- Settings in `.env` – rejected: they differ per service and must be maintained in the panel.
- Own connectors for Nextcloud/Forgejo – not built; suspension takes effect at the next login, immediate blocking by hand (`docs/nextcloud-forgejo.md`).

## Consequences

Connectors must be idempotent; deprovision works from an encrypted snapshot because account and user may be gone.
