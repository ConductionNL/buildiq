# Links to Buildiq objects and pages show reference cards

## Why

A colleague who shares a built app in Talk, Text, Deck or Mail should see what the link is before opening it. OpenRegister resolves declared app routes to cards (`app-route-references` in the openregister repository), so Buildiq only has to declare what it offers.

## What changes

- `src/manifest.json` declares `references.picker` for `built-app` and keeps the template store, the roadmap, the flow pages and the builder host out of page cards with `references.excludePages`.
- The Application schema carries `x-openregister-card` (title property `name`, three summary properties) in `lib/Settings/register.d/89-reference-cards.json`, with a minor version bump.
- The existing `deepLinks` entry for built apps already gives the object link; no new deep link is needed.

Buildiq adds no reference provider class: adoption is declaration only.

## Not in this change

The Newman calls (reader and outsider) and the Playwright test that pastes a link in Text need a running stack and follow in the next slice of ConductionNL/buildiq#2977.
