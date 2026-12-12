# Tasks: delta-validation-checks-keyed-lists-only

- [x] 1. `AppOverrideDeltaValidator` checks the merge key only in `ManifestDeltaMerger::KEYED_ARRAYS` lists, by their key field (`id`, `slug` for defaultSavedViews). Verify: `AppOverrideDeltaValidatorTest::testOnlyKeyedListsNeedTheirKey`.
- [x] 2. Live: an administrator adds "Cases you follow" to the dossiq Dashboard in buildiq edit mode and saves it; the PUT answers 200 and the widget is there after a reload and for a second user (dossiq `tests/e2e/dashboard-layout-is-the-administrators.spec.ts`, 1/1 on NC 34 + PostgreSQL 16).
