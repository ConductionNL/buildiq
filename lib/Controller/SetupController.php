<?php

/**
 * Buildiq first-time-setup contract (ADR-042).
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Backs the shared CnSetupWizard renderer for Buildiq's own manifest `setup`
 * block: reports per-step completion (`GET /api/setup/status`), persists config
 * values from `config-fields` steps (`POST /api/setup/config`), and runs
 * privileged server-side actions from `run-action` steps
 * (`POST /api/setup/action/{actionId}`). The wizard NEVER writes OpenRegister
 * objects from the browser — the `seed-templates` action runs here, in an
 * admin request context, so OpenRegister's admin-only create check on the
 * ApplicationTemplate schema is satisfied.
 *
 * Every method is admin-only and says so TWICE, at two different layers.
 *
 * These methods used to carry `#[NoAdminRequired]` with the stated rationale
 * that the body's `IGroupManager::isAdmin` gate meant we did "not rely on the
 * SecurityMiddleware default alone". That reasoning was inverted:
 * `#[NoAdminRequired]` does not ADD a layer, it REMOVES one — it tells NC's
 * SecurityMiddleware to stop requiring admin, leaving the body check as the
 * only thing standing between a non-admin and a wizard that writes app config
 * and seeds OpenRegister objects. Hydra gate-9 (semantic-auth) flags exactly
 * this shape: an annotation that contradicts the method body.
 *
 * The attribute is now `#[AuthorizedAdminSetting]`, so the middleware enforces
 * admin BEFORE dispatch, AND `requireAdmin()` stays in each body as the
 * defence-in-depth layer the original comment was reaching for. CSRF is
 * enforced (no `#[NoCSRFRequired]`): the SPA posts via `@nextcloud/axios`,
 * which sends the `requesttoken`.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-2.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\DemoDataServiceInterface;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\SetupServices;
use OCA\Buildiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * First-time-setup status + config + actions for the abstract setup wizard.
 *
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-2.1
 */
class SetupController extends Controller {

	/**
	 * Setup contract version; MUST match `manifest.setup.version`.
	 *
	 * @var int
	 */
	private const SETUP_VERSION = 1;
	/**
	 * App-config key recording that the optional demo-data step has been dealt with.
	 *
	 * Records a DECISION, not a state: "installed" and "declined" both set it.
	 * A step that reports itself undone until demo objects exist can never be
	 * completed by an operator who does not want them.
	 *
	 * @var string
	 */
	private const DEMO_DATA_DECIDED_KEY = 'demo_data_decided';

	/**
	 * App-config key holding the dataset the operator picked.
	 *
	 * The wizard's `choice` step writes it through `POST /api/setup/config`, and
	 * the `run-action` step that follows reads it back. Two steps rather than
	 * one because `CnSetupWizard::runAction()` posts to
	 * `/api/setup/action/{action}` with no body: an action cannot carry the
	 * answer, so the answer has to be stored before the action runs.
	 *
	 * @var string
	 */
	private const DATASET_KEY = 'demo_dataset';

	/**
	 * App-config key stamped when setup completes (`manifest.setup.completionConfigKey`).
	 *
	 * @var string
	 */
	private const COMPLETION_KEY = 'setup_completed_version';

	/**
	 * App-config key holding the setup version at which an admin closed or
	 * finished the wizard (`manifest.setup.dismissAction`). Reported back as
	 * `dismissed`, so the wizard stays closed in every browser until the
	 * setup version is bumped.
	 *
	 * @var string
	 */
	private const DISMISSED_KEY = 'setup_dismissed_version';

	/**
	 * Action ids that load a dataset (`install-demo-data` is the older one).
	 *
	 * @var list<string>
	 */
	private const LOAD_ACTIONS = ['load-demo-data', 'install-demo-data'];

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request
	 * @param LoggerInterface $logger PSR logger for diagnostics
	 * @param IAppConfig $appConfig App-config reader/writer
	 * @param CallerContext $caller The caller's session, group memberships and the shared permission matcher.
	 * @param SetupServices $setup Demo data, settings and template seeding.
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly IAppConfig $appConfig,
		private readonly CallerContext $caller,
		private readonly SetupServices $setup,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Report per-step setup status for the wizard, and stamp the completion
	 * key.
	 *
	 * The wizard has no required step any more: seeding the starter templates
	 * moved to the admin settings page (wizard-dataset-card-load), where the
	 * same `seed-templates` action runs. `templatesSeeded` travels as
	 * information, not as a step.
	 *
	 * @return JSONResponse `{ version, completed, templatesSeeded, steps: { <id>: { done } } }`.
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-4.1
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function status(): JSONResponse {
		$denied = $this->requireAdmin();
		if ($denied !== null) {
			return $denied;
		}

		return new JSONResponse($this->report());
	}//end status()

	/**
	 * The setup status document `status()` answers, for a caller that already
	 * checked the admin gate (the page render carries it as initial state).
	 *
	 * The only write is the completion stamp, and only when the stored value
	 * is not the current setup version yet, so repeated reads write nothing.
	 *
	 * @return array<string,mixed> `{ version, completed, dismissed, templatesSeeded, datasets, steps: { <id>: { done } } }`.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	public function report(): array {
		// No step is required, so setup is complete by definition. A missing
		// OpenRegister is the manifest's dependency gate, not a wizard step.
		$this->stampCompletion();

		return [
			'version' => self::SETUP_VERSION,
			'completed' => true,
			// The version the wizard was closed at, or false. An optional step
			// left open would otherwise reopen the wizard in every new browser.
			'dismissed' => $this->dismissedVersion(),
			'templatesSeeded' => $this->setup->seedService->countSeeded() > 0,
			// The choice step reads its options from here: it declares
			// `optionsSource: datasets` and no options of its own, so a
			// dataset missing from this list is a dataset nobody can pick.
			'datasets' => $this->setup->demoDataService->listChoices(),
			// Exactly the ids of `manifest.setup.steps`: a step the server
			// never reports stays open and reopens the wizard.
			'steps' => $this->stepReport(),
		];
	}//end report()

	/**
	 * The done flag of every wizard step.
	 *
	 * @return array<string,array{done:bool}>
	 */
	private function stepReport(): array {
		$storeDone = $this->appConfig->getValueString(AppIdentity::APP_ID, 'registry_url', '') !== '';
		// DEALT WITH, not "demo objects exist". An operator who declines demo
		// data has finished the step; re-offering it every visit would make
		// "no thanks" impossible to express.
		$demoDecided = $this->appConfig->getValueString(AppIdentity::APP_ID, self::DEMO_DATA_DECIDED_KEY, '') !== '';
		$pickedDataset = $this->appConfig->getValueString(AppIdentity::APP_ID, self::DATASET_KEY, '');

		return [
			'welcome' => ['done' => true],
			// A pick without a load still counts: a wizard that
			// predates `loadAction` can only record the pick.
			'demo-data' => ['done' => ($demoDecided === true || $pickedDataset !== '')],
			'store' => ['done' => $storeDone],
			'done' => ['done' => true],
		];
	}//end stepReport()

	/**
	 * The setup version the wizard was closed at, or false when it never was.
	 *
	 * @return int|false
	 *
	 * @spec openspec/specs/openbuild-first-time-setup/spec.md#completed-setup-does-not-reappear
	 */
	private function dismissedVersion(): int|false {
		$stored = $this->appConfig->getValueString(AppIdentity::APP_ID, self::DISMISSED_KEY, '');
		return filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
	}//end dismissedVersion()

	/**
	 * Stamp the completion key with the current setup version, unless it
	 * already holds it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function stampCompletion(): void {
		$version = (string)self::SETUP_VERSION;
		if ($this->appConfig->getValueString(AppIdentity::APP_ID, self::COMPLETION_KEY, '') === $version) {
			return;
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::COMPLETION_KEY, $version);
	}//end stampCompletion()

	/**
	 * Persist app-config values from a `config-fields` step (the remote
	 * template store: `registry_url`, `registry_register`, `registry_token`).
	 * Routed through SettingsService so the write-only secret semantics on
	 * `registry_token` are preserved.
	 *
	 * @return JSONResponse `{ success }`.
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-3.1
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function saveConfig(): JSONResponse {
		$denied = $this->requireAdmin();
		if ($denied !== null) {
			return $denied;
		}

		$params = $this->request->getParams();
		unset($params['_route']);

		$refusal = $this->storeDatasetParam(params: $params);
		if ($refusal !== null) {
			return $refusal;
		}

		unset($params[self::DATASET_KEY]);
		$this->setup->settings->updateSettings($params);

		return new JSONResponse(['success' => true]);
	}//end saveConfig()

	/**
	 * Validate and store a posted dataset. THE DATASET IS THIS CONTROLLER'S, NOT
	 * THE SETTINGS SERVICE'S, AND IT IS VALIDATED BEFORE IT IS STORED: the load
	 * step reads it back and hands it to the importer, so an unknown value would
	 * surface a step later as a failed import with no clue why.
	 *
	 * @param array<string,mixed> $params The posted settings.
	 *
	 * @return JSONResponse|null A 400 when the dataset is unknown, null otherwise.
	 */
	private function storeDatasetParam(array $params): ?JSONResponse {
		if (array_key_exists(self::DATASET_KEY, $params) === false) {
			return null;
		}

		$named = 'that';
		if (is_scalar($params[self::DATASET_KEY]) === true) {
			$named = (string)$params[self::DATASET_KEY];
		}

		if (in_array($named, array_column($this->setup->demoDataService->listChoices(), 'id'), true) === false) {
			return new JSONResponse(['success' => false, 'message' => 'No dataset is called "' . $named . '".'], Http::STATUS_BAD_REQUEST);
		}

		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DATASET_KEY, $named);

		return null;
	}//end storeDatasetParam()

	/**
	 * Run a privileged server-side setup action.
	 *
	 * @param string $actionId The action id: `seed-templates`, a dataset load, `skip-demo-data` or `dismiss-setup`.
	 *
	 * @return JSONResponse `{ success, message, detail }`.
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-2.1
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function runAction(string $actionId): JSONResponse {
		$denied = $this->requireAdmin();
		if ($denied !== null) {
			return $denied;
		}

		// `install-demo-data` is the id the step used before it asked WHICH
		// dataset, and it still means "import the one this app ships". Kept so
		// an older manifest, a runbook or a script that posts it keeps working.
		if (in_array($actionId, self::LOAD_ACTIONS, true) === true) {
			return $this->loadDataset(actionId: $actionId);
		}

		return ($this->recordDecision(actionId: $actionId) ?? match ($actionId) {
			'seed-templates' => $this->seedTemplates(),
			default => new JSONResponse(['success' => false, 'message' => 'Unknown setup action: ' . $actionId], Http::STATUS_NOT_FOUND),
		});
	}//end runAction()

	/**
	 * Run the seed-templates action and report what was seeded.
	 *
	 * @return JSONResponse
	 */
	private function seedTemplates(): JSONResponse {
		try {
			$result = $this->setup->seedService->seed();
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: setup seed-templates action failed', ['exception' => $e->getMessage()]);

			return new JSONResponse(['success' => false, 'message' => 'Template seeding failed unexpectedly.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return $this->seedOutcome(result: $result);
	}//end seedTemplates()

	/**
	 * Turn a seed result into the response: the counts, or a 422 naming the errors.
	 *
	 * @param array<string,mixed> $result The seed result.
	 *
	 * @return JSONResponse
	 */
	private function seedOutcome(array $result): JSONResponse {
		if (empty($result['errors']) === false) {
			$message = 'Seeded ' . $result['seeded'] . ' template(s) with errors: ' . implode('; ', $result['errors']);

			return new JSONResponse(['success' => false, 'message' => $message, 'detail' => $result], Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		$message = 'Seeded ' . $result['seeded'] . ' template(s), updated ' . $result['updated'] . ', skipped ' . $result['skipped'] . ' already present.';

		return new JSONResponse(['success' => true, 'message' => $message, 'detail' => $result]);
	}//end seedOutcome()

	/**
	 * Import the dataset a card's Load button posted as `dataset`, or the
	 * stored pick when nothing is posted (ADR-111 rule 4).
	 *
	 * @param string $actionId The action that asked, which decides whether an
	 *                         unanswered choice is refused or means the shipped set.
	 *
	 * @return JSONResponse The outcome, carrying the counts.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function loadDataset(string $actionId): JSONResponse {
		$picked = $this->pickedDataset(actionId: $actionId);
		if ($picked instanceof JSONResponse) {
			return $picked;
		}

		// 🔴 NO SILENT DEFAULT. Importing here because the operator clicked Run
		// one step early would plant example objects nobody asked for.
		return match ($picked) {
			'' => new JSONResponse(['success' => false, 'message' => 'Pick a dataset first.'], Http::STATUS_BAD_REQUEST),
			DemoDataServiceInterface::NONE_DATASET => $this->skipDemoData(),
			default => $this->installDataset(picked: $picked),
		};
	}//end loadDataset()

	/**
	 * Import the picked dataset and record the pick once the import returned.
	 *
	 * @param string $picked The dataset id.
	 *
	 * @return JSONResponse
	 */
	private function installDataset(string $picked): JSONResponse {
		try {
			$imported = $this->setup->demoDataService->install();
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: setup install-demo-data failed', ['exception' => $e->getMessage()]);

			return new JSONResponse(['success' => false, 'message' => $e->getMessage()]);
		}

		// Recorded only after the import actually returned. Marking it first
		// would let a failed install present as a finished step.
		// Loading IS choosing the set, so the pick is recorded too.
		$this->recordInstalled(picked: $picked);

		// 🔴 THE COUNTS, ALWAYS, AND BOTH OF THEM. "Demo data installed" with no
		// numbers cannot be told apart from an import that wrote nothing — and
		// neither can a count that merely repeats what was asked for. An
		// operator who got part of the dataset must see the gap.
		return new JSONResponse(['success' => true, 'message' => $this->importedMessage(imported: $imported), 'detail' => $imported]);
	}//end installDataset()

	/**
	 * Store the chosen dataset and mark the demo-data step as installed.
	 *
	 * @param string $picked The dataset id that was imported.
	 *
	 * @return void
	 */
	private function recordInstalled(string $picked): void {
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DATASET_KEY, $picked);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DEMO_DATA_DECIDED_KEY, 'installed');
	}//end recordInstalled()

	/**
	 * The dataset to load: the posted one when the body names one, the stored
	 * pick otherwise, the shipped one for the legacy id; or the refusal of a
	 * posted value.
	 *
	 * @param string $actionId The setup action id.
	 *
	 * @return string|JSONResponse
	 */
	private function pickedDataset(string $actionId): string|JSONResponse {
		$picked = $this->appConfig->getValueString(AppIdentity::APP_ID, self::DATASET_KEY, '');

		// The card's Load button names its dataset in the body. An older wizard
		// posts nothing and relies on the pick stored a step earlier. Nothing is
		// stored before the load succeeds: a failed load must leave the step
		// open for an operator who asked for data and got none.
		$posted = $this->postedDataset();
		if ($posted !== null) {
			$refusal = $this->refuseDataset(value: $posted);
			if ($refusal !== null) {
				return $refusal;
			}

			$picked = $posted;
		}

		// The legacy id carries no answer, so it means the shipped dataset. A
		// caller that posts it has said which one by posting it.
		if ($actionId === 'install-demo-data' && $picked === '') {
			$picked = DemoDataServiceInterface::DEMO_DATASET;
		}

		return $picked;
	}//end pickedDataset()

	/**
	 * The message of a finished import: landed and declared counts, and the skipped ones.
	 *
	 * @param array<string, mixed> $imported The import counts.
	 *
	 * @return string
	 */
	private function importedMessage(array $imported): string {
		$declared = (int)($imported['declared'] ?? $imported['objects']);
		$skipped = (int)($imported['skipped'] ?? 0);
		$message = sprintf('Imported %d of %d demo object(s).', $imported['objects'], $declared);
		if ($skipped > 0) {
			$message .= sprintf(
				' %d skipped: their schema is not installed on this instance.',
				$skipped
			);
		}

		return $message;
	}//end importedMessage()

	/**
	 * Read the dataset id a card's Load button posted.
	 *
	 * @return string|null The posted id, empty when the body held no scalar,
	 *                     or null when nothing was posted.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function postedDataset(): ?string {
		$posted = $this->request->getParam('dataset');
		if ($posted === null) {
			return null;
		}

		// A non-scalar body names no dataset; the empty id matches none.
		if (is_scalar($posted) === false) {
			return '';
		}

		return (string)$posted;
	}//end postedDataset()

	/**
	 * Refuse a posted dataset id no dataset answers to.
	 *
	 * The value arrives as a string so the class takes no `mixed` type: pdepend
	 * counts that keyword as a class and pushes the coupling over phpmd's limit.
	 *
	 * @param string $value The posted value, empty when it was not a scalar.
	 *
	 * @return JSONResponse|null The refusal, or null when the dataset is known.
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	private function refuseDataset(string $value): ?JSONResponse {
		$known = array_column($this->setup->demoDataService->listChoices(), 'id');
		if ($value !== '' && in_array($value, $known, true) === true) {
			return null;
		}

		$named = $value;
		if ($value === '') {
			$named = 'that';
		}

		return new JSONResponse(
			['success' => false, 'message' => 'No dataset is called "' . $named . '".'],
			Http::STATUS_BAD_REQUEST
		);
	}//end refuseDataset()

	/**
	 * Run an action that only records an admin's decision: skipping the
	 * demo data, or closing the wizard.
	 *
	 * @param string $actionId The setup action id.
	 *
	 * @return JSONResponse|null The outcome, or null when the action is not one of these.
	 *
	 * @spec openspec/specs/openbuild-first-time-setup/spec.md#completed-setup-does-not-reappear
	 */
	private function recordDecision(string $actionId): ?JSONResponse {
		if ($actionId === 'skip-demo-data') {
			return $this->skipDemoData();
		}

		if ($actionId === 'dismiss-setup') {
			// The close is stored per setup version, so a version bump offers
			// the wizard again.
			$this->appConfig->setValueString(AppIdentity::APP_ID, self::DISMISSED_KEY, (string)self::SETUP_VERSION);

			return new JSONResponse(['success' => true, 'message' => 'Setup closed.']);
		}

		return null;
	}//end recordDecision()

	/**
	 * Record that the operator declined the demo dataset.
	 *
	 * Its own action so "no thanks" is a decision the wizard can record. Without
	 * it the only way past the step would be to install demo data, which is
	 * wrong on a production instance.
	 *
	 * @return JSONResponse The outcome.
	 *
	 * @spec exclude Demo-data skip action (ADR-111 rule 4); no per-app openspec change yet.
	 */
	private function skipDemoData(): JSONResponse {
		// Skipping IS choosing "None", so both keys are written: an older
		// runbook may read either one.
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DATASET_KEY, DemoDataServiceInterface::NONE_DATASET);
		$this->appConfig->setValueString(AppIdentity::APP_ID, self::DEMO_DATA_DECIDED_KEY, 'skipped');

		return new JSONResponse(['success' => true, 'message' => 'No example data was loaded.']);
	}//end skipDemoData()

	/**
	 * Enforce the explicit admin gate (ADR-005): setup actions provision
	 * admin-only records / write global config, so a non-admin authenticated
	 * caller must be rejected in-body, not merely by the framework default.
	 *
	 * @return JSONResponse|null A 401/403 response when denied, null when the caller is an admin.
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-2.1
	 */
	private function requireAdmin(): ?JSONResponse {
		$user = $this->caller->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => 'unauthenticated'], Http::STATUS_UNAUTHORIZED);
		}

		if ($this->caller->groupManager->isAdmin($user->getUID()) === false) {
			return new JSONResponse(['error' => 'forbidden', 'message' => 'Setup requires Nextcloud admin privileges.'], Http::STATUS_FORBIDDEN);
		}

		return null;
	}//end requireAdmin()
}//end class
