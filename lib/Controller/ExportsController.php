<?php

/**
 * Buildiq Exports Controller
 *
 * Thin controller: queues an ExportJob and streams the resulting ZIP.
 * Standard CRUD on ExportJob (list/get for polling) goes through OR REST
 * per ADR-022 — this controller deliberately omits those.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-34
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ExportArchiveStoreInterface;
use OCA\Buildiq\Kernel\Contracts\ExportJobServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ServerBundleWriterInterface;
use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use OCA\Buildiq\Support\SlugSearch;

/**
 * Controller for the Buildiq export pipeline.
 *
 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-7.2
 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-5.2
 */
class ExportsController extends Controller {

	/**
	 * The canonical slug of Buildiq's own register, which is not what a read uses.
	 *
	 * This app's repair step renames the register from `openbuild` per instance,
	 * so both names are live across the estate on any given day. This is the name
	 * asked ABOUT; the name to read with comes back from
	 * {@see \OCA\OpenRegister\Contract\RegisterSlugResolverInterface}.
	 *
	 * @var string
	 */
	private const CANONICAL_REGISTER = 'buildiq';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request Request.
	 * @param ExportJobServiceInterface $exportJobService Job-orchestration service.
	 * @param IUserSession $userSession Current user session.
	 * @param ContainerInterface $container Container for optional OR services.
	 * @param LoggerInterface $logger Logger.
	 * @param IGroupManager $groupManager Group membership resolver (RBAC, issue #158).
	 * @param ExportArchiveStoreInterface|null $archives The archives kept in app data, for a download on another server (REQ-PLAT-010).
	 * @param AppOrganisationGuard|null $organisationGuard Hides another organisation's scoped app; without it a scoped app is hidden from everyone.
	 */
	public function __construct(
		IRequest $request,
		private ExportJobServiceInterface $exportJobService,
		private IUserSession $userSession,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private IGroupManager $groupManager,
		private ?ExportArchiveStoreInterface $archives = null,
		private ?AppOrganisationGuard $organisationGuard = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Whether the caller may see this Application at all; without the guard a
	 * scoped app is hidden from everyone (REQ-BQOS-002).
	 *
	 * @param array<string, mixed> $application The Application.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared() is a pure scope check with no collaborators.
	 */
	private function visibleToOrganisation(array $application): bool {
		if (AppOrganisationGuard::isShared(application: $application) === true) {
			return true;
		}

		return $this->organisationGuard?->canSee(application: $application, user: $this->userSession->getUser()) === true;
	}//end visibleToOrganisation()

	/**
	 * Which slug Buildiq's own register answers to on THIS instance.
	 *
	 * Both reads below used to name `buildiq` as the FIRST POSITIONAL argument
	 * to `searchObjectsBySlug()`, which is register position with no
	 * `register:` label anywhere on the line, so
	 * {@see \OCA\Buildiq\Tests\Unit\Support\RegisterSlugPinTest} could not see
	 * them. The guard's patterns are widened in the same change that fixes them.
	 *
	 * Resolved through the container rather than the constructor for the same
	 * reason `ObjectService` is: OpenRegister is an optional dependency, and a
	 * constructor argument would make this controller unconstructable on an
	 * instance without it.
	 *
	 * @return string|null The slug to read with, or null when this app's register
	 *                     is not on this instance under any slug it has answered to.
	 */
	private function ownRegisterSlug(): ?string {
		try {
			if (interface_exists('\OCA\OpenRegister\Contract\RegisterSlugResolverInterface') === false) {
				return null;
			}

			$resolver = $this->container->get(RegisterSlugResolverInterface::class);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq ExportsController: could not obtain the register-slug resolver, so this app\'s own '
				. 'register cannot be named here: ' . $e->getMessage()
			);
			return null;
		}

		$resolution = $resolver->resolve(canonical: self::CANONICAL_REGISTER);
		if ($resolution->isResolved() === false) {
			$this->logger->warning(
				'Buildiq ExportsController: this app\'s own register is not on this instance under any of its '
				. 'known slugs (' . implode(', ', $resolution->candidates) . ').'
			);
			return null;
		}

		return $resolution->slug;
	}//end ownRegisterSlug()

	/**
	 * Authorize the caller for an action on a given source Application slug.
	 *
	 * IDOR / ADR-005 Rule 3 guard: `#[NoAdminRequired]` makes the route
	 * reachable to any authenticated user; we MUST then prove the caller
	 * holds at least viewer permission on the specific Application before
	 * acting on it (otherwise any authed user can export anyone's app by
	 * guessing its slug — issue #158).
	 *
	 * Checks (in order):
	 *   1. Caller is authenticated.
	 *   2. Application exists in OR, and is not another organisation's
	 *      scoped app (REQ-BQOS-002; admins included).
	 *   3. Caller's UID appears in owners|editors|viewers, OR caller is an
	 *      NC admin (same bypass policy as ApplicationsController).
	 *
	 * @param string $applicationSlug Slug of the source Application.
	 *
	 * @return bool True when the caller is allowed.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function isAuthorisedForApplication(string $applicationSlug): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}

		$uid = $user->getUID();

		// NC admin bypass right after the organisation scope — same policy as
		// ApplicationsController (REQ-OBRBAC-006). An NC admin may export any
		// application of their organisation regardless
		// of whether the OR slug lookup resolves: wizard-built apps may not be
		// indexed by searchObjectsBySlug(), and returning false on an empty
		// lookup before the bypass wrongly 403s the owning admin.
		$isAdmin = $this->groupManager->isInGroup($uid, 'admin') === true;

		try {
			$app = $this->exportApplicationBySlug(applicationSlug: $applicationSlug);
		} catch (\Throwable $e) {
			$this->logger->debug('Buildiq export: authz lookup failed: ' . $e->getMessage());
			return $isAdmin;
		}

		// Organisation scope before any role, admins included: another
		// organisation's scoped app answers as an unknown one (REQ-BQOS-002).
		if ($app !== [] && $this->visibleToOrganisation(application: $app) === false) {
			return false;
		}

		if ($isAdmin === true) {
			return true;
		}

		try {
			if ($app === []) {
				return false;
			}

			// NC admin already short-circuited to true above; a non-admin who
			// is not in any role bucket is not authorised.
			return $this->uidHoldsAnyRole(app: $app, uid: $uid);
		} catch (\Throwable $e) {
			$this->logger->debug('Buildiq export: authz lookup failed: ' . $e->getMessage());
			return false;
		}//end try
	}//end isAuthorisedForApplication()

	/**
	 * The Application with this slug in the app's own register, or [] when it
	 * cannot be found or OpenRegister cannot answer.
	 *
	 * @param string $applicationSlug Application slug.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function exportApplicationBySlug(string $applicationSlug): array {
		// ADR-083 rule 1: state the availability check in the idiom the
		// fleet (and hydra gate-66) recognises. This is not a behaviour
		// change — NC's `SimpleContainer::has()` IS
		// `isset($this->container[$id]) || class_exists($id)`
		// (server/lib/private/AppFramework/Utility/SimpleContainer.php:50),
		// so the previous `container->has()` probe answered the same
		// question. Spelling it as class_exists() makes the optional reach
		// visible to a reader without routing the answer through the
		// container.
		$service = $this->slugSearchService();
		if ($service === null) {
			return [];
		}

		// Fails closed: this is the IDOR guard, so an unresolvable register denies.
		$registerSlug = $this->ownRegisterSlug();
		if ($registerSlug === null) {
			return [];
		}

		$apps = (new SlugSearch(register: $registerSlug, schema: 'built-app'))->run(objectService: $service, filters: ['slug' => $applicationSlug]);
		if (is_array($apps) === false || $apps === []) {
			return [];
		}

		// OpenRegister hands back ObjectEntity objects here. This used to read the
		// permissions only `if (is_array($app))` — which is never true — so every
		// non-admin fell through to an empty bucket list and was denied. The admin
		// bypass above masked it.
		return ObjectRecord::serialised(object: $apps[0]);
	}//end exportApplicationBySlug()

	/**
	 * OpenRegister's object service when it is installed and can search by slug.
	 *
	 * @return object|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function slugSearchService(): object|null {
		if (class_exists('\OCA\OpenRegister\Service\ObjectService') === false) {
			return null;
		}

		$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
		if (method_exists($service, 'searchObjectsBySlug') === false) {
			return null;
		}

		return $service;
	}//end slugSearchService()

	/**
	 * Whether the user is named in the owners, editors or viewers bucket, directly or through a group.
	 *
	 * @param array<string, mixed> $app The Application.
	 * @param string               $uid The user id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function uidHoldsAnyRole(array $app, string $uid): bool {
		$permissions = ($app['permissions'] ?? []);
		if (is_array($permissions) === false) {
			$permissions = [];
		}

		// Check all three role buckets: owners, editors, viewers.
		foreach (['owners', 'editors', 'viewers'] as $role) {
			$bucket = ($permissions[$role] ?? []);
			if (is_array($bucket) === true && $this->bucketNamesUid(bucket: $bucket, uid: $uid) === true) {
				return true;
			}
		}

		return false;
	}//end uidHoldsAnyRole()

	/**
	 * Whether a role bucket names the user, as `user:<uid>`, `group:<gid>` or a bare group id.
	 *
	 * @param array<mixed> $bucket The role bucket.
	 * @param string       $uid    The user id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function bucketNamesUid(array $bucket, string $uid): bool {
		foreach ($bucket as $principal) {
			if (is_string($principal) === true && $principal !== '' && $this->principalNamesUid(principal: $principal, uid: $uid) === true) {
				return true;
			}
		}

		return false;
	}//end bucketNamesUid()

	/**
	 * Whether one non-empty principal names the user.
	 *
	 * @param string $principal The principal entry.
	 * @param string $uid       The user id.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
	 */
	private function principalNamesUid(string $principal, string $uid): bool {
		if (str_starts_with($principal, 'user:') === true) {
			return substr($principal, 5) === $uid;
		}

		// Back-compat / group: prefix.
		$gid = $principal;
		if (str_starts_with($principal, 'group:') === true) {
			$gid = substr($principal, 6);
		}

		return $gid !== '' && $this->groupManager->isInGroup($uid, $gid) === true;
	}//end principalNamesUid()

	/**
	 * Authorize the caller for an ExportJob UUID.
	 *
	 * Looks up the ExportJob record and verifies the persisted `requestedBy`
	 * field (fallback `@self.owner`) matches the calling user's UID, or the
	 * caller is an NC admin. Existence alone is not sufficient authorisation
	 * (IDOR, issue #158), and an admin is not authorised for a job that does
	 * not exist (or was deleted): that stays a 404 like any unknown UUID.
	 *
	 * @param string $jobUuid ExportJob UUID.
	 *
	 * @return bool True when the caller is allowed.
	 */
	private function isAuthorisedForJob(string $jobUuid): bool {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return false;
		}

		$job = $this->findJob(jobUuid: $jobUuid);
		if ($job === null) {
			return false;
		}

		$uid = $user->getUID();

		// NC admin bypass, for a job that exists.
		if ($this->groupManager->isInGroup($uid, 'admin') === true) {
			return true;
		}

		// Read the requester identity actually persisted on the record
		// (`requestedBy`, set by ExportJobService::queue), falling back to the
		// OR owner. A job queued without a resolvable requester stores '' (not
		// null), so coalesce on emptiness and let the `@self.owner` fallback
		// fire (harden-rules-authz-and-audit-parity, L8).
		$requestedBy = (string)($job['requestedBy'] ?? '');
		if ($requestedBy === '') {
			$requestedBy = (string)($job['@self']['owner'] ?? '');
		}

		return $requestedBy !== '' && $requestedBy === $uid;
	}//end isAuthorisedForJob()

	/**
	 * The ExportJob record as an array, or null when it does not exist or
	 * OpenRegister cannot be asked.
	 *
	 * @param string $jobUuid ExportJob UUID.
	 *
	 * @return array<string,mixed>|null
	 */
	private function findJob(string $jobUuid): ?array {
		try {
			// See isAuthorisedForApplication() for why this is class_exists()
			// and not container->has() — same question, stated in the idiom
			// ADR-083 rule 1 recognises.
			if (class_exists('\OCA\OpenRegister\Service\ObjectService') === false) {
				return null;
			}

			$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
			if (method_exists($service, 'find') === false) {
				return null;
			}

			$found = $service->find($jobUuid);
			if ($found === null) {
				return null;
			}

			if (is_array($found) === true) {
				return $found;
			}

			if (method_exists($found, 'jsonSerialize') === true) {
				return (array)$found->jsonSerialize();
			}

			return (array)$found;
		} catch (\Throwable $e) {
			$this->logger->debug('Buildiq export: job lookup failed: ' . $e->getMessage());
			return null;
		}//end try
	}//end findJob()

	/**
	 * Resolve an Application's UUID from its slug.
	 *
	 * The ExportJob record needs the UUID, and the client does not send one. Taking it
	 * from the same slug lookup the authorisation check uses means a queued job can
	 * never name an application other than the one the caller was cleared for.
	 *
	 * @param string $applicationSlug Application slug.
	 *
	 * @return string The UUID, or '' when the slug does not resolve.
	 *
	 * @spec openspec/changes/archive/2026-11-24-export-github-broker/tasks.md#task-9-fix-the-unpersistable-export-job
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveApplicationUuid(string $applicationSlug): string {
		try {
			return $this->applicationUuidOf(applicationSlug: $applicationSlug);
		} catch (\Throwable $e) {
			$this->logger->warning('Buildiq export: could not resolve application UUID: ' . $e->getMessage());
			return '';
		}
	}//end resolveApplicationUuid()

	/**
	 * The UUID of the application the slug names, or '' when the lookup is unavailable or finds nothing.
	 *
	 * @param string $applicationSlug Application slug.
	 *
	 * @return string
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function applicationUuidOf(string $applicationSlug): string {
		$service = $this->slugSearchService();
		if ($service === null) {
			return '';
		}

		$apps = $this->findBuiltApps(service: $service, applicationSlug: $applicationSlug);
		if ($apps === null) {
			return '';
		}

		return self::objectUuid(app: ObjectRecord::serialised(object: $apps[0]));
	}//end applicationUuidOf()

	/**
	 * The built apps the slug names, or null when the register is unknown or nothing matches.
	 *
	 * `ownRegisterSlug()` logs why at warning, so the ways of arriving at null stay distinguishable in the log.
	 *
	 * @param object $service         OpenRegister's object service.
	 * @param string $applicationSlug Application slug.
	 *
	 * @return array<int,mixed>|null
	 */
	private function findBuiltApps(object $service, string $applicationSlug): ?array {
		$registerSlug = $this->ownRegisterSlug();
		if ($registerSlug === null) {
			return null;
		}

		$apps = (new SlugSearch(register: $registerSlug, schema: 'built-app'))->run(
			objectService: $service,
			filters: ['slug' => $applicationSlug]
		);

		return (is_array($apps) === true && $apps !== []) ? $apps : null;
	}//end findBuiltApps()

	/**
	 * The object id of a serialised OpenRegister object ('' when it has none).
	 *
	 * OR serialises the id both at the top level and under `@self`.
	 *
	 * @param array<string,mixed> $app The serialised object.
	 *
	 * @return string
	 */
	private static function objectUuid(array $app): string {
		$uuid = ($app['id'] ?? ($app['@self']['id'] ?? ''));

		return (is_string($uuid) === true) ? $uuid : '';
	}//end objectUuid()

	/**
	 * Validate the submit() request body.
	 *
	 * @param array<string,mixed> $body Decoded body params.
	 *
	 * @return JSONResponse|null JSONResponse on validation error, null on success.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
	 */
	private function validateSubmitBody(array $body): ?JSONResponse {
		$target  = $this->readStringField(body: $body, field: 'target', default: 'zip');
		$refusal = ($this->targetRefusal(target: $target)
			?? $this->versionRefusal(version: $this->readStringField(body: $body, field: 'applicationVersion', default: '')));
		if ($refusal !== null) {
			return $refusal;
		}

		if ($target === 'github') {
			return $this->validateGithubFields(body: $body);
		}

		return null;
	}//end validateSubmitBody()

	/**
	 * A 422 for a target that is not zip, server or github.
	 *
	 * @param string $target The requested target.
	 *
	 * @return JSONResponse|null The refusal, or null when the target is valid.
	 */
	private function targetRefusal(string $target): ?JSONResponse {
		if (in_array($target, ['zip', 'server', 'github'], true) === true) {
			return null;
		}

		return $this->unprocessable(message: 'Invalid target: must be zip, server or github.');
	}//end targetRefusal()

	/**
	 * A 422 for an applicationVersion that is missing or not a semver.
	 *
	 * @param string $version The requested application version.
	 *
	 * @return JSONResponse|null The refusal, or null when the version is valid.
	 */
	private function versionRefusal(string $version): ?JSONResponse {
		if ($version === '') {
			return $this->unprocessable(message: 'applicationVersion is required.');
		}

		// AND IT HAS TO BE A SEMVER, NOT JUST NON-EMPTY.
		//
		// `exportJob.applicationVersion` is declared in openbuild_register.json as
		// `pattern: ^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$` ("Semver of the Application
		// version being exported"), and ExportDialog.vue duly sends a semver
		// (`form.version.value`, defaulting to '0.1.0').
		//
		// Nothing checked it here, so any other string sailed through validation
		// and only failed three layers down, where OpenRegister refused the
		// record and ExportJobService::queue() rethrew as a RuntimeException.
		// That surfaces to the caller as a bare HTTP 500, logged as: "Buildiq
		// export submit failed: Could not record the export job: Property
		// 'applicationVersion' should match pattern
		// '^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$' but 'production' does not."
		//
		// A malformed client field is a 4xx by definition — the server did not
		// fail, the request was wrong — and a 500 also loses the one thing the
		// caller needs, which is WHICH field to correct. `target` was already
		// validated exactly this way one block up; `applicationVersion` simply
		// never got the same treatment.
		//
		// The pattern is repeated here rather than read from the schema on
		// purpose: this is a request-shape guard on the way IN, and it must
		// hold even when the register has not been imported yet (in which case
		// the schema lookup that would supply it is itself unavailable).
		if (preg_match('/^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$/', $version) !== 1) {
			return $this->unprocessable(
				message: 'applicationVersion must be a semver (e.g. 1.0.0), not a version slug. Received: ' . $version
			);
		}

		return null;
	}//end versionRefusal()

	/**
	 * A 422 response carrying one error message.
	 *
	 * @param string $message The error message.
	 *
	 * @return JSONResponse The response.
	 */
	private function unprocessable(string $message): JSONResponse {
		return new JSONResponse(['error' => $message], Http::STATUS_UNPROCESSABLE_ENTITY);
	}//end unprocessable()

	/**
	 * Validate the GitHub-specific required fields.
	 *
	 * @param array<string,mixed> $body Decoded body params.
	 *
	 * @return JSONResponse|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-34
	 */
	private function validateGithubFields(array $body): ?JSONResponse {
		$org = $this->readStringField(body: $body, field: 'githubOrg', default: '');
		$repo = $this->readStringField(body: $body, field: 'githubRepo', default: '');
		if ($org === '' || $repo === '') {
			return new JSONResponse(
				['error' => 'githubOrg and githubRepo are required for target=github.'],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		return null;
	}//end validateGithubFields()

	/**
	 * Pull a string field from the request body with a default.
	 *
	 * @param array<string,mixed> $body Body.
	 * @param string $field Field name.
	 * @param string $default Default when missing/non-string.
	 *
	 * @return string
	 */
	private function readStringField(array $body, string $field, string $default): string {
		if (is_string($body[$field] ?? null) === true) {
			return (string)$body[$field];
		}

		return $default;
	}//end readStringField()

	/**
	 * Queue an export of an Application version.
	 *
	 * @param string $slug Application slug.
	 *
	 * @return JSONResponse 202 Accepted with `{ uuid }` on success.
	 *
	 * State-changing POST: `#[NoCSRFRequired]` is DELIBERATELY NOT applied here.
	 * The SPA posts via `@nextcloud/axios`, which attaches the `requesttoken`
	 * header automatically, so the CSRF check costs the legitimate caller nothing
	 * while blocking a forged cross-site POST that could queue an export on behalf
	 * of an authenticated user. The body no longer carries a PAT (it names a broker
	 * credential instead), but it can still push a repository into existence under
	 * the user's GitHub identity, so it stays CSRF-protected.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 * @spec openspec/changes/archive/2026-11-12-openbuild-export-csrf-hardening/tasks.md#task-1.1
	 */
	#[NoAdminRequired]
	public function submit(string $slug): JSONResponse {
		// ADR-005 Rule 3 guard: per-object authorization on a #[NoAdminRequired]
		// endpoint. Without this any authed user could POST to any slug.
		if ($this->isAuthorisedForApplication(applicationSlug: $slug) === false) {
			return new JSONResponse(
				['error' => 'Forbidden.'],
				Http::STATUS_FORBIDDEN
			);
		}

		$body = $this->request->getParams();
		$validationError = $this->validateSubmitBody(body: $body);
		if ($validationError !== null) {
			return $validationError;
		}

		// No secret is accepted here any more. A rejected legacy client may still
		// send `githubPat`; drop it defensively so it can never reach a log or the
		// job record. The push path authenticates via `githubCredentialId` (a broker
		// credential UUID) carried in the body and validated by the broker.
		unset($body['githubPat']);

		// Resolve applicationUuid from the slug SERVER-SIDE.
		//
		// Pre-existing bug: ExportDialog.vue never sent `applicationUuid`, but
		// ExportJobService::queue() reads it straight off the payload — so it persisted
		// as '', OR rejected the record ("Property 'applicationUuid' should match format
		// 'uuid'"), and queue() logged the failure and returned a job UUID anyway. The
		// caller got a cheerful 202 for an export that had not been recorded and would
		// never run.
		//
		// Resolving it here rather than adding the field to the dialog is also the safer
		// shape: the slug is already the authorisation subject just checked above, so
		// taking the UUID from the same lookup means the record cannot name a different
		// application than the one the caller was authorised for.
		$applicationUuid = $this->resolveApplicationUuid(applicationSlug: $slug);
		if ($applicationUuid === '') {
			return new JSONResponse(
				['error' => 'Unknown application: ' . $slug],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		$body['applicationUuid'] = $applicationUuid;

		// The queueing user's UID travels to the session-less background job so the
		// broker's ownership guard has an identity to check the credential against.
		$requestedBy = $this->requesterUid();

		return $this->queueExport(slug: $slug, body: $body, requestedBy: $requestedBy);
	}//end submit()

	/**
	 * The session user's UID, or null without a session user.
	 *
	 * @return string|null
	 */
	private function requesterUid(): string|null {
		$requestedBy = null;
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$requestedBy = $user->getUID();
		}

		return $requestedBy;
	}//end requesterUid()

	/**
	 * Queue the export job: 202 with its uuid, 422 on a refused payload, 500 on any other failure.
	 *
	 * @param string              $slug        The application slug.
	 * @param array<string,mixed> $body        The validated request body.
	 * @param string|null         $requestedBy The queueing user's UID.
	 *
	 * @return JSONResponse
	 */
	private function queueExport(string $slug, array $body, string|null $requestedBy): JSONResponse {
		try {
			$jobUuid = $this->exportJobService->queue(
				applicationSlug: $slug,
				payload: $body,
				requestedBy: $requestedBy
			);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(
				['error' => $e->getMessage()],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		} catch (\Throwable $e) {
			$this->logger->error('Buildiq export submit failed: ' . $e->getMessage());
			return new JSONResponse(
				['error' => 'Internal error queueing export.'],
				Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}

		return new JSONResponse(
			['uuid' => $jobUuid],
			Http::STATUS_ACCEPTED
		);
	}//end queueExport()

	/**
	 * What a server needs to run an exported app on its own.
	 *
	 * Read-only and not tied to an application: the versions come from the app
	 * template and the installed OpenRegister.
	 *
	 * @return JSONResponse `{nextcloud, openregister, php, database}` minimum versions.
	 *
	 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/specs/standalone-server-bundle/spec.md#requirement-the-export-offers-its-own-server-as-a-target-req-bqsd-001
	 */
	#[NoAdminRequired]
	public function serverRequirements(): JSONResponse {
		$writer = $this->container->get(ServerBundleWriterInterface::class);

		return new JSONResponse($writer->requirements());
	}//end serverRequirements()

	/**
	 * Run a queued export now instead of waiting for the next cron run.
	 *
	 * The export dialog calls this right after submit() and does not wait for
	 * the answer; it follows the job's status as before. The request itself
	 * runs the export, so it keeps going when the browser moves on.
	 *
	 * @param string $uuid ExportJob UUID.
	 *
	 * @return JSONResponse 200 `{started: true}` when this call ran it, 409 when it
	 *                      had already been picked up, 404 for an unknown or foreign job.
	 *
	 * State-changing POST, so CSRF stays on (the SPA sends the request token).
	 *
	 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-export-is-asynchronous-via-nextcloud-s-ijob
	 */
	#[NoAdminRequired]
	public function run(string $uuid): JSONResponse {
		if ($this->isAuthorisedForJob(jobUuid: $uuid) === false) {
			return new JSONResponse(['error' => 'Unknown export job.'], Http::STATUS_NOT_FOUND);
		}

		// A long export must not stop because the dialog closed or the tab moved on.
		ignore_user_abort(true);
		set_time_limit(0);

		try {
			$started = $this->exportJobService->runNow(jobUuid: $uuid);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq export run failed: ' . $e->getMessage());
			return new JSONResponse(['error' => 'The export could not be started.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if ($started === false) {
			return new JSONResponse(['started' => false], Http::STATUS_CONFLICT);
		}

		return new JSONResponse(['started' => true]);
	}//end run()

	/**
	 * Stream the ZIP for a completed ExportJob.
	 *
	 * @param string $uuid ExportJob UUID.
	 *
	 * @return Response 200 with the ZIP body, 410 Gone after expiry, 409 while the job
	 *                  is queued or running, 404 unknown.
	 *
	 * `#[NoCSRFRequired]` is INTENTIONAL here: this is a plain `<a href>`
	 * navigation download (idempotent GET, no state change), gated by
	 * `isAuthorisedForJob` with 404-masking of unauthorised job UUIDs. Do
	 * NOT remove this attribute in a future security sweep — a GET-only
	 * download link cannot carry the `requesttoken` header a CSRF check
	 * requires, and removing it would break the download link entirely.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
	 * @spec openspec/changes/archive/2026-11-12-openbuild-export-csrf-hardening/tasks.md#task-1.3
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function download(string $uuid): Response {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(['error' => 'Unauthenticated.'], Http::STATUS_UNAUTHORIZED);
		}

		if ($this->isAuthorisedForJob(jobUuid: $uuid) === false) {
			// Mask non-authorised as 404 to avoid revealing job UUIDs to
			// unauthorised callers (defence in depth on the IDOR vector).
			return new JSONResponse(['error' => 'Unknown export job.'], Http::STATUS_NOT_FOUND);
		}

		$resolved = $this->exportJobService->resolveDownload($uuid);
		if ($resolved !== null && $resolved['expired'] === true) {
			return new JSONResponse(['error' => 'Export has expired.'], Http::STATUS_GONE);
		}

		$body = $this->archiveBytes(resolved: $resolved, uuid: $uuid);
		if ($body === false) {
			if ($resolved === null) {
				// A job that has not produced its archive yet is not an unknown job.
				$status = (string)($this->findJob(jobUuid: $uuid)['status'] ?? '');
				if ($status === 'queued' || $status === 'running') {
					return new JSONResponse(['error' => 'Export is not ready yet.', 'status' => $status], Http::STATUS_CONFLICT);
				}

				return new JSONResponse(['error' => 'Unknown export job.'], Http::STATUS_NOT_FOUND);
			}

			return new JSONResponse(['error' => 'Unable to read export.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new DataDownloadResponse($body, self::downloadName(resolved: $resolved, uuid: $uuid), 'application/zip');
	}//end download()

	/**
	 * The file name the download carries: the staging file's own name, or the
	 * job's archive name when only app data holds it.
	 *
	 * @param array{path:string,expired:bool}|null $resolved The staging copy, if any.
	 * @param string                                $uuid     ExportJob UUID.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	private static function downloadName(?array $resolved, string $uuid): string {
		if ($resolved !== null) {
			return basename($resolved['path']);
		}

		return $uuid . '.zip';
	}//end downloadName()

	/**
	 * The bytes of a job's archive: this server's staging copy, or, when it is
	 * gone or unreadable, the copy kept in app data, which any web server can
	 * read (REQ-PLAT-010).
	 *
	 * @param array{path:string,expired:bool}|null $resolved The staging copy, if any.
	 * @param string                                $uuid     ExportJob UUID.
	 *
	 * @return string|false The archive, or false when neither copy is there.
	 *
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	private function archiveBytes(?array $resolved, string $uuid): string|false {
		if ($resolved !== null && is_readable($resolved['path']) === true) {
			$body = file_get_contents($resolved['path']);
			if ($body !== false) {
				return $body;
			}
		}

		return ($this->archives?->read(jobUuid: $uuid) ?? false);
	}//end archiveBytes()
}//end class
