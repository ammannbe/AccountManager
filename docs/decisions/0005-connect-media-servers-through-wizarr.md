# 0005 – Connect media servers (Emby) through Wizarr

- Status: superseded by [0023](0023-manage-emby-directly-instead-of-through-wizarr.md)
- Date: 2026-11-01
- Source: `docs/KONZEPT.md` §5.5 "Externe Dienste", §11 "Entschieden (2026-11-01)" ("Bestehende Tools"), §11 "Entschieden (2026-11-07, Phase 9)" ("Wizarr"); commits `6e95d1a`, `a006188`, PR #1 (`cd7ab58`). Reconstructed on 2026-12-31 from git history and project docs.

## Context

Emby (and possibly Jellyfin/Plex) accounts had to be created and suspended for users with access, without building a media-server integration.

## Decision

Use Wizarr: it creates users on the media server through invitation links and has a REST API. The `wizarr` connector created single-use invitations (`unlimited: false`), detected redemptions with a scheduled check (Wizarr has no webhooks to the AccountManager), let admins enter a Wizarr user id by hand, and suspended by disabling. PR #1 (2026-12-24) added: never delete Wizarr users the connector did not create, disable linked users only with `suspend_linked_users`.

## Alternatives considered

- Own Emby integration – not chosen at first; later adopted in [0023](0023-manage-emby-directly-instead-of-through-wizarr.md).

## Consequences

Replaced on 2026-12-26/27: redemptions could not be matched and Wizarr deleted users when disabling failed. Existing accesses were taken over by `connectors:adopt-wizarr`.
