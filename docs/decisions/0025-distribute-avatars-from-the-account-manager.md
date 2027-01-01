# 0025 – Distribute re-encoded avatars from the AccountManager, without a consent step

- Status: accepted (narrowed by 0026: transparent PNG/WebP avatars are stored as PNG)
- Date: 2026-12-27
- Source: `docs/KONZEPT.md` §5.8 "Avatare", §11 "Entschieden (2026-12-28, Avatare)"; PR #17 (`9ccdc8d`, commits `21636c7`, `df6eaec`, `3ecf345`), PR #18 (`5646d85`, commit `8eab9fe` "Distribute avatars without a consent step"); `docs/avatars.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Persons should have one profile picture that appears in Pocket ID (the `picture` claim for OIDC apps) and in Emby.

## Decision

The picture originates in the AccountManager and goes to Pocket ID and every Emby user of the person, never the other way round automatically; taking over Emby pictures is an explicit admin action. Only a re-encoded square JPEG is stored (no original, no metadata such as GPS, type from the content, pixel limit checked before decoding), on the private disk, served only to the person and staff. Pocket ID publishes it under a public URL with the user id; uploading covers that. Uploading (by the person or staff) confirms distribution to all services: the first version's consent tick and «Einwilligung bestätigen» were removed in PR #18.

## Alternatives considered

- A separate consent step before distribution – built in PR #17 and removed in PR #18; reason not recorded beyond "uploading confirms".

## Consequences

`avatar_consent_at` only records when the picture was released; old `avatar.consent_confirmed` audit entries still render. An avatar step must never fail a provisioning.
