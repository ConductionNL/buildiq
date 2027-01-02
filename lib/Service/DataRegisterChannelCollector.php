<?php

/**
 * Buildiq data-register channel collector.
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

use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Collects the data registers an application binds, and the schemas of the
 * register a version publishes, for the repo export.
 *
 * Split out of `AppRepoSerializer` for size, with no change in behaviour.
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */
class DataRegisterChannelCollector {
	/**
	 * Maximum data registers collected, so one application cannot declare
	 * the whole instance into its repository.
	 *
	 * @var int
	 */
	private const MAX_ENTRIES = 256;

	/**
	 * Constructor.
	 *
	 * @param RegisterMapper       $registerMapper Resolves registers by slug.
	 * @param SchemaMapper         $schemaMapper   Resolves schema definitions by id.
	 * @param LoggerInterface      $logger         PSR logger (server-side diagnostics only).
	 * @param AppRepoPayloadSafety $payloadSafety  Slug-safety check.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
		private readonly AppRepoPayloadSafety $payloadSafety,
	) {
	}//end __construct()

	/**
	 * Collect the shared data registers this application binds, as schema
	 * definitions only — never objects (the locked scope is full config
	 * fidelity, no data).
	 *
	 * @param array<string,mixed> $application The Application object.
	 *
	 * @return array<string,array<string,mixed>> Register blobs keyed by register slug.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	public function collectDataRegisters(array $application): array {
		$bindings = ($application['dataRegisters'] ?? []);
		if (is_array($bindings) === false) {
			return [];
		}

		$out = [];
		foreach ($bindings as $binding) {
			if (is_array($binding) === false || count($out) >= self::MAX_ENTRIES) {
				continue;
			}

			$registerSlug = (string)($binding['register'] ?? '');
			if ($this->payloadSafety->isSafeSlug(slug: $registerSlug) === false) {
				$this->logger->warning(
					'Buildiq AppRepoSerializer: rejected unsafe data-register slug.',
					['slug' => $registerSlug]
				);
				continue;
			}

			try {
				$register = $this->registerMapper->find($registerSlug, _multitenancy: false);
			} catch (Throwable $e) {
				$this->logger->debug(
					'Buildiq AppRepoSerializer: bound data register "' . $registerSlug . '" not resolvable: ' . $e->getMessage()
				);
				continue;
			}

			$out[$registerSlug] = [
				'slug' => $registerSlug,
				'title' => (string)$register->getTitle(),
				'label' => (string)($binding['label'] ?? ''),
				'schemas' => $this->registerSchemaDefinitions(schemaIds: (array)$register->getSchemas()),
			];
		}//end foreach

		return $out;
	}//end collectDataRegisters()

	/**
	 * The schema definitions of a register's schemas, keyed and sorted by slug.
	 * A schema that cannot be read, or has no slug, is left out.
	 *
	 * @param array<int|string,mixed> $schemaIds The register's schema ids.
	 *
	 * @return array<string,array<string,mixed>> Schema definitions keyed by slug.
	 */
	private function registerSchemaDefinitions(array $schemaIds): array {
		$schemas = [];
		foreach ($schemaIds as $schemaId) {
			try {
				$schema = $this->schemaMapper->find($schemaId, _multitenancy: false);
			} catch (Throwable $e) {
				continue;
			}

			$schemaSlug = $schema->getSlug();
			if ($schemaSlug === '') {
				continue;
			}

			$schemaVersion = (string)$schema->getVersion();
			if ($schemaVersion === '') {
				$schemaVersion = '0.1.0';
			}

			$schemas[$schemaSlug] = [
				'slug' => $schemaSlug,
				'title' => (string)$schema->getTitle(),
				'description' => (string)$schema->getDescription(),
				'version' => $schemaVersion,
				'type' => 'object',
				'required' => array_values((array)$schema->getRequired()),
				'properties' => (array)$schema->getProperties(),
			];
		}//end foreach

		ksort($schemas);

		return $schemas;
	}//end registerSchemaDefinitions()

	/**
	 * The schemas of the register this version publishes.
	 *
	 * @param string $slug The Application slug.
	 * @param string $versionRegister The register named by the version being published.
	 *
	 * @return array<string,array<string,mixed>> Schema blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
	 */
	public function companionSchemas(string $slug, string $versionRegister): array {
		$collector = new CompanionSchemaCollector(
			registerMapper: $this->registerMapper,
			schemaMapper: $this->schemaMapper,
			logger: $this->logger
		);

		return $collector->collect(slug: $slug, versionRegister: $versionRegister);
	}//end companionSchemas()
}//end class
