<?php

/**
 * Buildiq CompanionSchemaCollector
 *
 * Reads the schemas of the register an app version publishes, in the blob shape
 * the app-repo `schemas/<slug>.json` files carry. Split out of
 * AppRepoSerializer, which had grown past the class-length budget and which
 * this concern reaches through one method.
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
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\CompanionSchemaCollectorInterface;
use OCA\Buildiq\Support\SchemaBlob;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Collects an app version's companion schemas for publication.
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */
class CompanionSchemaCollector implements CompanionSchemaCollectorInterface {
	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Resolves a register by slug.
	 * @param SchemaMapper $schemaMapper Resolves schema definitions by id.
	 * @param LoggerInterface $logger PSR logger (server-side diagnostics only).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Read the app's register companion schemas, keyed by schema slug.
	 *
	 * The register is the one the published ApplicationVersion names. The
	 * creation wizard gives every version its own register,
	 * `openbuild-{slug}-{version}`, so `openbuild-{slug}` exists for no
	 * wizard-made app: deriving the name from the app slug alone found nothing
	 * and published a repository whose `schemas/` was empty, with no error to
	 * see. `openbuild-{slug}` stays as a fallback for the older records that
	 * carry no `register`.
	 *
	 * Mirrors DataRegisterExportBundler's schema resolution; a register that is
	 * absent (an app never provisioned one) yields no companions rather than an
	 * error, because serialisation is total.
	 *
	 * @param string $slug The Application slug.
	 * @param string $versionRegister The register named by the version being published.
	 *
	 * @return array<string,array<string,mixed>> Schema blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SchemaBlob is a pure shaping with no collaborators.
	 */
	#[\Override]
	public function collect(string $slug, string $versionRegister = ''): array {
		$register = $this->findRegister(slug: $slug, versionRegister: $versionRegister);
		if ($register === null) {
			return [];
		}

		$schemas = [];
		foreach ((array)$register->getSchemas() as $schemaId) {
			$schema = $this->findSchema(schemaId: $schemaId);
			if ($schema === null || $schema->getSlug() === '') {
				continue;
			}

			$schemas[$schema->getSlug()] = SchemaBlob::fromSchema(schema: $schema);
		}

		return $schemas;
	}//end collect()

	/**
	 * The schema a register lists, or null when it does not resolve (logged at debug).
	 *
	 * @param mixed $schemaId The schema id as the register lists it.
	 *
	 * @return Schema|null The schema.
	 */
	private function findSchema(mixed $schemaId): ?Schema {
		try {
			return $this->schemaMapper->find($schemaId, _multitenancy: false);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq CompanionSchemaCollector: could not resolve schema '
				. ((string)$schemaId) . ': ' . $e->getMessage()
			);
			return null;
		}
	}//end findSchema()

	/**
	 * Resolve the register the schemas live in: the one the version names,
	 * else the name derived from the app slug.
	 *
	 * @param string $slug The Application slug.
	 * @param string $versionRegister The register named by the version being published.
	 *
	 * @return object|null The register entity, or null when no candidate resolves.
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private function findRegister(string $slug, string $versionRegister): ?object {
		foreach ($this->registerCandidates(slug: $slug, versionRegister: $versionRegister) as $candidate) {
			try {
				return $this->registerMapper->find($candidate, _multitenancy: false);
			} catch (Throwable $e) {
				$this->logger->debug(
					'Buildiq CompanionSchemaCollector: no register "' . $candidate . '": ' . $e->getMessage()
				);
			}
		}

		return null;
	}//end findRegister()

	/**
	 * The register slugs to try, in order: the version's own register, then
	 * `openbuild-<slug>`; empty and repeated candidates are dropped.
	 *
	 * @param string $slug            The app slug.
	 * @param string $versionRegister The register named by the version being published.
	 *
	 * @return list<string>
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	private function registerCandidates(string $slug, string $versionRegister): array {
		$derived = '';
		if ($slug !== '') {
			$derived = 'openbuild-' . $slug;
		}

		return array_values(array_unique(array_filter([$versionRegister, $derived])));
	}//end registerCandidates()
}//end class
