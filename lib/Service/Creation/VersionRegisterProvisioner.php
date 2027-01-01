<?php

/**
 * Buildiq Version Register Provisioner
 *
 * Creates the per-version register of a new app version with its default
 * schemas, and deletes it again when the creation rolls back.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Creation;

use OCA\Buildiq\Service\RegisterStore;
use OCA\OpenRegister\Service\RegisterService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Provisions and removes the register of a version the wizard creates.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class VersionRegisterProvisioner {
	/**
	 * Constructor.
	 *
	 * @param RegisterStore $store OpenRegister's register and schema mappers.
	 * @param RegisterService $registerService OpenRegister register-level service, for the delete.
	 * @param LoggerInterface $logger PSR logger for diagnostics.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterStore $store,
		private readonly RegisterService $registerService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Provision a per-version OR register and seed its schema set.
	 *
	 * @param array<string,mixed> $version The version plan: `registerSlug` (the register to create), `appSlug` and
	 *                                     `slug` (for labels and the schema prefix), and `schemas` (seed schema
	 *                                     blobs from default-schemas.json).
	 *
	 * @return void
	 *
	 * @throws Throwable When register creation or schema seeding fails
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-13
	 */
	public function provisionRegister(array $version): void {
		$register = $this->store->registerMapper->createFromArray($this->versionRegisterFields(version: $version));

		$createdIds = $this->seedVersionSchemas(version: $version);
		if ($createdIds === []) {
			return;
		}

		$existing = $register->getSchemas();
		if (is_array($existing) === false) {
			$existing = [];
		}

		$register->setSchemas(array_values(array_unique(array_merge($existing, $createdIds))));
		$this->store->registerMapper->update($register);
	}//end provisionRegister()

	/**
	 * The fields a per-version register is created with.
	 *
	 * @param array<string,mixed> $version The version plan (`registerSlug`, `appSlug`, `slug`).
	 *
	 * @return array<string,mixed>
	 */
	private function versionRegisterFields(array $version): array {
		$appSlug = $version['appSlug'];
		$versionSlug = $version['slug'];
		return [
			'slug' => $version['registerSlug'],
			'title' => 'Buildiq — ' . $appSlug . ' (' . $versionSlug . ')',
			'description' => 'Per-version schema namespace for Buildiq app `' . $appSlug . '` version `' . $versionSlug . '`.',
			'version' => '0.1.0',
			'schemas' => [],
		];
	}//end versionRegisterFields()

	/**
	 * Seed the default schema set for a freshly-provisioned register.
	 *
	 * Schema slugs are unique per organisation, so each seed slug is namespaced
	 * with the app+version prefix to avoid colliding with the same seed already
	 * installed in another register (e.g. the global `buildiq` register or
	 * another wizard-provisioned app's register).
	 *
	 * @param array<string,mixed> $version The version plan (`appSlug`, `slug`, `schemas`).
	 *
	 * @return array<int,mixed> The created schemas' ids.
	 */
	private function seedVersionSchemas(array $version): array {
		$slugPrefix = $version['appSlug'] . '-' . $version['slug'] . '-';
		$createdIds = [];
		foreach ($version['schemas'] as $schemaBlob) {
			$blob = $schemaBlob;
			$originalSlug = (string)($blob['slug'] ?? '');
			if ($originalSlug !== '') {
				$blob['slug'] = $slugPrefix . $originalSlug;
			}

			$schema = $this->store->schemaMapper->createFromArray(object: $blob);
			$createdIds[] = $schema->getId();
		}

		return $createdIds;
	}//end seedVersionSchemas()

	/**
	 * Delete a per-version register as part of rollback.
	 *
	 * Returns false on failure so the caller can accumulate orphaned resources.
	 *
	 * @param string $registerSlug The OR register slug to drop
	 *
	 * @return bool True on success, false on failure
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-12
	 */
	public function deleteRegister(string $registerSlug): bool {
		try {
			$register = $this->store->registerMapper->find($registerSlug, _multitenancy: false);
			$this->registerService->delete(register: $register);
			return true;
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: wizard rollback failed to delete register ' . $registerSlug . ': ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}
	}//end deleteRegister()
}//end class
