# 0008 – Send full versioned snapshots instead of deltas (households and entitlements)

- Status: accepted
- Date: 2026-11-07
- Source: `docs/KONZEPT.md` §5.6 "Webhooks allgemein", §11 "Entschieden (2026-11-07, Phase 8)" ("Empfänger und Sichtbarkeit", "Reihenfolge"), §11 "Entschieden (2026-11-07, Phase 6a)" ("Snapshot pro User und Dienst mit Version"); commits `a045190`, `94a9bf7`, `99d200b`; `docs/HOUSEHOLDS-API.md`, `docs/ENTITLEMENTS-API.md`. Reconstructed on 2026-12-31 from git history and project docs.

## Context

Webhooks are delivered by a queue with retries, so they can arrive late, twice or out of order.

## Decision

Every household event carries the full household snapshot with a `version` per household; apps set their state to it and ignore smaller or equal versions; unknown households are confirmed through the API (`404` = deleted). Entitlements work the same per user and service: full snapshot, the version only grows on a real change (hash in `entitlement_states`) and continues after a deleted account; the API recomputes before answering. Each household change locks the household row first.

## Alternatives considered

- Deltas – rejected ("vollständiger Stand statt Delta"); further reasons not recorded.

## Consequences

Household snapshots contain all members (only `sub` and role) even when sent to a service where only some members have an account, so every service sees the same state per version. Members without identity are not in the snapshot.
