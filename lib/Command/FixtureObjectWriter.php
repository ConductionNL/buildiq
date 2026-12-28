<?php

/**
 * FixtureObjectWriter: writes the hello-world fixture's objects.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Command;

use OCA\Buildiq\Support\UuidV4;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Writes the objects of {@see SeedHelloWorldFixture} as the system and mints
 * the UUIDs it needs before an object exists.
 *
 * @spec openspec/specs/unified-app-model/spec.md
 */
class FixtureObjectWriter {
	/**
	 * Mints the UUIDs objects are created with.
	 *
	 * @var UuidV4
	 */
	private readonly UuidV4 $uuids;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service.
	 *
	 * @return void
	 */
	public function __construct(private readonly ObjectServiceInterface $objectService) {
		$this->uuids = new UuidV4();
	}//end __construct()

	/**
	 * Create an object with RBAC + multitenancy disabled. The command runs
	 * via occ as the system (Anonymous) user, so the normal per-user write
	 * guards must be bypassed for this system-seed operation.
	 *
	 * @param string               $register The register slug.
	 * @param string               $schema   The schema slug.
	 * @param array<string, mixed> $data     The object data.
	 * @param string|null          $uuid     Optional UUID to update an existing object.
	 *
	 * @return ObjectEntityInterface The saved object.
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	public function create(string $register, string $schema, array $data, ?string $uuid = null): ObjectEntityInterface {
		return $this->objectService->saveObject(
			$data,
			new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $register, schema: $schema),
				uuid: $uuid
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end create()

	/**
	 * A fresh UUIDv4 for an object that is minted before it exists.
	 *
	 * @return string UUIDv4 in canonical 8-4-4-4-12 form.
	 *
	 * @spec openspec/specs/unified-app-model/spec.md
	 */
	public function uuid(): string {
		return $this->uuids->generate();
	}//end uuid()
}//end class
