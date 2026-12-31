# 0018 – Person register: stored links beat computed ones, a newly reported identity beats a stored link

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §9 "Personenregister (2026-12-26 …)", §11 "Entschieden (2026-11-14)" ("Benutzer pro Dienst"); PR #4 (`649f544`, commits `e7c74a6`, `5888d97`), PR #10 (`1d47b92`, "Let the identity beat a stored person link of a service user"). Reconstructed on 2026-12-31 from git history and project docs.

## Context

Apps report their users (also local ones) to `service_users`. Matching to persons by `oidc_sub`, then email, is not always right, so admins need to assign rows by hand, while app syncs keep overwriting the app fields.

## Decision

The AccountManager stores the link itself (`service_users.user_id` + `link_source` auto|manual; manual without person = detached). Precedence: stored link, then `oidc_sub`, then email. App syncs never reset a stored link, except when they report a new `oidc_sub` of a row with a stored link (PR #10): then the identity wins, also over "detached", because the app account then provably belongs to that person. A replaced link is audited (system, no actor) and hinted for 30 days. Suggestions (same email/name) are hints only, never applied automatically.

## Alternatives considered

- Manual link always wins (first version in PR #4) – narrowed by PR #10 for newly reported identities.

## Consequences

The register never sends mail, verifies addresses, creates identities or accounts. Existing rows need `service-users:reconcile-links` once after the deploy. Nothing of this goes to the apps.
