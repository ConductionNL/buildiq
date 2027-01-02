<?php

/**
 * Buildiq Manifest Application Lookup
 *
 * Finds the Application a manifest request names by slug, and decides whether
 * the caller may see it by its organisation scope.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IUser;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Looks up an Application for the manifest resolver.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
 */
final class ManifestApplicationLookup {
	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OR object reads.
	 * @param RegisterMapper $registerMapper Resolves the Buildiq register id.
	 * @param SchemaMapper $schemaMapper Resolves the Application schema id.
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 * @param AppOrganisationGuard|null $organisationGuard Hides another organisation's scoped app; without it a scoped app is hidden from everyone.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
		private readonly ?AppOrganisationGuard $organisationGuard = null,
	) {
	}//end __construct()

	/**
	 * Whether the caller may see the Application at all, by its organisation scope.
	 *
	 * A shared app passes without a guard; a scoped one needs the guard to admit
	 * the caller, so a missing guard fails closed.
	 *
	 * @param array<string, mixed> $application The Application.
	 * @param IUser|null           $caller      The caller.
	 *
	 * @return bool True when the app is visible to the caller.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) AppOrganisationGuard::isShared is a pure check of the application array with no collaborators.
	 */
	public function visibleToCaller(array $application, ?IUser $caller): bool {
		if (AppOrganisationGuard::isShared(application: $application) === true) {
			return true;
		}

		return $this->organisationGuard?->canSee(application: $application, user: $caller) === true;
	}//end visibleToCaller()

	/**
	 * Find the Application by slug, as long as the caller may see it.
	 *
	 * Organisation scope comes before any role: another organisation's scoped app
	 * answers exactly as an unknown slug does (REQ-BQOS-002).
	 *
	 * @param string     $appSlug The virtual-app slug.
	 * @param IUser|null $caller  The caller.
	 *
	 * @return array<string, mixed>|null The Application, or null when it is unknown or not visible.
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	public function findVisibleApplication(string $appSlug, ?IUser $caller): ?array {
		$application = $this->findApplicationBySlug(appSlug: $appSlug);
		if ($application === null) {
			$this->logger->debug(
				'ManifestResolverService: Application not found for slug={slug}',
				['slug' => $appSlug]
			);
			return null;
		}

		if ($this->visibleToCaller(application: $application, caller: $caller) === false) {
			return null;
		}

		return $application;
	}//end findVisibleApplication()

	/**
	 * Look up the Application object by slug via OR's ObjectService.
	 *
	 * Uses searchObjects with register=openbuild, schema=application, slug={appSlug}.
	 * Returns the first normalised result or null on miss.
	 *
	 * @param string $appSlug The application slug.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findApplicationBySlug(string $appSlug): ?array {
		try {
			// Register and schema are read globally. The Application keeps OpenRegister's
			// organisation filter, so a `holder` app stays inside its organisation; its
			// versions are then read past that filter (REQ-BQOS-001, T10).
			$registerId = $this->registerMapper->find(ApplicationVersionService::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find('built-app', _multitenancy: false)->getId();

			$results = $this->objectService->searchObjects(
				query: [
					'@self' => [
						'register' => $registerId,
						'schema' => $schemaId,
					],
					'slug' => $appSlug,
				]
			);

			if (empty($results) === true) {
				return null;
			}

			return ObjectRecord::toArray(object: $results[0]);
		} catch (Throwable $e) {
			$this->logger->error(
				'ManifestResolverService: findApplicationBySlug failed for slug={slug}: {message}',
				['slug' => $appSlug, 'message' => $e->getMessage()]
			);
			return null;
		}//end try
	}//end findApplicationBySlug()
}//end class
