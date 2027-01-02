<?php

/**
 * Buildiq Automation Record Store
 *
 * Reads, saves and deletes `automation` objects and reads `application`
 * objects, through OpenRegister, without the caller's own object ACL.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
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

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Throwable;

/**
 * The OpenRegister access of the automation write service.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
class AutomationRecordStore {
	/**
	 * Shared Buildiq register slug.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * Schema slug of the Automation object.
	 */
	private const AUTOMATION_SCHEMA = 'automation';

	/**
	 * Schema slug of the parent Application object.
	 */
	private const APPLICATION_SCHEMA = 'built-app';

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
	) {
	}//end __construct()

	/**
	 * Save an automation with the rights checks the caller has already made.
	 *
	 * `_rbac: false`: the write service decides who may write, so OpenRegister's
	 * schema ACL is not asked a second time. `uuid: null` on create: OR mints it.
	 *
	 * @param array<string, mixed> $automation The automation to save.
	 * @param string|null          $uuid       The uuid to update, or null to create.
	 *
	 * @return array<string, mixed> The saved automation.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function save(array $automation, ?string $uuid): array {
		return ObjectRecord::toArray(
			object: $this->objectService->saveObject(
				object: $automation,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AUTOMATION_SCHEMA),
					uuid: $uuid
				),
				_rbac: false
			)
		);
	}//end save()

	/**
	 * Delete an automation; the same rights decision as the save.
	 *
	 * @param string $uuid The automation's uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function delete(string $uuid): void {
		$this->objectService->deleteObject(
			new ObjectDeletion(
				uuid: $uuid,
				target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: self::AUTOMATION_SCHEMA)
			),
			_rbac: false
		);
	}//end delete()

	/**
	 * Read an automation; null when it is missing or cannot be read.
	 *
	 * @param string $uuid The automation's uuid.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findAutomation(string $uuid): ?array {
		try {
			$entity = $this->objectService->find(id: $uuid, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::AUTOMATION_SCHEMA));
		} catch (Throwable $e) {
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end findAutomation()

	/**
	 * Read an Application by slug; null when it is missing or cannot be read.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string, mixed>|null
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findApplication(string $slug): ?array {
		if ($slug === '') {
			return null;
		}

		try {
			$entity = $this->objectService->find(id: $slug, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: self::APPLICATION_SCHEMA));
		} catch (Throwable $e) {
			return null;
		}

		if ($entity === null) {
			return null;
		}

		return ObjectRecord::toArray(object: $entity);
	}//end findApplication()
}//end class
