<?php

/**
 * Buildiq export access: who may export an Application and read its export job.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\SlugSearch;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCP\IGroupManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The per-object access checks of the export routes, split out of ExportsController.
 *
 * An Application is exportable by the caller when it is visible to the caller's
 * organisation and the caller holds an owner or editor role on it, or is an admin;
 * an export job is readable by whoever may export its Application.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 */
class ExportAccess {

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
	 * @param IUserSession              $userSession       Current user session.
	 * @param ContainerInterface        $container         Container for optional OR services.
	 * @param LoggerInterface           $logger            Logger.
	 * @param IGroupManager             $groupManager      Group membership resolver (RBAC, issue #158).
	 * @param AppOrganisationGuard|null $organisationGuard Hides another organisation's scoped app; without it a scoped app is hidden from everyone.
	 */
	public function __construct(
		private IUserSession $userSession,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private IGroupManager $groupManager,
		private ?AppOrganisationGuard $organisationGuard = null,
	) {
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
	public function isAuthorisedForApplication(string $applicationSlug): bool {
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
	public function isAuthorisedForJob(string $jobUuid): bool {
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
	public function findJob(string $jobUuid): ?array {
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
	public function resolveApplicationUuid(string $applicationSlug): string {
		try {
			if ($this->container->has('OCA\\OpenRegister\\Service\\ObjectService') === false) {
				return '';
			}

			$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
			if (method_exists($service, 'searchObjectsBySlug') === false) {
				return '';
			}

			// Returns '' — "the slug does not resolve" — which is this method's
			// existing not-found answer, and the caller already refuses to queue
			// an export on it. `ownRegisterSlug()` logs the reason at warning, so
			// the two ways of arriving at '' are distinguishable in the log even
			// though they are not in the return value.
			$registerSlug = $this->ownRegisterSlug();
			if ($registerSlug === null) {
				return '';
			}

			$apps = (new SlugSearch(register: $registerSlug, schema: 'built-app'))->run(
				objectService: $service,
				filters: ['slug' => $applicationSlug]
			);
			if (is_array($apps) === false || $apps === []) {
				return '';
			}

			$app = ObjectRecord::serialised(object: $apps[0]);

			// OR serialises the object id both at the top level and under `@self`.
			$uuid = ($app['id'] ?? ($app['@self']['id'] ?? ''));
			if (is_string($uuid) === false) {
				return '';
			}

			return $uuid;
		} catch (\Throwable $e) {
			$this->logger->warning('Buildiq export: could not resolve application UUID: ' . $e->getMessage());
			return '';
		}//end try
	}//end resolveApplicationUuid()
}//end class
