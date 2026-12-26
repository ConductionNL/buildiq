<?php

/**
 * Release Records
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The reads and writes of the application and version records a release
 * touches: load both, publish the version, move the production pointer and
 * archive the version that was in production.
 *
 * @category Support
 * @package  OCA\Buildiq\Support
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/application-versions/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use RuntimeException;

/**
 * Record access for one release.
 *
 * @spec openspec/specs/application-versions/spec.md
 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
 */
final class ReleaseRecords {

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService The OpenRegister object service.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function __construct(private readonly ObjectServiceInterface $objectService) {
	}//end __construct()

	/**
	 * Load the application a release belongs to.
	 *
	 * @param string $applicationUuid The application uuid.
	 *
	 * @return array<string,mixed> The application data, `@self` included.
	 *
	 * @throws RuntimeException When the application does not exist.
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function application(string $applicationUuid): array {
		$application = $this->objectService->find(
			id: $applicationUuid,
			options: new ObjectFindOptions(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
			)
		);
		if ($application === null) {
			throw new RuntimeException(message: sprintf('Application %s does not exist.', $applicationUuid));
		}

		return ObjectRecord::toArray(object: $application);
	}//end application()

	/**
	 * Load the version a release publishes, without its `@self` block.
	 *
	 * @param string $versionUuid The version uuid.
	 *
	 * @return array<string,mixed> The version data.
	 *
	 * @throws RuntimeException When the version does not exist.
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function version(string $versionUuid): array {
		$version = $this->findVersion(versionUuid: $versionUuid);
		if ($version === null) {
			throw new RuntimeException(message: sprintf('ApplicationVersion %s does not exist.', $versionUuid));
		}

		$versionData = ObjectRecord::toArray(object: $version);
		unset($versionData['@self']);

		return $versionData;
	}//end version()

	/**
	 * Publish a version (draft to published), which fires its lifecycle.
	 *
	 * @param array{uuid: string, data: array<string,mixed>} $version The version uuid and its data from {@see version()}.
	 * @param ReleaseRequest|null                           $request Who releases it and their notes, stamped on the version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function publish(array $version, ?ReleaseRequest $request = null): void {
		$versionData = $version['data'];
		$versionData['status'] = 'published';
		$this->saveVersion(versionData: ($request ?? new ReleaseRequest())->applyTo(versionData: $versionData), versionUuid: $version['uuid']);
	}//end publish()

	/**
	 * Point the application's production version at a version.
	 *
	 * @param array{uuid: string, data: array<string,mixed>} $application The application uuid and its data from {@see application()}.
	 * @param string                                         $versionUuid The new production version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function pointProductionAt(array $application, string $versionUuid): void {
		$applicationData = $application['data'];
		unset($applicationData['@self']);
		$applicationData['productionVersion'] = $versionUuid;
		$this->objectService->saveObject(
			object: $applicationData,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
					register: ApplicationVersionServiceInterface::REGISTER_SLUG,
					schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
				),
				uuid: $application['uuid']
			)
		);
	}//end pointProductionAt()

	/**
	 * Archive the previous production version when it is published and not the released one.
	 *
	 * Only a `published` version can transition to `archived`, so a draft
	 * ex-production is left as a draft.
	 *
	 * @param string $previousProduction The previous production version uuid, or ''.
	 * @param string $versionUuid        The version being released.
	 *
	 * @return string|null The archived version uuid, or null when none was archived.
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function archivePrevious(string $previousProduction, string $versionUuid): ?string {
		if ($previousProduction === '' || $previousProduction === $versionUuid) {
			return null;
		}

		$previousData = $this->publishedVersion(versionUuid: $previousProduction);
		if ($previousData === null) {
			return null;
		}

		$previousData['status'] = 'archived';
		$this->saveVersion(versionData: $previousData, versionUuid: $previousProduction);

		return $previousProduction;
	}//end archivePrevious()

	/**
	 * Load a version without its `@self` block when it exists and is published.
	 *
	 * @param string $versionUuid The version uuid.
	 *
	 * @return array<string,mixed>|null The version data, or null when it is missing or not published.
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	private function publishedVersion(string $versionUuid): ?array {
		$version = $this->findVersion(versionUuid: $versionUuid);
		if ($version === null) {
			return null;
		}

		$versionData = ObjectRecord::toArray(object: $version);
		if ((string)($versionData['status'] ?? '') !== 'published') {
			return null;
		}

		unset($versionData['@self']);

		return $versionData;
	}//end publishedVersion()

	/**
	 * Find a version record by uuid.
	 *
	 * @param string $versionUuid The version uuid.
	 *
	 * @return mixed The stored object, or null when it does not exist.
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	private function findVersion(string $versionUuid): mixed {
		return $this->objectService->find(
			id: $versionUuid,
			options: new ObjectFindOptions(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
			)
		);
	}//end findVersion()

	/**
	 * Save a version record under its uuid.
	 *
	 * @param array<string,mixed> $versionData The version data.
	 * @param string              $versionUuid The version uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	private function saveVersion(array $versionData, string $versionUuid): void {
		$this->objectService->saveObject(
			object: $versionData,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
					register: ApplicationVersionServiceInterface::REGISTER_SLUG,
					schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
				),
				uuid: $versionUuid
			)
		);
	}//end saveVersion()
}//end class
