<?php

/**
 * Buildiq export job fields
 *
 * What an export job record holds: the fields built from a submit payload, the
 * UUID it is created with and the options it is saved with. Split out of
 * ExportJobService, which had grown past the coupling limit.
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
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;
use OCA\Buildiq\Support\UuidV4;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Builds the record fields of an export job from the submit payload.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 */
final class ExportJobFields {

	/**
	 * Normalises the untrusted parts of a submit payload.
	 *
	 * @var ExportRequestSanitiser
	 */
	private readonly ExportRequestSanitiser $sanitiser;

	/**
	 * Mints the UUIDs objects are created with.
	 *
	 * @var UuidV4
	 */
	private readonly UuidV4 $uuids;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->sanitiser = new ExportRequestSanitiser();
		$this->uuids = new UuidV4();
	}//end __construct()

	/**
	 * Generate a UUIDv4.
	 *
	 * @return string UUIDv4 in canonical 8-4-4-4-12 form.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 */
	public function uuid(): string {
		return $this->uuids->generate();
	}//end uuid()

	/**
	 * The save options that write an export job record under a UUID.
	 *
	 * @param string|null $uuid The job UUID the record is saved under, or null to let OpenRegister mint one.
	 * @param string $register The register slug.
	 * @param string $schema The export job schema slug.
	 *
	 * @return ObjectSaveOptions
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 */
	public function saveOptions(?string $uuid, string $register, string $schema): ObjectSaveOptions {
		return new ObjectSaveOptions(
			target: new ObjectFindTarget(register: $register, schema: $schema),
			uuid: $uuid
		);
	}//end saveOptions()

	/**
	 * The application and version a job exports.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, string>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 */
	public function applicationFields(array $payload): array {
		return [
			'applicationUuid' => (string)($payload['applicationUuid'] ?? ''),
			'applicationVersion' => (string)($payload['applicationVersion'] ?? ''),
			// Which version row to export; the semver alone is shared by a draft and its production.
			'applicationVersionSlug' => $this->sanitiser->slug(raw: $payload['applicationVersionSlug'] ?? ''),
		];
	}//end applicationFields()

	/**
	 * Where a GitHub export goes: organisation, repository, visibility (private
	 * unless asked) and the broker credential.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, string|null>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 */
	public function githubFields(array $payload): array {
		$fields = ['githubOrg' => null, 'githubRepo' => null, 'githubVisibility' => 'private'];
		foreach (array_keys($fields) as $key) {
			if (isset($payload[$key]) === true) {
				$fields[$key] = (string)$payload[$key];
			}
		}

		// A broker credential UUID, not a token — safe on the record by construction.
		$fields['githubCredentialId'] = (string)($payload['githubCredentialId'] ?? '');

		return $fields;
	}//end githubFields()

	/**
	 * What goes into the export: seed data, the server bundle (own-server
	 * exports only), the app-store wrapper project (REQ-BQOM-006), the data
	 * registers, the flows and the licence; plus the empty log.
	 *
	 * @param array<string, mixed> $payload The request payload.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 */
	public function contentFields(array $payload): array {
		$mobile = $this->mobileProjectChoice(payload: $payload);

		return [
			'includeSeedData' => (bool)($payload['includeSeedData'] ?? false),
			'includeServerBundle' => (string)($payload['target'] ?? 'zip') === 'server' && (bool)($payload['includeServerBundle'] ?? true),
			'includeMobileProject' => $mobile['include'],
			'mobileBundleId' => $mobile['bundleId'],
			'dataRegisters' => $this->sanitiser->dataRegisters(raw: $payload['dataRegisters'] ?? []),
			'flows' => $this->sanitiser->flows(raw: $payload['flows'] ?? []),
			'license' => (string)($payload['license'] ?? 'EUPL-1.2'),
			'log' => [],
		];
	}//end contentFields()

	/**
	 * The mobile app project choice of a payload: whether to write it, and its bundle id (empty for the default).
	 *
	 * @param array<string,mixed> $payload The payload.
	 *
	 * @return array{include: bool, bundleId: string}
	 *
	 * @throws InvalidArgumentException When a bundle id is given in a shape the app stores refuse.
	 *
	 * @spec openspec/changes/archive/2026-11-28-pages-installable-offline-and-mobile/tasks.md#T08
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) MobileProjectWriter::isValidBundleId only checks the shape of a string, it holds no collaborators.
	 */
	private function mobileProjectChoice(array $payload): array {
		$include = ($payload['includeMobileProject'] ?? false) === true;
		$bundleId = '';
		if ($include === true && is_string($payload['mobileBundleId'] ?? null) === true) {
			$bundleId = trim($payload['mobileBundleId']);
		}

		if ($bundleId !== '' && MobileProjectWriter::isValidBundleId(bundleId: $bundleId) === false) {
			throw new InvalidArgumentException('The bundle id "' . $bundleId . '" is not valid: use parts like nl.example.app.');
		}

		return ['include' => $include, 'bundleId' => $bundleId];
	}//end mobileProjectChoice()
}//end class
