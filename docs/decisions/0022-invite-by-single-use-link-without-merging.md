# 0022 – Invite by a single-use link; create the person only after confirmation and never merge

- Status: accepted
- Date: 2026-12-26
- Source: `docs/KONZEPT.md` §9 "Einladungen (2026-12-26, Konto)"; PR #11 (`de747c0`, commits `8e204ff`, `164bbbd`, `3d65555`), PR #15 (`8b05d5d`, invitations without email); AGENTS.md "Rules" (Invitations). Reconstructed on 2026-12-31 from git history and project docs.

## Context

Admins and moderators want to bring people in without typing their address, and the chosen services should be active right after registration.

## Decision

An invitation is a link `/join/{token}` (48 characters, stored only as SHA-256, shown once); the inviter sends it themselves. The person enters names and address, confirms by mail, and only then `Registrar::confirm()` creates the person, the identity with exactly the generated or preset username and the accesses as `active` (the invitation is the approval). An address of an existing person is never merged: the mail says "you already have an account" and a logged-in person adds the services by consent. Every invalid state shows the same neutral page with 404.

## Consequences

Without an email (PR #15, when no chosen service requires one) the link is the only proof: single use under a row lock, the service password set synchronously and never stored.
