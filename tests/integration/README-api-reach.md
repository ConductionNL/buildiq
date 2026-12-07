# buildiq-api-read and buildiq-api-write-guards

Together they call all 110 API routes in `appinfo/routes.php` (measured
7 Dec 2026; the `/api/v1/...` aliases answer the same routes). `00 setup`
creates the non-admin user `newman-reach-user` and an app password per user
(app passwords keep every request under the ADR-124 budget); `99 teardown`
revokes them. Nothing depends on demo data beyond `tests/e2e/ci-seed.sh`.

`buildiq-api-read`, every GET route: the admin call (status and body shape;
a made-up id or slug asserts the error path), a non-admin call (403 on the
admin-only routes) and an anonymous call (401/403 unless the route is public).

`buildiq-api-write-guards`, every POST, PUT and DELETE route: an anonymous
call with an empty JSON body, a non-admin call with an empty body and, where
the route takes an id or slug, the admin call with a made-up one. The only
admin writes that succeed are `PUT` then `DELETE /api/app-overrides/{appId}`
(an override is upserted for any well-formed app id and cleared again).

Every answer was recorded twice on a clean Nextcloud 34 + PostgreSQL 16 with
OpenRegister main and asserted as seen. Environment-dependent answers:
`/api/copilot/*` answers 503 `no_provider` without an AI provider, and
`/api/shop/github/*` asks api.github.com live (offline it still answers 200
with a failed `outcome`, so only `outcome` is asserted).

Left: success paths with seeded applications, versions, rules and automations.

# buildiq-api-flows (seeded success paths)

`buildiq-api-flows` creates its own three-version app (`newman-flows-<run>`, the
wizard's dev-staging-prod preset) and walks what the reach collections only
refuse: branch, diff, merge preview (and the production / no-common-base
refusals), release, history, connections; insights and health samples (posted
counts read back as totals); a record test that passes, is changed, then fails
and holds back a release; an automation through create, compile, enable,
dry-run, disable, rename and delete; a manual automation run on a record seeded
through OpenRegister; publish, unpublish and delete of the app; a
decision-table rule set (OpenRegister-seeded) authored, evaluated both ways,
tested with a passing and a failing case and exported; a per-user override on a
hybrid app (refused until `allowUserOverrides`, owner-scoped, listed to the
admin without its body, cleared); a page layout saved, listed, renamed in
place, with the re-cut refusals. Every write is
read back, and the non-admin and anonymous refusals are asserted on the real
objects. Measured 7 Dec 2026: buildiq API routes with a 2xx call outside the
reach collections 15 -> 54 of 92 (43 after part 1, buildiq#2288; 52 after part 2).

Things it found:
- `PUT /api/page-layouts` answered a new layout without the id OpenRegister
  stored it under, so the caller could not rename or re-cut the layout it had
  just created (a second save made a second layout). The answer now carries
  the id.
- `DELETE /api/automations/{uuid}` answered 500 while the automation's flow
  had a run that had not finished (OpenRegister's FlowLifecycleRefused). It
  now answers 409 `flow_busy` with OpenRegister's reason; the collection
  asserts that, so one disabled manual automation stays behind per run until
  cron finishes its flow run (a later delete then succeeds).
- A manual automation on a wizard-created app only runs when its trigger names
  the version's own schema slug (`<app>-<version>-hello-message`); with the
  app-level slug (`hello-message`) `POST .../run` answers 403
  `record_not_readable`, because `ManualAutomationRun::readableSubject` compares
  the record's stored schema slug. The collection uses the stored slug. Which
  one the designer should save is open (see COORDINATOR-QUEUE).
