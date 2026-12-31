# 0021 – Generate usernames as first.last without numeric suffix; apps never key on them

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §9 "Benutzernamen (2026-12-26, Konto)"; PR #7 (`a03d075`, commit `5f2d349`); `app/Accounts/UsernameGenerator.php`, `app/Rules/UsernameRules.php`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Services such as Emby and Forgejo need a readable user name; Pocket ID otherwise derives one from the address.

## Decision

Every new person needs first and last name; `users.username` is `vorname.nachname` (lower case, ASCII transliteration, first token of the first name, last-name tokens joined with `-`, 3–50 characters, reserved names in `config/identity.php`). A taken name gets no number: the AccountManager reports "taken" and an admin sets one by hand. Only admins set or change usernames. The username goes to Pocket ID as `username`, but apps never link by it (they use `sub` or a verified address) and it never appears in entitlements, webhooks or API responses.

## Alternatives considered

- Numeric suffix on collision – rejected. Reason not recorded.

## Consequences

Existing persons are not forced (`accounts:backfill-usernames` is a dry run by default and never touches the provider). Persons without a username get no Emby account (see [0023](0023-manage-emby-directly-instead-of-through-wizarr.md)).
