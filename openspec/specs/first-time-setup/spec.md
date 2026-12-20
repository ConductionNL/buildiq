# first-time-setup Specification

## Purpose
Defines the first-time setup wizard of Buildiq: an example data card that loads its own dataset in one step, a setup status endpoint that reports every step the manifest declares, and template provisioning that runs from the admin settings page rather than from the wizard.

## Requirements

### Requirement: Each example data card loads itself

The `demo-data` setup step MUST be a cards choice step with `loadAction: load-demo-data`. The setup wizard MUST NOT carry a separate run-action step that loads the picked dataset.

#### Scenario: The operator loads a dataset from its card

- GIVEN the setup wizard shows the example data cards
- WHEN the operator presses Load on a card
- THEN the wizard posts `{ "dataset": <card value> }` to `/api/setup/action/load-demo-data`
- AND the server loads that dataset
- AND the server records the dataset as the pick only after the load succeeds
- @e2e exclude the card and its spinner are CnSetupWizard UI, tested in nextcloud-vue; the posted body is covered by tests/unit/Controller/SetupControllerDemoDataTest.php

#### Scenario: An unknown dataset is refused

@e2e exclude covered by tests/unit/Controller/SetupControllerDemoDataTest.php::testAnUnknownPostedDatasetIsRefusedAndNothingLoads (phpunit)

- GIVEN a dataset id that no card offers
- WHEN it is posted to `/api/setup/action/load-demo-data`
- THEN the server answers 400 with `success: false`
- AND nothing is loaded or stored
- @e2e tests/e2e/spec-coverage/demo-data-setup-step.spec.ts

#### Scenario: A call without a body keeps working

@e2e exclude covered by tests/unit/Controller/SetupControllerDemoDataTest.php::testAPartialImportNamesWhatLandedAndWhatWasSkipped (stored dataset, no body; phpunit)

- GIVEN a dataset was stored through `/api/setup/config`
- WHEN `/api/setup/action/load-demo-data` is called without a body
- THEN the stored dataset is loaded
- @e2e tests/e2e/spec-coverage/demo-data-setup-step.spec.ts

#### Scenario: A failed load leaves the step open

@e2e exclude covered by tests/unit/Controller/SetupControllerDemoDataTest.php::testAFailedCardLoadStoresNothing and ::testAFailedLoadIsReportedAndLeavesTheStepUNDECIDED (phpunit)

- GIVEN the load of the posted dataset fails
- WHEN the server answers
- THEN the answer carries `success: false`
- AND no pick or decision is stored

### Requirement: Setup status reports every manifest step

`GET /api/setup/status` MUST report a `done` state for every step id in `manifest.setup.steps`.

#### Scenario: The status ids match the manifest

@e2e exclude covered by tests/unit/Controller/SetupControllerDemoDataTest.php::testStatusReportsEveryManifestStepId (phpunit)

- GIVEN the Buildiq manifest
- WHEN an administrator reads `/api/setup/status`
- THEN `steps` holds an entry for every manifest step id
- AND the retired load step is not reported
- @e2e tests/e2e/spec-coverage/demo-data-setup-step.spec.ts

### Requirement: Provisioning runs from the admin settings page

Provisioning, repair and register-import actions MUST NOT be wizard steps. The admin settings page MUST offer each of them as an action that calls the same setup action endpoint.

#### Scenario: The administrator repairs the register from the admin page

- GIVEN an administrator on the Buildiq admin settings page
- WHEN they run the provisioning action
- THEN the page posts to the same `/api/setup/action/{action}` endpoint the wizard used
- AND the result message is shown on the page
- @e2e exclude admin settings button calling an existing setup action; the action is covered by tests/unit/Controller/SetupControllerDemoDataTest.php

#### Scenario: The wizard no longer asks

- GIVEN the Buildiq manifest
- WHEN the setup steps are read
- THEN none of `seed` is a step
- @e2e exclude a manifest property; asserted by tests/unit/Controller/SetupControllerDemoDataTest.php
