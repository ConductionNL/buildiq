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
