<?php

/**
 * Buildiq Job Owner Impersonator
 *
 * Impersonates an OR object's OWNER on the current session for the
 * duration of a piece of work — the fleet-wide pattern for background jobs
 * that must drive an OR write requiring an acting-user context, mirroring
 * hermiq's ScheduleService::runAgentAsOwner().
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-38
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs a unit of work impersonating the OWNER of an OR object.
 *
 * Background jobs (Nextcloud `QueuedJob`/`TimedJob`) run with NO HTTP
 * session. When such a job needs to drive an OR write that is gated on the
 * acting user (e.g. OR's TransitionEngine + PermissionHandler RBAC check),
 * the caller has no session user to present and the write fails closed for
 * an anonymous caller — see {@see ExportJobService::transitionJob()} (#105)
 * for the concrete case this class was extracted to serve.
 *
 * `ObjectService::saveObject()` already stamps an OR object's `owner`
 * field with the creating user's UID at save-time
 * (`applyOwnerAttribution()`), and OR's `PermissionHandler` grants an
 * object's owner full access to their own object regardless of the
 * schema's group-based authorization rules. So resolving that owner and
 * impersonating them for the duration of the background job's write lets
 * the write succeed without relaxing the schema's authorization for any
 * other caller.
 *
 * Extracted into its own class (rather than living inline in
 * ExportJobService) purely to keep ExportJobService's own class complexity
 * under the project's PHPMD threshold — the impersonation concern is
 * self-contained and has no other coupling to ExportJobService's PAT/queue
 * responsibilities.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-38
 */
class JobOwnerImpersonator {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Container — used to lazily fetch the OR ObjectService.
	 * @param IUserSession $userSession Session impersonated for the duration of the work.
	 * @param IUserManager $userManager Resolves the owner UID to an IUser.
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct(
		private ContainerInterface $container,
		private IUserSession $userSession,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resolve the OR object's owner, impersonate them for the duration of
	 * `$work`, then ALWAYS restore the pre-impersonation session user —
	 * success, failure, or thrown exception (hermiq
	 * ScheduleService::runAgentAsOwner precedent).
	 *
	 * When the owner cannot be resolved (missing owner, deleted user, OR
	 * unavailable, etc.) `$work` still runs, just without impersonation —
	 * this helper never turns a resolution failure into a hard error; the
	 * downstream OR call is left to fail (or succeed, e.g. if a session
	 * user is already active) on its own terms.
	 *
	 * @param string $objectId OR object id/uuid/slug whose owner should be impersonated.
	 * @param callable $work Zero-argument callback to run while impersonating.
	 *
	 * @return mixed Whatever `$work` returns.
	 *
	 * @throws \Throwable Whatever `$work` throws — propagated after the
	 *                    session user is restored.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-38
	 */
	public function runAsOwner(string $objectId, callable $work): mixed {
		[$priorUser, $impersonating] = $this->impersonate(objectId: $objectId);

		try {
			return $work();
		} finally {
			// ALWAYS restore — a background-job process can be reused
			// across multiple queued jobs, so leaking an impersonated
			// identity forward would misattribute the NEXT job's actions.
			if ($impersonating === true) {
				$this->userSession->setUser($priorUser);
			}
		}
	}//end runAsOwner()

	/**
	 * Resolve the object's owner and swap the session user, if possible.
	 *
	 * Best-effort: any failure to resolve the object, its owner, or the
	 * corresponding IUser is logged and treated as "do not impersonate".
	 *
	 * @param string $objectId OR object id/uuid/slug.
	 *
	 * @return array{0: ?\OCP\IUser, 1: bool} Tuple of [priorSessionUser,
	 *                                        didImpersonate].
	 */
	private function impersonate(string $objectId): array {
		try {
			$user = $this->ownerUser(objectId: $objectId);
			if ($user === null) {
				return [null, false];
			}

			$priorUser = $this->userSession->getUser();
			$this->userSession->setUser($user);

			return [$priorUser, true];
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Buildiq: owner impersonation lookup failed for object '
				. $objectId . ': ' . $e->getMessage()
			);
			return [null, false];
		}//end try
	}//end impersonate()

	/**
	 * The Nextcloud user who owns the object, or null when it has none.
	 *
	 * A missing owner or an owner that no longer resolves is logged.
	 *
	 * @param string $objectId OR object id/uuid/slug.
	 *
	 * @return \OCP\IUser|null The owner, or null.
	 */
	private function ownerUser(string $objectId): ?\OCP\IUser {
		$ownerUid = $this->ownerUid(objectId: $objectId);
		if ($ownerUid === null) {
			return null;
		}

		$user = $this->userManager->get($ownerUid);
		if ($user === null) {
			$this->logger->warning(
				'Buildiq: object ' . $objectId . ' owner "' . $ownerUid . '" '
				. 'no longer resolves to a Nextcloud user — cannot impersonate.'
			);
		}

		return $user;
	}//end ownerUser()

	/**
	 * The uid recorded as the object's owner, or null when there is none.
	 *
	 * @param string $objectId OR object id/uuid/slug.
	 *
	 * @return string|null The owner uid, or null.
	 */
	private function ownerUid(string $objectId): ?string {
		$object = $this->findObject(objectId: $objectId);
		if ($object === null) {
			return null;
		}

		// NOTE: no `method_exists($object, 'getOwner')` guard here —
		// unlike getObject()/find(), `getOwner()` is NOT a declared
		// method on ObjectEntity (real OR class or the test stub); it
		// only resolves via NC Entity's magic __call(), which
		// method_exists() cannot see (it returns false for magic-only
		// accessors). Calling it directly is safe: the surrounding
		// try/catch handles the (unexpected) case where $object isn't
		// an Entity that supports it.
		$ownerUid = $object->getOwner();
		if ($ownerUid === null || $ownerUid === '') {
			$this->logger->warning(
				'Buildiq: object ' . $objectId . ' has no recorded owner — '
				. 'cannot impersonate for this background-job write.'
			);
			return null;
		}

		return $ownerUid;
	}//end ownerUid()

	/**
	 * Read the object through OpenRegister without RBAC, or null when OR is absent.
	 *
	 * @param string $objectId OR object id/uuid/slug.
	 *
	 * @return mixed The object entity, or null.
	 */
	private function findObject(string $objectId): mixed {
		// ADR-083 rule 1: the availability check spelled in the idiom the
		// fleet recognises. Not a behaviour change — NC's
		// `SimpleContainer::has()` IS `isset(...) || class_exists($id)`
		// (server/lib/private/AppFramework/Utility/SimpleContainer.php:50).
		$service = null;
		if (class_exists('\OCA\OpenRegister\Service\ObjectService') === true) {
			$service = $this->container->get('OCA\\OpenRegister\\Service\\ObjectService');
		}

		if ($service === null || method_exists($service, 'find') === false) {
			return null;
		}

		// ⚠️ RBAC IS DELIBERATELY OFF FOR THIS ONE READ, AND ONLY THIS ONE.
		//
		// This lookup exists to discover WHO to impersonate, so it
		// necessarily runs BEFORE the impersonation — the caller is still
		// the background job's session, which is nobody. An RBAC-checked
		// read is therefore evaluated as `Anonymous` and refused by any
		// schema that does not grant anonymous `read`:
		//
		//   Buildiq: owner impersonation lookup failed for object <uuid>:
		//   User 'Anonymous' does not have permission to 'read' objects in
		//   schema 'Export Job'
		//
		// That is a chicken-and-egg, not a permission decision: you cannot
		// read the object to learn its owner without already being someone.
		// Observed live and in CI — every export sat at `status: queued`
		// because the `start` transition could not fire, and the `fail`
		// transition that should have recorded why was refused for the same
		// reason, so the job never even reached `failed`.
		//
		// Why this is safe rather than a hole:
		//   * the id is not user input — it is the argument the pipeline
		//     itself enqueued for a job it created;
		//   * exactly ONE field is consumed from the result, `getOwner()`;
		//   * the outcome is strictly MORE restrictive, not less: the work
		//     then runs AS that owner, and every write inside `$work` is
		//     RBAC-checked against them. Failing this lookup does not deny
		//     the write — it runs the job as Anonymous instead, which is
		//     the weaker identity.
		//
		// `_multitenancy` is off for the same structural reason: a
		// session-less job has no organisation context to scope by.
		return $service->find($objectId, _rbac: false, _multitenancy: false);
	}//end findObject()
}//end class
