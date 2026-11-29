---
kind: code
depends_on: []
---

# Proposal: form-journey-for-a-bound-form

## Why

Decided 29 Nov 2026 (FINISH-ORDER.md DECISIONS, portaliq `intake-conditional-questions-and-drafts` T06-T08, REQ-ICQ-005): a portal form's "save and continue later" runs through OpenRegister's `JourneyRunService`, so there is one resume-token implementation fleet-wide. Every run call takes a journey id, and a portal form binding names a registration form, not a journey. The binding gains a `journeyRef`, and buildiq authors that journey per bound form. This change is the buildiq half; portaliq's binding field and draft routes follow.

## What changes

- buildiq authors a one-step journey from a registration form: its fields, one write onto the form's destination (register and schema) with the form's type value and presets as fixed values, and the access level that follows from the form's sign-in settings (`anonymous` for a public form, `minTrust` for a form with a sign-in level, `authenticated` otherwise). The journey is published exactly when the form is.
- The caller may name a destination of its own (register, schema, field renames, extra fixed values), so a binding that writes somewhere other than the form's own target gets a journey that writes where the binding does.
- Authoring is idempotent: one journey per form and destination. Authoring again updates the same journey, so a changed form is re-authored in place and the `journeyRef` a binding stores stays valid.
- The journey's write is judged by the same destination check as the Journey Designer's, and a journey with a refused write is not stored.
- A new admin-only route `POST /api/registration-forms/{id}/journey` returns `{ journeyRef, journey }`.
- The `journey` schema gains `status`, `access`, `minTrust`, `sourceForm` and `sourceKey`.

## Out of scope

- The `journeyRef` property on portaliq's `portalFormBinding`, and the draft routes and buttons there (portaliq T06-T08).
- Multi-step journeys: those stay with the Journey Designer.
- OpenRegister refuses every `minTrust` journey with 403 today (`JourneyRunService::resolve()`); a form with a sign-in level gets a journey that says so, and runs once OpenRegister accepts a trust level.
