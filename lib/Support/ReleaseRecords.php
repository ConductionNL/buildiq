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
		$version = $this->objectService->find(
			id: $versionUuid,
			options: new ObjectFindOptions(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
			)
		);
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
	 * @param array<string,mixed> $versionData The version data from {@see version()}.
	 * @param string              $versionUuid The version uuid.
	 * @param ReleaseRequest|null $request     Who releases it and their notes, stamped on the version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function publish(array $versionData, string $versionUuid, ?ReleaseRequest $request = null): void {
		$versionData['status'] = 'published';
		$this->saveVersion(versionData: ($request ?? new ReleaseRequest())->applyTo(versionData: $versionData), versionUuid: $versionUuid);
	}//end publish()

	/**
	 * Point the application's production version at a version.
	 *
	 * @param array<string,mixed> $applicationData The application data from {@see application()}.
	 * @param string              $applicationUuid The application uuid.
	 * @param string              $versionUuid     The new production version.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/application-versions/spec.md
	 */
	public function pointProductionAt(array $applicationData, string $applicationUuid, string $versionUuid): void {
		unset($applicationData['@self']);
		$applicationData['productionVersion'] = $versionUuid;
		$this->objectService->saveObject(
			object: $applicationData,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(
					register: ApplicationVersionServiceInterface::REGISTER_SLUG,
					schema: ApplicationVersionServiceInterface::APPLICATION_SCHEMA
				),
				uuid: $applicationUuid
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

		$previous = $this->objectService->find(
			id: $previousProduction,
			options: new ObjectFindOptions(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
			)
		);
		if ($previous === null) {
			return null;
		}

		$previousData = ObjectRecord::toArray(object: $previous);
		if ((string)($previousData['status'] ?? '') !== 'published') {
			return null;
		}

		unset($previousData['@self']);
		$previousData['status'] = 'archived';
		$this->saveVersion(versionData: $previousData, versionUuid: $previousProduction);

		return $previousProduction;
	}//end archivePrevious()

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
