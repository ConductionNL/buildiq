<?php

/**
 * Buildiq Document Record Access
 *
 * Reads the owning Application of a generated document and writes the
 * attachment reference onto the triggering object, through OpenRegister.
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
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The OpenRegister reads and writes of document generation.
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
 */
final class DocumentRecordAccess {
	/**
	 * Schema slug of the `application` object.
	 */
	private const APPLICATION_SCHEMA = 'built-app';

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service (ADR-022 boundary).
	 * @param RegisterMapper $registerMapper Resolves the shared `buildiq` register id.
	 * @param SchemaMapper $schemaMapper Resolves the `application` schema id.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Resolve the owning Application's uuid by slug (established scattered
	 * pattern in this codebase — see e.g.
	 * {@see \OCA\Buildiq\Service\ManifestResolverService::findApplicationBySlug()}).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return string|null
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function resolveApplicationUuid(string $slug): ?string {
		if ($slug === '') {
			return null;
		}

		try {
			$registerId = $this->registerMapper->find(DocumentGenerationService::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(self::APPLICATION_SCHEMA, _multitenancy: false)->getId();

			$results = $this->objectService->searchObjects(
				query: [
					'@self' => ['register' => $registerId, 'schema' => $schemaId],
					'slug' => $slug,
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: DocumentGenerationService findApplicationBySlug failed for "' . $slug . '": ' . $e->getMessage());
			return null;
		}

		if (empty($results) === true) {
			return null;
		}

		$application = ObjectRecord::toArray(object: $results[0]);
		$uuid = (string)($application['id'] ?? $application['uuid'] ?? '');

		if ($uuid === '') {
			return null;
		}

		return $uuid;
	}//end resolveApplicationUuid()

	/**
	 * Write the `{ "ref": "<fileId>" }` reference onto the triggering
	 * object's {@see DocumentGenerationService::ATTACHMENT_FIELD} (ADR-001 `{ref}` shape).
	 *
	 * @param string $schemaSlug The fired object's schema slug.
	 * @param string $objectUuid The fired object's uuid.
	 * @param string $fileId The written file's NC file id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	public function writeAttachmentReference(string $schemaSlug, string $objectUuid, string $fileId): void {
		try {
			$this->objectService->saveObject(
				object: [DocumentGenerationService::ATTACHMENT_FIELD => ['ref' => $fileId]],
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: DocumentGenerationService::REGISTER_SLUG, schema: $schemaSlug),
					uuid: $objectUuid
				)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: DocumentGenerationService could not write the attachment reference onto "' . $objectUuid . '": ' . $e->getMessage()
			);
		}

	}//end writeAttachmentReference()
}//end class
