## Tasks

### 1. Report structure

- [x] Add `lib/Service/ChannelApplyReport.php` — per-channel counts (`declared`, `created`, `skipped`, `failed`, `truncated`), per-item outcomes with reasons, and a `needsCredentials` list
- [x] Enforce the balance identity `created + skipped + failed == declared` inside the report itself, throwing when it does not hold

Acceptance criteria
- A dropped item cannot be represented — constructing an unbalanced report fails
- Every skipped or failed item carries a reason string

### 2. Applier skeleton and both seams

- [x] Add `lib/Service/AppChannelApplier.php` with one entry point taking the parsed template plus repo coordinates
- [x] Call the applier from `GitHubAppSyncService::pull()` after the draft Version is saved, and surface the report in its return array
- [x] Call the applier from `ApplicationsController::installFromTemplateArray()`, and surface the report through `ShopController::githubInstall()`
- [x] Detect optional apps via `IAppManager` and skip the dependent channel with `openconnector-unavailable` / `hermiq-unavailable`, preserving the declared count

Acceptance criteria
- A v1 template installs exactly as before, with a zero-declared report
- No install path reads the template without passing it through the applier

### 3. Data registers

- [x] Apply the `dataRegisters` channel: create absent registers and schemas, skip existing ones as `already-exists`, never mutate
- [x] Bound at `MAX_REGISTERS = 64` with truncation logged and counted

Acceptance criteria
- An existing register keeps its schemas and shape untouched
- A truncated channel reports a non-zero `truncated` count

### 4. Connectors

- [x] Apply the four `CONNECTOR_KINDS` via `saveObject(uuid: <published uuid>, failIfExists: true)` so bindings resolve and a collision cannot overwrite
- [x] Record a collision as skipped with reason `already-exists`, and continue with the remaining connectors
- [x] Collect every unresolvable `credentialRef` into `needsCredentials`, naming the credential and the connector that needs it
- [x] Bound at `MAX_CONNECTORS_PER_KIND = 2048` with truncation logged and counted

Acceptance criteria
- The existing object is byte-identical after a colliding apply
- One throwing connector does not abort the others

### 5. Skills and automations

- [x] Delegate the `skills` channel to hermiq bundle install by owner/repo/ref, carrying hermiq's installed and skipped counts into the report unmodified
- [x] Apply the `automations` channel with the same create-or-skip rules, bounded at `MAX_AUTOMATIONS = 512`

Acceptance criteria
- Buildiq parses no skill frontmatter and places no aux files itself
- A hermiq failure is reported as a failed channel, never as success

### 6. Tests

- [x] Unit-test the balance identity, collision skip, optional-dependency degradation, truncation reporting and credential collection, then mutation-check the collision test by removing `failIfExists` and confirming it fails

Acceptance criteria
- Every new test is proven capable of failing before it is trusted
- The collision test is confirmed red without `failIfExists`, not merely green with it

### 7. Live verification (the acceptance evidence)

- [x] Install `ConductionNL/buildiq-spectr` onto a clean instance and assert 1 data register and 4 connector kinds land, counts compared against the published repository rather than the report
  > Live 30 Nov 2026 (sandbox NC 34, PostgreSQL 16, OpenRegister main, integriq/hermiq/buildiq development; both repos private throughout). Published repo: 1 data register file (`spectr-live`, 179 schemas), 65 connector files in 4 kinds, of which 52 distinct objects (13 mappings are published twice, as `<uuid>.json` and `<slug>.json` with the same uuid), 21 skills. Database after install: register `spectr-live` with 179 schemas; integriq register holds all 13 sources, 12 jobs, 14 mappings and 13 synchronizations by published uuid; 21 hub skills by name. Report: dataRegisters 1 created, connectors 52 created + 13 skipped `already-exists` (the in-repo duplicates), skills 21, `needsCredentials` doffin.
- [x] Install `ConductionNL/buildiq-hydra` and assert 94 skills land, again compared against the published repository
  > Live 30 Nov 2026: the published repo now carries 100 skills (not 94). All 100 present afterwards (96 new hub rows; the 4 names hermiq seeds locally were reported 2 updated + 2 unchanged). Flows: 11 of 14 created; the 3 schedule flows (sequencer, dispatch, lock reaper) were refused, first for an empty node cron (fixed here: the flow's cron is carried onto an empty schedule trigger node) and then for a missing `runAs`, see 7.4.
- [x] Verify a second install of the same repo skips every already-present item and reports it, changing nothing
  > Live 30 Nov 2026: same slug again answers 409 `slug_collision` with no row changed (hash of every touched table identical). Same repo under a new slug: dataRegisters 1 skipped, connectors 65 skipped `already-exists`, skills hermiq `unchanged` 100/21. Same app again via link + pull: dataRegisters skipped, flows 11 skipped `already-exists` (no duplicate), connector, register and flow rows byte-identical. Skill content is identical; hermiq's installer re-scans on an unchanged re-install and rewrites its own bookkeeping (scan time, last activity, object version), which is hermiq's behaviour, not this applier's. Note: the skills channel reports hermiq's `unchanged` under `created` by design (present as intended); `sourceCounts` carries the split.

- [x] 7.4 The three published schedule flows need a `runAs` before OpenRegister accepts them; who an imported schedule flow runs as is an access decision, queued for Ruben (COORDINATOR-QUEUE 30 Nov 2026)
  > Decided 30 Nov 2026 03:50Z (FINISH-ORDER DECISIONS, option a): such flows import with `enabled: false` and the report lists them under `needsRunAs`; OpenRegister skips the `runAs` check only on a disabled flow and still refuses enabling one without (openregister#11497, main through the integrator). buildiq half: `FlowChannelProvisioner::hasScheduleTriggerWithoutRunAs()` + `ChannelApplyReport::needsRunAs()`, unit tests in FlowChannelProvisionerTest/ChannelApplyReportTest. The live re-install of buildiq-hydra (3 schedule flows created disabled) runs once #11497 is on OpenRegister main.
- [x] 7.5 Live: once openregister#11497 is on OpenRegister main, re-install `ConductionNL/buildiq-hydra` and assert the 3 schedule flows (sequencer, dispatch, lock reaper) are created with `enabled: false` and listed under `channels.needsRunAs`, and that switching one on without a `runAs` is refused
  > Live 30 Nov 2026 08:50Z (sandbox NC 34.0.6, PostgreSQL 16, php -S; OpenRegister main 5a4bdd32 with openregister#11497, buildiq development ff0d69f5; hermiq not installed, so skills report `hermiq-unavailable`): `POST /api/shop/github/install` of `ConductionNL/buildiq-hydra` (private) answered 201 with flows declared 14, created 14, failed 0 (the 11 of the first run plus the 3 schedule flows), and `channels.needsRunAs` listing exactly the published `flows/4fa5c931…` (Hydra sequencer), `flows/98b6f9a0…` (Hydra dispatch) and `flows/dbaa20cd…` (Hydra lock reaper), each with an `openregister.trigger-schedule` node and no `runAs` in the published repo. All three are stored with `enabled: false` (`GET /apps/openregister/api/flows`). `PUT /api/flows/<sequencer>` with `enabled: true` and no `runAs` answers 400 "A schedule trigger must carry a \"runAs\" …" and the flow reads `enabled: false` afterwards. The same slug again answers 409 `slug_collision`.

Acceptance criteria
- Counts are read from the published artifact, never from the applier's own output
- Both repositories stay private throughout

### 8. Quality

- [x] Run phpstan explicitly with `vendor/` installed — the local gate suite silently skips it when `vendor/` is absent, so gate-green does not imply phpstan-green
- [x] Run `composer check:strict` and the hydra gates, and open the PR
  > Run 25 Nov on development (the channel applier is merged: `lib/Service/AppChannelApplier.php`): PHPUnit 4279 tests, 0 failures (`AppChannelApplierTest` 20/20); phpcs and phpmd clean on `AppChannelApplier.php`; phpstan whole project OK; hydra gates: only failures inherited elsewhere, none in this change's files. psalm 7 could not run (needs PHP >= 8.3.16; the sandbox has 8.3.6).

Acceptance criteria
- phpstan is confirmed to have actually run, not merely to have not failed
