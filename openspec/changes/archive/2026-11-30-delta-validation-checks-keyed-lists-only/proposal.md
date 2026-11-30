# Delta validation checks keyed lists only

## Why

A dashboard widget an administrator adds in buildiq edit mode could not be saved for a fleet app: `PUT /api/app-overrides/{appId}` answered `422 invalid_delta`, because the shape check asked every list in the delta for a string `id`. The added widget's `content.columns` and the page's `layout` are plain lists that the merge replaces whole; their entries carry no merge key (the library even writes a numeric layout id). Measured live on dossiq (dashboard-layout-is-the-administrators task 6): Save page was refused and the widget was gone after a reload.

The merge contract (nextcloud-vue `mergeManifestDelta`, buildiq `ManifestDeltaMerger::KEYED_ARRAYS`) keys only `pages`, `widgets`, `menu`, `children` by `id` and `defaultSavedViews` by `slug`.

## What changes

- `AppOverrideDeltaValidator` checks the merge key only in those keyed lists, by their own key field, and leaves every other list alone.

## Impact

- `lib/Service/AppOverrideDeltaValidator.php`, `tests/Unit/Service/AppOverrideDeltaValidatorTest.php`.
- No stored data changes; deltas that were accepted before are still accepted.
