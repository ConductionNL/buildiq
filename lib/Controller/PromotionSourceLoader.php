<?php

/**
 * Buildiq PromotionSourceLoader
 *
 * Loads the Application and ApplicationVersion a promotion acts on.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Loads the Application and ApplicationVersion a promotion acts on.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class PromotionSourceLoader {
	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OR object surface
	 * @param LoggerInterface        $logger        PSR logger
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Load the parent Application by UUID via OR's object service.
	 *
	 * `ObjectService::find()` throws when the object is not found rather than
	 * returning null, so without this catch the caller's `null` branch — the
	 * 404 — was unreachable and a missing Application became a 500.
	 *
	 * @param string $uuid Application UUID
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function loadApplication(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: Application {uuid} could not be loaded: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadApplication()

	/**
	 * Load an ApplicationVersion by UUID via OR's object service.
	 *
	 * Same shape as {@see loadApplication()}: `ObjectService::find()` throws
	 * on a miss rather than returning null, so the caller's 404 branch only
	 * becomes reachable once that is caught here.
	 *
	 * @param string $uuid ApplicationVersion UUID
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function loadVersion(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(
					register: VersionPromotionServiceInterface::REGISTER_SLUG,
					schema: VersionPromotionServiceInterface::APPLICATION_VERSION_SCHEMA
				)
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq: ApplicationVersion {uuid} could not be loaded: {message}',
				['uuid' => $uuid, 'message' => $e->getMessage(), 'exception' => $e]
			);
			return null;
		}//end try

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end loadVersion()
}//end class
