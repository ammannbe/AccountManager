# 0026 – Keep the transparency of PNG/WebP avatars

- Status: accepted
- Date: 2027-01-01
- Source: PR #21 (branch `fix/avatar-transparency`); requested by Benjamin, 2027-01-01.

## Context

0025 stored every avatar as a re-encoded square JPEG, so transparent areas of PNG/WebP uploads
became white. Benjamin wants profile pictures with a transparent background to stay transparent.

## Decision

Narrows 0025: a PNG or WebP with any non-opaque pixel after the crop is stored and distributed as a
re-encoded PNG with its alpha channel (GD, compression 9); everything else stays JPEG 85. The type of
a stored avatar is told by its bytes (`AvatarImage::mimeType()`), the file gets `.png` or `.jpg`; no
column and no migration. All other rules of 0025 stay (checked by content, pixel limit before
decoding, only decoded pixels written, private disk).

## Alternatives considered

- Store every avatar as PNG – rejected: opaque photos would be several times larger than the JPEG.
- WebP with alpha – not chosen: Pocket ID accepts PNG or JPEG for profile pictures.

## Consequences

Pocket ID and Emby get `image/png` for transparent avatars; how their UIs render them was not tested
against the real services. Existing JPEG avatars stay as they are.
