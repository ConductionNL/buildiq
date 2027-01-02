<?php

/**
 * Buildiq CreationPublication
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Creation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The last steps of a wizard creation: chain the versions by `promotesTo`, point the Application at its production
 * version and publish its route. A failed step rolls the creation back.
 *
 * @spec openspec/specs/application-creation-wizard/spec.md
 */
class CreationPublication {

	/**
	 * Schema slug for the BuiltAppRoute index object.
	 *
	 * The `getManifest`/`resolveApplicationBySlug` lookup path resolves a
	 * virtual-app slug to its Application UUID through a BuiltAppRoute object
	 * (one per published app). Without it the manifest endpoint returns 404
	 * `not_found` for every wizard-built app, so the wizard MUST create it.
	 */
	private const BUILT_APP_ROUTE_SCHEMA = 'built-app-route';

	/**
	 * @param LoggerInterface  $logger   Logger.
	 * @param RegisterStore    $store    The object service.
	 * @param CreationRollback $rollback Tears the creation down when a step fails.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly RegisterStore $store,
		private readonly CreationRollback $rollback,
	) {
	}//end __construct()

	/**
	 * Step 4: wire `promotesTo` on every non-terminal version.
	 *
	 * @param array<string,mixed> $plan The validated slug, name, description and versions
	 * @param array<string,mixed> $state Creation state tracker
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On failure (with rollback)
	 *
	 * @spec openspec/specs/application-creation-wizard/spec.md
	 */
	public function wirePromotionChain(array $plan, array $state): void {
		$versionSlugs = array_column($plan['versions'], 'slug');
		$lastIdx = count($versionSlugs) - 1;

		for ($i = 0; $i < $lastIdx; $i++) {
			$this->wirePromotion(link: ['from' => $versionSlugs[$i], 'to' => $versionSlugs[$i + 1]], state: $state);
		}
	}//end wirePromotionChain()

	/**
	 * Point one version's `promotesTo` at the next version.
	 *
	 * @param array{from:string,to:string} $link The version slug and its successor's slug
	 * @param array<string,mixed> $state Creation state tracker
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On failure (with rollback)
	 */
	private function wirePromotion(array $link, array $state): void {
		$currentSlug = $link['from'];
		$nextSlug = $link['to'];

		$currentUuid = (string)($state['versionUuids'][$currentSlug] ?? '');
		$nextUuid = (string)($state['versionUuids'][$nextSlug] ?? '');

		if ($currentUuid === '' || $nextUuid === '') {
			return;
		}

		try {
			// OR's saveObject runs full-schema validation against `required[]`
			// even when a UUID is passed (no separate PATCH semantics for an
			// ApplicationVersion in this OR floor). Merge `promotesTo` into
			// the full payload we kept from the create step so the validator
			// sees all required fields.
			$fullPayload = ($state['versionPayloads'][$currentSlug] ?? []);
			$fullPayload['promotesTo'] = $nextUuid;

			$this->store->objectService->saveObject(
				object: $fullPayload,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: ApplicationVersionService::REGISTER_SLUG,
							schema: ApplicationVersionService::APPLICATION_VERSION_SCHEMA
						),
					uuid: $currentUuid
				)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wizard chain-wiring failed for ' . $currentSlug . ' → ' . $nextSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'wire-chain-' . $currentSlug . '-to-' . $nextSlug, cause: $e);
		}//end try
	}//end wirePromotion()

	/**
	 * Step 5: set Application.productionVersion to the terminal version.
	 *
	 * @param array<string,mixed> $applicationPayload The full Application payload the save validates
	 * @param array<string,mixed> $plan The validated slug, name, description and versions
	 * @param array<string,mixed> $state Creation state tracker
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On failure (with rollback)
	 *
	 * @spec openspec/specs/application-creation-wizard/spec.md
	 */
	public function setProductionVersion(array $applicationPayload, array $plan, array $state): void {
		$versionSlugs = array_column($plan['versions'], 'slug');
		$terminalSlug = $versionSlugs[count($versionSlugs) - 1];
		$terminalUuid = (string)($state['versionUuids'][$terminalSlug] ?? '');

		try {
			// OR runs full-schema validation on saveObject even with UUID set;
			// build a full Application payload with the productionVersion field
			// patched, mirroring the chain-wiring fix above (issue #71).
			$fullPayload = $applicationPayload;
			$fullPayload['productionVersion'] = $terminalUuid;

			$this->store->objectService->saveObject(
				object: $fullPayload,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
							register: ApplicationVersionService::REGISTER_SLUG,
							schema: ApplicationVersionService::APPLICATION_SCHEMA
						),
					uuid: $state['applicationUuid']
				)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wizard set-productionVersion failed: ' . $e->getMessage(),
				['exception' => $e]
			);
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'set-production-version', cause: $e);
		}//end try
	}//end setProductionVersion()

	/**
	 * Step 6: publish the BuiltAppRoute index.
	 *
	 * The manifest endpoint (ApplicationsController::getManifest →
	 * resolveApplicationBySlug) resolves a virtual-app slug to its
	 * Application UUID through a BuiltAppRoute object. Without this step
	 * the wizard-built app is unreachable by slug and the manifest
	 * endpoint returns 404 `not_found` even though the app, its versions
	 * and its productionVersion pointer all exist (buildiq publish gap).
	 *
	 * @param array<string,mixed> $plan The validated slug, name, description and versions
	 * @param array<string,mixed> $state Creation state tracker (by ref)
	 *
	 * @return void
	 *
	 * @throws WizardCreationException On failure (with rollback)
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/specs/application-creation-wizard/spec.md
	 */
	public function publishRoute(array $plan, array &$state): void {
		try {
			$createdRoute = $this->store->objectService->saveObject(
				object: ['slug' => $plan['slug'], 'applicationUuid' => $state['applicationUuid']],
				options: new ObjectSaveOptions(target: new ObjectFindTarget(
						register: ApplicationVersionService::REGISTER_SLUG,
						schema: self::BUILT_APP_ROUTE_SCHEMA
					))
			);
			$routeData = ObjectRecord::toArray(object: $createdRoute);
			$routeUuid = (string)($routeData['id'] ?? $routeData['uuid'] ?? '');
			if ($routeUuid !== '') {
				$state['routeUuids'][] = $routeUuid;
			}
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wizard built-app-route publish failed for slug ' . $plan['slug'] . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			$this->rollback->rollbackAndThrow(state: $state, failedAtStep: 'publish-route', cause: $e);
		}//end try
	}//end publishRoute()
}//end class
