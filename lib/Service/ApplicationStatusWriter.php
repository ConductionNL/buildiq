<?php

/**
 * Buildiq Application Status Writer
 *
 * Writes an Application's new status, and after a publish onboards the app to the credential broker and gives its slug a route.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\VirtualAppCredentialRegistrarInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Saves the new status of an Application and onboards a freshly published one.
 *
 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
 */
final class ApplicationStatusWriter {
	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param ObjectServiceInterface $objectService OR object surface (route lookup and save)
	 * @param VirtualAppCredentialRegistrarInterface $credentialRegistrar Onboards a published credentials[]-declaring app to the broker
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly ObjectServiceInterface $objectService,
		private readonly VirtualAppCredentialRegistrarInterface $credentialRegistrar,
	) {
	}//end __construct()

	/**
	 * Save the new status and, when the app goes live, onboard it.
	 *
	 * @param array<string,mixed>                                $application The bare Application data, envelope stripped.
	 * @param array{appUuid: string, status: string, user: IUser} $change      The Application UUID, the new status and the caller.
	 *
	 * @return array<string,mixed> The saved Application.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function write(array $application, array $change): array {
		['appUuid' => $appUuid, 'status' => $status, 'user' => $user] = $change;
		$application['status'] = $status;
		$saved = $this->saveApplication(application: $application, appUuid: $appUuid);

		// On go-live, onboard the app to the credential broker when its
		// manifest declares credentials[]. Best-effort + never-throw: a
		// broker/Doriath hiccup must not fail the publish (see registrar).
		if ($status === 'published') {
			$this->goLive(application: $application, user: $user, appUuid: $appUuid);
		}

		return $saved;
	}//end write()

	/**
	 * Write an Application back under its uuid.
	 *
	 * @param array<string,mixed> $application The bare Application data, envelope stripped.
	 * @param string              $appUuid     The Application UUID.
	 *
	 * @return array<string,mixed> The saved object as an array.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function saveApplication(array $application, string $appUuid): array {
		$saved = $this->objectService->saveObject(
			object: $application,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
						register: VersionPromotionServiceInterface::REGISTER_SLUG,
						schema: VersionPromotionServiceInterface::APPLICATION_SCHEMA
					),
				uuid: $appUuid
			)
		);

		return ObjectRecord::toArray(object: $saved);
	}//end saveApplication()

	/**
	 * Onboard a published app to the credential broker and its route index.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param IUser               $user        The caller.
	 * @param string              $appUuid     The Application UUID.
	 *
	 * @return void
	 */
	private function goLive(array $application, IUser $user, string $appUuid): void {
		$slug = (string)($application['slug'] ?? '');
		if ($slug !== '') {
			$this->credentialRegistrar->onPublish(slug: $slug, caller: $user);
			$this->ensureBuiltAppRoute(slug: $slug, applicationUuid: $appUuid);
		}
	}//end run()

	/**
	 * Idempotently ensure a BuiltAppRoute index object exists for this slug.
	 *
	 * `ApplicationsController::getManifest` resolves a virtual-app slug to its
	 * Application UUID through this object — without it a published app is
	 * still unreachable by slug (404 `not_found` from the manifest/builder
	 * endpoints) even though its status says published. Only the app-creation
	 * WIZARD created this object (at creation time, atomically with going
	 * live); any app that starts as a draft and is published later — via the
	 * local-template, remote-registry, or GitHub-shop install paths — never
	 * got one. This closes that gap at the one place every publish path goes
	 * through: the explicit publish action itself.
	 *
	 * Best-effort + never-throw, matching {@see credentialRegistrar->onPublish()}
	 * immediately above this call — a routing hiccup must not fail the publish
	 * itself; the app is simply not reachable by slug until a retry succeeds.
	 *
	 * @param string $slug The application's kebab-case slug.
	 * @param string $applicationUuid The Application UUID the route should point at.
	 *
	 * @return void
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function ensureBuiltAppRoute(string $slug, string $applicationUuid): void {
		if ($this->routePointsAt(slug: $slug, applicationUuid: $applicationUuid) === true) {
			return;
		}

		try {
			$this->objectService->saveObject(
				object: ['slug' => $slug, 'applicationUuid' => $applicationUuid],
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: VersionPromotionServiceInterface::REGISTER_SLUG,
						schema: 'built-app-route'
					))
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: built-app-route upsert failed on publish for slug {slug}: {message}',
				['slug' => $slug, 'message' => $e->getMessage(), 'exception' => $e]
			);
		}
	}//end ensureBuiltAppRoute()

	/**
	 * Whether the slug already has a built-app route to this application.
	 *
	 * @param string $slug            The application's kebab-case slug.
	 * @param string $applicationUuid The Application UUID the route should point at.
	 *
	 * @return bool False when the route is missing, unreadable or points elsewhere.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function routePointsAt(string $slug, string $applicationUuid): bool {
		try {
			$existing = $this->objectService->find(
				id: $slug,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: 'built-app-route'
				)
			);

			return (string)(ObjectRecord::toArray(object: $existing)['applicationUuid'] ?? '') === $applicationUuid;
		} catch (Throwable $e) {
			// No existing route for this slug: the caller creates one.
			return false;
		}
	}//end routePointsAt()
}//end class
