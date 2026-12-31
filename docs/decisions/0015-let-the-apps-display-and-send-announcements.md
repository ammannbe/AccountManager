# 0015 – Let the apps display and send announcements; the AccountManager only provides them

- Status: accepted
- Date: 2026-11-14
- Source: `docs/KONZEPT.md` §9 "Phase 11 (Ankündigungen)", §11 "Entschieden (2026-11-14)" ("Ankündigungen"); commits `793e779`, `8aa91b6`, `45fe296`; `docs/ANNOUNCEMENTS-API.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

New features, maintenance and notices should reach the users of all or selected apps over selectable channels (in-app, banner, push, email).

## Decision

The AccountManager is the source for the NarrenApps (Quitto manages its own). It stores announcements, offers `GET /api/announcements?since=` and the webhook `announcements.changed`, and only receives delivery counts. Showing and sending, read state, consent and unsubscribe stay in the apps, so it also works for users without an account. The change time is the later of `updated_at` and `publish_at` so scheduled ones are not missed. Images are served by the AccountManager itself (public only once published), so no `storage:link` is needed.

## Consequences

Email and push respect each app's user setting. Removals are tracked in `announcement_removals` for the `deleted` list.
