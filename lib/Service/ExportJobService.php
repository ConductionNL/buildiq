<?php

/**
 * Buildiq Export Job Service
 *
 * SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Orchestration helper between the HTTP controller and the OR-backed
 * ExportJob record + the imperative ExportService pipeline.
 *
 * It used to take custody of the user's GitHub Personal Access Token: Decision 3
 * had it stored under ICredentialsManager keyed by job UUID and deleted on every
 * terminal state. That is gone. The record now carries only `githubCredentialId`
 * — a UUID pointing at a credential in OpenRegister's broker — so there is no
 * Buildiq-held secret left to store, to forget to delete, or to leak.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-34
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-38
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;
use OCA\Buildiq\BackgroundJob\RunExportJob;
use OCA\Buildiq\Kernel\Contracts\ExportJobServiceInterface;
use OCA\Buildiq\Support\UuidV4;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\BackgroundJob\IJobList;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Bridges the ExportsController to the OR ExportJob record + RunExportJob.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 */
class ExportJobService implements ExportJobServiceInterface {
	/**
	 * OR register slug hosting the ExportJob schema (#104).
	 */
	public const REGISTER_SLUG = 'buildiq';

	/**
	 * OR schema SLUG for the ExportJob record (#104). NOTE: this is
	 * NOT the same as the schema's JSON key (`exportJob` in
	 * openbuild_register.json) — the declared `slug` field is
	 * kebab-cased to `export-job`. `saveObject()`/`find()` resolve
	 * register/schema by SLUG, so the kebab-case form is the one that
	 * MUST be used here (and everywhere else a caller addresses this
	 * schema, e.g. src/manifest.json's Exports page and
	 * ExportJobsList.vue's OR REST fetch).
	 */
	public const EXPORT_JOB_SCHEMA = 'export-job';

	/**
	 * Normalises the untrusted parts of a submit payload.
	 *
	 * @var ExportRequestSanitiser
	 */
	private ExportRequestSanitiser $sanitiser;

	/**
	 * Mints the UUIDs objects are created with.
	 *
	 * @var UuidV4
	 */
	private readonly UuidV4 $uuids;

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Container — used to lazily fetch OR
	 *                                      services.
	 * @param IJobList $jobList Background job list.
	 * @param LoggerInterface $logger Logger.
	 * @param JobOwnerImpersonator $jobOwnerImpersonator Impersonates the ExportJob owner for the
	 *                                                   duration of a lifecycle transition (#105) —
	 *                                                   background jobs run with no HTTP session.
	 */
	public function __construct(
		private ContainerInterface $container,
		private IJobList $jobList,
		private LoggerInterface $logger,
		private JobOwnerImpersonator $jobOwnerImpersonator,
	) {
		$this->sanitiser = new ExportRequestSanitiser();
		$this->uuids = new UuidV4();
	}//end __construct()

	/**
	 * Create an ExportJob record in OR and schedule the background job.
	 *
	 * No secret is accepted or stored here. A GitHub export carries only
	 * `githubCredentialId` — a broker credential UUID — plus `requestedBy`, the UID
	 * the session-less background job hands the broker as the claimed owner.
	 *
	 * @param string $applicationSlug Source Application slug.
	 * @param array<string,mixed> $payload Sanitised payload.
	 * @param string|null $requestedBy UID of the queueing user.
	 *
	 * @return string Job UUID (UUIDv4).
	 *
	 * @throws InvalidArgumentException When required fields are missing.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 * @spec openspec/changes/archive/2026-10-07-data-registers-runtime/tasks.md#task-4.3
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 */
	#[Override]
	public function queue(
		string $applicationSlug,
		array $payload,
		?string $requestedBy = null,
	): string {
		$jobUuid = $this->uuid4();
		$job     = array_merge(
			['uuid' => $jobUuid, 'applicationSlug' => $applicationSlug],
			$this->applicationFields(payload: $payload),
			['target' => (string)($payload['target'] ?? 'zip'), 'status' => 'queued'],
			self::githubFields(payload: $payload),
			['requestedBy' => (string)($requestedBy ?? '')],
			$this->contentFields(payload: $payload)
		);

		$this->persistJob(job: $job);
		$this->jobList->add(
			RunExportJob::class,
			['jobUuid' => $jobUuid]
		);

		return $jobUuid;
	}//end queue()

	/**
	 * The application and version a job exports.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, string>
	 */
	private function applicationFields(array $payload): array {
		return [
			'applicationUuid' => (string)($payload['applicationUuid'] ?? ''),
			'applicationVersion' => (string)($payload['applicationVersion'] ?? ''),
			// Which version row to export; the semver alone is shared by a draft and its production.
			'applicationVersionSlug' => $this->sanitiser->slug(raw: $payload['applicationVersionSlug'] ?? ''),
		];
	}//end applicationFields()

	/**
	 * Where a GitHub export goes: organisation, repository, visibility (private
	 * unless asked) and the broker credential.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, string|null>
	 */
	private static function githubFields(array $payload): array {
		$fields = ['githubOrg' => null, 'githubRepo' => null, 'githubVisibility' => 'private'];
		foreach (array_keys($fields) as $key) {
			if (isset($payload[$key]) === true) {
				$fields[$key] = (string)$payload[$key];
			}
		}

		// A broker credential UUID, not a token — safe on the record by construction.
		$fields['githubCredentialId'] = (string)($payload['githubCredentialId'] ?? '');

		return $fields;
	}//end githubFields()

	/**
	 * What goes into the export: seed data, the server bundle (own-server
	 * exports only), the app-store wrapper project (REQ-BQOM-006), the data
	 * registers, the flows and the licence; plus the empty log.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, mixed>
	 */
	private function contentFields(array $payload): array {
		$mobile = $this->mobileProjectChoice(payload: $payload);

		return [
			'includeSeedData' => (bool)($payload['includeSeedData'] ?? false),
			'includeServerBundle' => (string)($payload['target'] ?? 'zip') === 'server' && (bool)($payload['includeServerBundle'] ?? true),
			'includeMobileProject' => $mobile['include'],
			'mobileBundleId' => $mobile['bundleId'],
			'dataRegisters' => $this->sanitiser->dataRegisters(raw: $payload['dataRegisters'] ?? []),
			'flows' => $this->sanitiser->flows(raw: $payload['flows'] ?? []),
			'license' => (string)($payload['license'] ?? 'EUPL-1.2'),
			'log' => [],
		];
	}//end contentFields()

	/**
	 * The mobile app project choice of a payload: whether to write it, and its bundle id (empty for the default).
	 *
	 * @param array<string,mixed> $payload The payload.
	 *
	 * @return array{include: bool, bundleId: string}
	 *
	 * @throws InvalidArgumentException When a bundle id is given in a shape the app stores refuse.
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) MobileProjectWriter::isValidBundleId only checks the shape of a string, it holds no collaborators.
	 */
	private function mobileProjectChoice(array $payload): array {
		$include = ($payload['includeMobileProject'] ?? false) === true;
		$bundleId = '';
		if ($include === true && is_string($payload['mobileBundleId'] ?? null) === true) {
			$bundleId = trim($payload['mobileBundleId']);
		}

		if ($bundleId !== '' && MobileProjectWriter::isValidBundleId(bundleId: $bundleId) === false) {
			throw new InvalidArgumentException('The bundle id "' . $bundleId . '" is not valid: use parts like nl.example.app.');
		}

		return ['include' => $include, 'bundleId' => $bundleId];
	}//end mobileProjectChoice()

	/**
	 * Run a queued export now, in this request, instead of waiting for cron.
	 *
	 * The job is only run when it is still in the job list: that is the
	 * claim. It is removed from the list before it runs, so cron cannot pick
	 * it up a second time, and a job cron already took is not in the list.
	 *
	 * @param string $jobUuid ExportJob UUID.
	 *
	 * @return bool True when this call ran the job, false when it was no longer queued.
	 *
	 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-export-is-asynchronous-via-nextcloud-s-ijob
	 */
	#[Override]
	public function runNow(string $jobUuid): bool {
		$argument = ['jobUuid' => $jobUuid];
		if ($this->jobList->has(RunExportJob::class, $argument) === false) {
			return false;
		}

		// Take it off the list first, so cron cannot start it while it runs here.
		$this->jobList->remove(RunExportJob::class, $argument);

		$job = $this->container->get(RunExportJob::class);
		$job->runFor(jobUuid: $jobUuid);

		return true;
	}//end runNow()

	/**
	 * Persist the ExportJob record via OR (best-effort; falls back to a no-op
	 * when OR is not available so unit tests can stub the path).
	 *
	 * NOTE: This persists the *initial* record only. Subsequent state
	 * transitions MUST go through transitionJob() so OR's lifecycle engine
	 * (TransitionEngine + ObjectTransitionedEvent + guards) is the source of
	 * truth — direct status writes here would bypass the declarative
	 * x-openregister-lifecycle on the exportJob schema.
	 *
	 * Fixes #104 (persist/load mismatch): the previous call omitted BOTH
	 * `register`/`schema` (so `ObjectService::saveObject()` relied on
	 * whatever register/schema context an EARLIER call in the same request
	 * left behind — e.g. `ExportsController::isAuthorisedForApplication()`'s
	 * `searchObjectsBySlug('buildiq', 'built-app', ...)` call re-anchors
	 * that ambient state to schema=`application`, which does not accept an
	 * ExportJob payload's shape) AND `uuid` (so `extractUuidAndNormalizeObject()`
	 * — which only recognises `@self.id`/`id`, not our own `uuid` data field —
	 * never saw it, and OR silently auto-generated its OWN identity for the
	 * row, disconnected from the `$jobUuid` returned to the caller and handed
	 * to the background job). Either gap alone means the record OR actually
	 * persists is unreachable by `loadJob($jobUuid)` afterwards — the
	 * background job's "could not load ExportJob record" failure.
	 *
	 * @param array<string,mixed> $job Sanitised job record.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
	 */
	public function persistJob(array $job): void {
		try {
			// ADR-083 rule 1: the availability check spelled in the idiom the
			// fleet recognises. Not a behaviour change — NC's
			// `SimpleContainer::has()` IS `isset(...) || class_exists($id)`
			// (server/lib/private/AppFramework/Utility/SimpleContainer.php:50).
			if (class_exists('\OCA\OpenRegister\Service\ObjectService') === false) {
				$this->logger->info('Buildiq export job persisted (logger fallback): ' . $job['uuid']);
				return;
			}

			$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
			if (method_exists($service, 'saveObject') === true) {
				$explicitUuid = null;
				if (isset($job['uuid']) === true && is_string($job['uuid']) === true && $job['uuid'] !== '') {
					$explicitUuid = $job['uuid'];
				}

				$service->saveObject(
					$job,
					new ObjectSaveOptions(
						target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::EXPORT_JOB_SCHEMA),
						uuid: $explicitUuid
					)
				);
			}
		} catch (\Throwable $e) {
			// Loud, not lossy. This used to warn and return, so queue() went on to
			// schedule the background job and hand the caller a 202 with a job UUID for
			// a record that did not exist — the job then failed to load it and died, and
			// the user saw an export that had simply vanished. If we cannot record the
			// job, the submit has not succeeded and the caller must be told.
			$this->logger->error('Could not persist ExportJob to OR: ' . $e->getMessage());
			throw new RuntimeException('Could not record the export job: ' . $e->getMessage(), 0, $e);
		}//end try
	}//end persistJob()

	/**
	 * Drive an ExportJob through its declarative lifecycle.
	 *
	 * Calls OR's TransitionEngine — which looks up the named transition
	 * in `x-openregister-lifecycle`, validates the allowed `from` states,
	 * runs guards, saves through ObjectService (so audit + events fire),
	 * and dispatches ObjectTransitionedEvent.
	 *
	 * If OR's TransitionEngine isn't available on the installed version
	 * (older OR releases), we log the gap and return false so the caller
	 * can decide what to do; we never silently fall back to direct status
	 * writes (that would defeat the entire declarative contract).
	 *
	 * Background-job impersonation (#105): RunExportJob drives this
	 * transition from a Nextcloud QueuedJob, which runs with NO HTTP
	 * session. TransitionEngine::transition() resolves the acting user
	 * from IUserSession and gates the mutation on
	 * PermissionHandler::hasPermission('update', ...); the export-job
	 * schema's `authorization.update` is admin-only
	 * (lib/Settings/openbuild_register.json), and PermissionHandler fails
	 * closed for an anonymous (null) caller on write actions. Left
	 * unaddressed, EVERY export would fail its `start` transition with a
	 * permission denial before the pipeline even ran. {@see
	 * JobOwnerImpersonator} resolves the ExportJob's owner (stamped
	 * automatically by ObjectService::saveObject()'s
	 * applyOwnerAttribution() at queue() time, from the submitting user's
	 * real HTTP session) and impersonates them for the duration of the
	 * transition — PermissionHandler grants an object's owner full access
	 * to their own object regardless of the schema's group-based
	 * authorization, so this succeeds without relaxing admin-only
	 * authorization for any other caller. Mirrors hermiq's
	 * ScheduleService::runAgentAsOwner() impersonation pattern.
	 *
	 * @param string $jobUuid ExportJob UUID.
	 * @param string $action Transition action name
	 *                       ('start', 'succeed', 'fail').
	 * @param array<string,mixed> $extraFields Optional fields to merge
	 *                                         alongside the transition
	 *                                         (e.g. errorMessage on 'fail',
	 *                                         downloadUrl on 'succeed').
	 *
	 * @return bool True when the transition fired, false when OR's
	 *              lifecycle engine is not available (gap recorded).
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-38
	 */
	#[Override]
	public function transitionJob(
		string $jobUuid,
		string $action,
		array $extraFields = [],
	): bool {
		$engineClass = 'OCA\\OpenRegister\\Service\\Lifecycle\\TransitionEngine';

		if ($this->container->has($engineClass) === false) {
			// Documented gap: spec REQ-OBEX-006 calls for declarative
			// lifecycle; older OR builds without TransitionEngine cannot
			// honour it. Surface this so the issue is visible — never
			// silently write status directly.
			$this->logger->warning(
				'Buildiq export: OR TransitionEngine unavailable — '
				. 'lifecycle transition "' . $action . '" SKIPPED on job ' . $jobUuid . '. '
				. 'Bump OpenRegister to >= the build that ships '
				. 'OCA\\OpenRegister\\Service\\Lifecycle\\TransitionEngine.'
			);
			return false;
		}

		try {
			$engine = $this->container->get($engineClass);
			if (method_exists($engine, 'transition') === false) {
				$this->logger->warning(
					'Buildiq export: OR TransitionEngine present but '
					. 'transition() method missing — likely API drift.'
				);
				return false;
			}

			return $this->jobOwnerImpersonator->runAsOwner(
				objectId: $jobUuid,
				work: function () use ($engine, $jobUuid, $action, $extraFields): bool {
					$engine->transition($jobUuid, $action);

					// Side fields (errorMessage, downloadUrl, …) are NOT
					// part of the transition itself; merge them via the
					// standard ObjectService save path so they go through
					// validation but do not race with the lifecycle
					// field. Still impersonated here, so this write is
					// authorised the same way.
					if ($extraFields !== []) {
						$this->mergeJobFields(jobUuid: $jobUuid, fields: $extraFields);
					}

					return true;
				}
			);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq export: lifecycle transition "' . $action . '" failed on job '
				. $jobUuid . ': ' . $e->getMessage()
			);
			return false;
		}//end try
	}//end transitionJob()

	/**
	 * Merge side-fields onto an existing ExportJob record via OR.
	 *
	 * @param string $jobUuid Job UUID.
	 * @param array<string,mixed> $fields Fields to merge (errorMessage,
	 *                                    downloadUrl, downloadExpiresAt, …).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
	 */
	public function mergeJobFields(string $jobUuid, array $fields): void {
		if ($fields === []) {
			return;
		}

		try {
			// See persistJob() for why this is class_exists() rather than
			// container->has() — same question, ADR-083 rule 1 idiom.
			if (class_exists('\OCA\OpenRegister\Service\ObjectService') === false) {
				return;
			}

			$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
			if (method_exists($service, 'find') === false || method_exists($service, 'saveObject') === false) {
				return;
			}

			// Positional call: $service is untyped at this point.
			$existing = $service->find($jobUuid);
			if ($existing === null) {
				return;
			}

			// Defensive merge: never let callers overwrite `status` here —
			// that field is owned by the lifecycle engine.
			unset($fields['status'], $fields['uuid']);

			if (method_exists($existing, 'getObject') === true) {
				$data = $existing->getObject() ?? [];
				$merged = array_merge($data, $fields);
				$merged['uuid'] = $jobUuid;
				// #104: explicit register/schema/uuid — see persistJob()'s
				// docblock for why omitting these silently misfiles (or
				// outright drops) the write instead of updating this SAME
				// existing record.
				$service->saveObject(
					$merged,
					new ObjectSaveOptions(
						target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::EXPORT_JOB_SCHEMA),
						uuid: $jobUuid
					)
				);
			}
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Buildiq export: mergeJobFields failed on job ' . $jobUuid . ': ' . $e->getMessage()
			);
		}//end try
	}//end mergeJobFields()

	/**
	 * Resolve a download path for the given ExportJob UUID.
	 *
	 * @param string $uuid ExportJob UUID.
	 *
	 * @return array{path:string,expired:bool}|null Resolution result.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
	 */
	#[Override]
	public function resolveDownload(string $uuid): ?array {
		// Look for the ZIP in the deterministic location.
		$candidate = sys_get_temp_dir() . '/buildiq-exports/' . $uuid . '.zip';
		if (file_exists($candidate) === false) {
			return null;
		}

		// No expiry record in fallback path — treat as fresh.
		return [
			'path' => $candidate,
			'expired' => false,
		];
	}//end resolveDownload()

	// The fetchPat()/clearPat()/credentialKey() trio was removed with the PAT itself.
	// There is no Buildiq-held GitHub secret any more, so there is nothing to fetch,
	// nothing to remember to delete on a terminal state, and no key to build.

	/**
	 * Run a piece of a background export as the ExportJob's owner.
	 *
	 * @param string   $jobUuid ExportJob UUID.
	 * @param callable $work    The work to run.
	 *
	 * @return mixed What the work returns.
	 *
	 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/tasks.md#task-T07
	 */
	#[Override]
	public function runAsJobOwner(string $jobUuid, callable $work): mixed {
		return $this->jobOwnerImpersonator->runAsOwner(objectId: $jobUuid, work: $work);
	}//end runAsJobOwner()

	/**
	 * Load an ExportJob record from OR by its UUID.
	 *
	 * Returns the job data as an array, or null when the record cannot be
	 * found (OR unavailable, or unknown UUID). Callers should treat null
	 * as a fatal-for-this-run condition.
	 *
	 * @param string $jobUuid ExportJob UUID.
	 *
	 * @return array<string, mixed>|null Job data, or null on failure.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 */
	#[Override]
	public function loadJob(string $jobUuid): ?array {
		try {
			$service = $this->findingObjectService();
			if ($service === null) {
				return null;
			}

			return self::jobDataOf(object: $service->find($jobUuid));
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Buildiq ExportJobService: loadJob failed for job ' . $jobUuid . ': ' . $e->getMessage()
			);
			return null;
		}//end try
	}//end loadJob()

	/**
	 * OpenRegister's ObjectService, when it is installed and can find by UUID.
	 *
	 * @return object|null The service, or null when it is absent or has no `find()`.
	 */
	private function findingObjectService(): ?object {
		if ($this->container->has('OCA\\OpenRegister\\Service\\ObjectService') === false) {
			return null;
		}

		$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
		if (method_exists($service, 'find') === true) {
			return $service;
		}

		return null;
	}//end findingObjectService()

	/**
	 * The job data of what `find()` returned: the array itself (some OR
	 * versions), or the entity's `getObject()` array.
	 *
	 * @param mixed $object What ObjectService::find() returned.
	 *
	 * @return array<string, mixed>|null The job data, or null when there is none.
	 */
	private static function jobDataOf(mixed $object): ?array {
		// The object test comes first: method_exists() throws a TypeError on an array.
		if (is_object($object) === true && method_exists($object, 'getObject') === true) {
			$object = ($object->getObject() ?? []);
		}

		if (is_array($object) === true) {
			return $object;
		}

		return null;
	}//end jobDataOf()

	/**
	 * Generate a UUIDv4.
	 *
	 * Delegates to {@see UuidV4}, which carries the #104 history.
	 *
	 * @return string UUIDv4 in canonical 8-4-4-4-12 form.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
	 */
	public function uuid4(): string {
		return $this->uuids->generate();
	}//end uuid4()
}//end class
