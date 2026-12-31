---
retrofit: true
---

# creation-wizard-ui Specification

## Purpose

The Create Application Wizard is Buildiq's four-step modal that provisions the
full ADR-002 chain (Application + production ApplicationVersion + register +
schemas) in one atomic backend call. `CreateApplicationWizard` is the host;
`Step1Basics` captures identity, `Step2Preset` picks a starter, `Step3Custom`
authors schema rows, `Step4Review` previews. `IconUploadSection` is the shared
light/dark SVG upload control.

This capability is observed behaviour of those components. It is the frontend
half of the `application-creation-wizard` backend capability.

## Requirements

### Requirement: Wizard host sequences steps, gates navigation, merges payload and submits

`CreateApplicationWizard` SHALL track the current step (`displayStep`,
`visibleStepCount`), gate forward navigation on per-step validity
(`currentStepValid`, `allStepsValid`, `goNext`, `goBack`), merge each step's
slice into one payload (`mergePayload`), reset state on open
(`resetState`), manage modal visibility (`onModalShowUpdate`, `onClose`), and
submit the atomic provisioning call (`onSubmit`).


#### Scenario: Block invalid step

@e2e exclude covered by tests/dialogs/CreateApplicationWizard.spec.js > 'validateStep gates on the per-step validity flags' (vitest)


- **WHEN** the current step is invalid
- **THEN** the wizard disables "next" until the step validates

#### Scenario: Submit the chain

@e2e exclude covered by tests/dialogs/CreateApplicationWizard.spec.js > 'onSubmit posts and emits created + closes on success' (vitest)


- **WHEN** all steps are valid and the user submits
- **THEN** the wizard sends the merged payload as one provisioning call

### Requirement: Basics and preset steps validate identity and select a starter

`Step1Basics` SHALL validate the name, slug, and description
(`isValid`, `onNameInput`, `onSlugInput`, `slugError`, `onDescriptionInput`,
`onIconChange`), deriving a slug error when the kebab pattern fails.
`Step2Preset` SHALL render the starter-preset options and record the selection
(`presetOptions`, `selectPreset`).


#### Scenario: Reject a bad slug

@e2e exclude covered by tests/dialogs/CreateApplicationWizard/Step1Basics.spec.js > 'slugError is set for slug with invalid characters' and 'isValid is false when slug has an error' (vitest)


- **WHEN** the user enters a slug that violates the kebab pattern
- **THEN** the basics step surfaces a slug error and marks itself invalid

#### Scenario: Choose a preset

@e2e exclude covered by tests/dialogs/CreateApplicationWizard/Step2Preset.spec.js > 'clicking single emits preset:single and 1-item versions' and 'clicking dev-prod emits preset:dev-prod and 2-item versions' (vitest)


- **WHEN** the user selects a starter preset
- **THEN** the preset step records the selection for the payload

### Requirement: Custom step authors the schema rows with reorder and slug validation

`Step3Custom` SHALL let the user add/remove/reorder schema rows
(`addRow`, `removeRow`, `moveUp`, `moveDown`, `onDragStart`, `onDragOver`,
`onDrop`, `onDragEnd`), edit each row (`onNameInput`, `onSlugInput`,
`getSlugError`, `updateField` via `handler`), validate slug uniqueness and
correctness (`slugErrors`, `duplicateSlugs`, `isValid`), toggle advanced options
(`toggleAdvanced`), emit the rows upward (`emit`), and seed defaults on
`mounted`.


#### Scenario: Reorder schema rows

@e2e exclude covered by tests/dialogs/CreateApplicationWizard/Step3Custom.interactions.spec.js > 'dragging the first row onto the last moves it to the bottom' (vitest)


- **WHEN** the user drags a schema row to a new position
- **THEN** the row order updates and the emitted rows reflect it

#### Scenario: Reject duplicate slugs

@e2e exclude covered by tests/dialogs/CreateApplicationWizard/Step3Custom.spec.js > 'isDuplicate returns true for both rows with same slug' and 'isValid is false when duplicates exist' (vitest)


- **WHEN** two schema rows share a slug
- **THEN** the custom step flags the duplicates and marks itself invalid

### Requirement: Review step previews and icon upload validates SVGs

`Step4Review` SHALL render the read-only summary: chain display, light/dark
icon previews, production slug, and version list (`chainDisplay`,
`iconLightUrl`, `iconDarkUrl`, `productionSlug`, `versions`).
`IconUploadSection` SHALL accept light/dark SVG files
(`onLightFileChange`, `onDarkFileChange`, `validateSvgFile`, `uploadIcon`),
preview them (`iconLightUrl`, `iconDarkUrl`, `onLightPreviewError`,
`onDarkPreviewError`), remove them (`removeIcon`, `removeLightIcon`,
`removeDarkIcon`), resolve the target object (`objectUuid`, `handler`), and
reject non-SVG uploads.


#### Scenario: Reject a non-SVG upload

@e2e exclude covered by tests/dialogs/CreateApplicationWizard/Step1Basics.upload.spec.js > 'refuses a file that is not an SVG' (vitest)


- **WHEN** the user selects a non-SVG file
- **THEN** `validateSvgFile` rejects it and no upload occurs

#### Scenario: Preview the chain

@e2e exclude covered by tests/dialogs/CreateApplicationWizard/Step4Review.spec.js > 'renders dev-staging-prod three-tier chain with two arrows' and 'renders icons section when icon (light) is provided' (vitest)


- **WHEN** the user reaches the review step
- **THEN** the step renders the chain, icons, and version list read-only
