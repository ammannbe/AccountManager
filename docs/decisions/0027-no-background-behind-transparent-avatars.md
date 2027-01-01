# 0027 – No background behind transparent avatars

- Status: accepted
- Date: 2027-01-01
- Source: PR "Show transparent avatars without a background"; requested by Benjamin, 2027-01-01 (screenshot of the person page in dark mode).

## Context

0026 keeps the alpha channel of PNG/WebP avatars. The admin person heading, the users list and the
portal header still put a light grey circle (`#e7e5e4` / `bg-stone-200`) behind the picture, so a
transparent margin showed up as a light ring, most visibly in dark mode.

## Decision

Real avatar images are shown without any background colour. The initials placeholder
(`Avatars::placeholder()`, a data-URI SVG) and the portal's initials span keep their own neutral fill.

## Alternatives considered

- Keep the neutral circle as a loading placeholder – rejected: it stays visible behind the transparent margin after loading.

## Consequences

A transparent avatar takes on the colour of the page behind it (light or dark).
