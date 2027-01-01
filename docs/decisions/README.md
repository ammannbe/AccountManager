# Decision log

One file per decision: `NNNN-short-kebab-title.md` (4 digits, never reused, never renumbered).
AGENTS.md says **what applies**; this folder says **why** and what was rejected.

## When to write one

- A non-obvious choice between real alternatives (architecture, library, data model, process, security trade-off).
- Something a future reader would "fix" because it looks wrong, but is deliberate.
- Reversing or narrowing an earlier decision (new file; mark the old one `superseded by NNNN`).

Not for: gotchas without a choice, how-to steps (→ AGENTS.md / docs), task status.

## Rules

- Append-only: never rewrite history. Change `Status` and add a short note instead.
- Keep it short (about 10–30 lines). Facts only; write "Not recorded." instead of guessing a rationale.
- Sources must be reachable from the repo for every colleague: commits, PR/issue numbers, files in this repo. Never cite local files, personal notes or paths outside the repo. If a decision was made in conversation, name who and when (e.g. "Decided by Benjamin, 2026-12-30"). Reconstructed entries say so under `Source`.
- AGENTS.md keeps the one-line rule and links the decision (`see decisions/NNNN`).
- Before changing deliberate behaviour: read the index below, open the matching file.

## Template

See `0000-template.md`.

## Index

| ID | Title | Status | Date |
|----|-------|--------|------|
| 0001 | [Use Pocket ID behind a swappable IdentityProvider interface](0001-use-pocket-id-behind-an-identity-provider-interface.md) | accepted | 2026-11-01 |
| 0002 | [Make the AccountManager the source of truth for access through provider groups](0002-make-the-account-manager-the-source-of-truth-for-access.md) | accepted | 2026-11-01 |
| 0003 | [Build invoicing in-house with Swiss QR-bill, dompdf and settings from .env](0003-build-invoicing-in-house-with-swiss-qr-bill.md) | accepted | 2026-11-01 |
| 0004 | [Never suspend automatically; suspending and lifting always mail the user](0004-never-suspend-automatically.md) | accepted | 2026-11-01 |
| 0005 | [Connect media servers (Emby) through Wizarr](0005-connect-media-servers-through-wizarr.md) | superseded by 0023 | 2026-11-01 |
| 0006 | [Make the migration to SSO voluntary per user](0006-make-the-migration-to-sso-voluntary-per-user.md) | accepted | 2026-11-02 |
| 0007 | [Authenticate apps with a per-service secret over HTTP Basic, the same secret signs webhooks](0007-authenticate-apps-with-a-per-service-secret.md) | accepted | 2026-11-07 |
| 0008 | [Send full versioned snapshots instead of deltas (households and entitlements)](0008-send-full-versioned-snapshots-instead-of-deltas.md) | accepted | 2026-11-07 |
| 0009 | [Model the app admin as an account flag; entitlements apply only to active accounts](0009-model-the-app-admin-as-an-account-flag.md) | accepted | 2026-11-07 |
| 0010 | [Bill in advance per period without proration; suspended subscriptions keep being billed](0010-bill-in-advance-without-proration.md) | accepted | 2026-11-07 |
| 0011 | [Configure connectors per service, stored encrypted, run through a logged queue](0011-configure-connectors-per-service.md) | accepted | 2026-11-07 |
| 0012 | [Return an empty string as auth password for accounts without a password](0012-return-an-empty-password-for-accounts-without-password.md) | accepted | 2026-11-08 |
| 0013 | [Make invoicing switchable with BILLING_ENABLED, default on](0013-make-invoicing-switchable-default-on.md) | accepted | 2026-11-14 |
| 0014 | [Show Quitto invoices as a local copy, linked by external reference](0014-show-quitto-invoices-as-a-linked-copy.md) | accepted | 2026-11-14 |
| 0015 | [Let the apps display and send announcements; the AccountManager only provides them](0015-let-the-apps-display-and-send-announcements.md) | accepted | 2026-11-14 |
| 0016 | [Route the apps' login buttons through the AccountManager service entry](0016-route-app-login-buttons-through-the-service-entry.md) | accepted | 2026-11-15 |
| 0017 | [Let the admin choose per deletion what happens to shared contents in the apps](0017-choose-per-deletion-what-happens-to-shared-contents.md) | accepted | 2026-12-25 |
| 0018 | [Person register: stored links beat computed ones, a newly reported identity beats a stored link](0018-keep-stored-person-links-but-let-a-new-identity-win.md) | accepted | 2026-12-26 |
| 0019 | [Persons without an email address are only listed; admins always need one](0019-list-persons-without-email-only.md) | accepted | 2026-12-26 |
| 0020 | [Add moderators in three cumulative levels with one central permission layer](0020-add-moderators-in-three-cumulative-levels.md) | accepted | 2026-12-26 |
| 0021 | [Generate usernames as first.last without numeric suffix; apps never key on them](0021-generate-usernames-first-last-without-suffix.md) | accepted | 2026-12-26 |
| 0022 | [Invite by a single-use link; create the person only after confirmation and never merge](0022-invite-by-single-use-link-without-merging.md) | accepted | 2026-12-26 |
| 0023 | [Manage Emby directly through its API instead of through Wizarr](0023-manage-emby-directly-instead-of-through-wizarr.md) | accepted | 2026-12-26 |
| 0024 | [Vaultwarden: access by group, account by address, never delete a vault automatically](0024-never-delete-vaultwarden-vaults-automatically.md) | accepted | 2026-12-26 |
| 0025 | [Distribute re-encoded avatars from the AccountManager, without a consent step](0025-distribute-avatars-from-the-account-manager.md) | accepted (narrowed by 0026) | 2026-12-27 |
| 0026 | [Keep the transparency of PNG/WebP avatars](0026-keep-the-transparency-of-png-webp-avatars.md) | accepted | 2027-01-01 |
| 0027 | [No background behind transparent avatars](0027-no-background-behind-transparent-avatars.md) | accepted | 2027-01-01 |
