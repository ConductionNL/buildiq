<?php

/**
 * Buildiq VersionSchemaCarrier
 *
 * Carries an application version's schemas and manifest wiring over to the
 * version it is promoted to (spec `version-promotion`, REQ-OBVP-005).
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
 * @spec openspec/specs/version-promotion/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Syncs a promotion's schemas and rewires the copied manifest.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class VersionSchemaCarrier {
	/**
	 * Schema fields a promotion carries from the source schema to the target.
	 *
	 * Identity (id, uuid, slug, owner, organisation) and timestamps stay with
	 * the target schema.
	 *
	 * @var array<int,string>
	 */
	public const CARRIED_SCHEMA_FIELDS = [
		'title',
		'description',
		'summary',
		'icon',
		'required',
		'properties',
		'hardValidation',
		'immutable',
		'appendOnly',
		'searchable',
		'maxDepth',
		'authorization',
		'configuration',
		'hooks',
	];

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param RegisterMapper $registerMapper Reads and updates the version registers
	 * @param SchemaMapper $schemaMapper Reads, updates and creates the per-version schemas
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
	) {
	}//end __construct()

	/**
	 * Carry the source's schema set over to the target version (spec REQ-OBVP-005).
	 *
	 * Every version owns its own copies of the app's schemas, namespaced by the
	 * register stem (`{app}-{version}-{name}`, see ApplicationCreationService).
	 * This used to hand the target register the SOURCE's schema ids verbatim.
	 * That made production's register point at development's schema objects,
	 * left production's own schemas detached from any register (so deleting the
	 * app later could not find them), and never touched the production schema
	 * definitions, so a field added in development did not appear on them.
	 *
	 * Now each namespaced source schema is matched to its target counterpart by
	 * slug. An existing counterpart takes the source's definition; a missing one
	 * is created from it. A schema that is not namespaced to the source version
	 * is shared and is kept as is. The target register then lists the target's
	 * own schemas.
	 *
	 * @param array<string,mixed> $source Source ApplicationVersion
	 * @param array<string,mixed> $target Target ApplicationVersion
	 *
	 * @return array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} Source to target maps
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-63
	 */
	public function carrySchemas(array $source, array $target): array {
		$sourceRegisterSlug = (string)($source['register'] ?? '');
		$targetRegisterSlug = (string)($target['register'] ?? '');

		if ($sourceRegisterSlug === '' || $targetRegisterSlug === '' || $sourceRegisterSlug === $targetRegisterSlug) {
			$this->logger->info(
				'Buildiq: carrySchemas skipped, source and target do not have two distinct registers'
				. ' (source=' . $sourceRegisterSlug . ', target=' . $targetRegisterSlug . ').'
			);
			return ['schemaSlugs' => [], 'schemaIds' => []];
		}

		return $this->carryBetween(sourceRegisterSlug: $sourceRegisterSlug, targetRegisterSlug: $targetRegisterSlug);
	}//end carrySchemas()

	/**
	 * Carry the source register's schemas into the target register (see carrySchemas()).
	 *
	 * @param string $sourceRegisterSlug The source version's register slug
	 * @param string $targetRegisterSlug The target version's register slug
	 *
	 * @return array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} Source to target maps
	 */
	private function carryBetween(string $sourceRegisterSlug, string $targetRegisterSlug): array {
		$sourceRegister = $this->registerMapper->find($sourceRegisterSlug, _multitenancy: false);
		$targetRegister = $this->registerMapper->find($targetRegisterSlug, _multitenancy: false);

		$carried = $this->carriedSchemas(
			schemaIds: (array)($sourceRegister->getSchemas() ?? []),
			stems: [$this->schemaStem(registerSlug: $sourceRegisterSlug), $this->schemaStem(registerSlug: $targetRegisterSlug)]
		);

		$targetRegister->setSchemas(array_values(array_unique($carried['ids'])));
		$this->registerMapper->update($targetRegister);

		$this->logger->info(
			'Buildiq: carrySchemas: target register ' . $targetRegisterSlug
			. ' now holds ' . count($carried['ids']) . ' schemas carried over from ' . $sourceRegisterSlug . '.'
		);

		return $carried['maps'];
	}//end carryBetween()

	/**
	 * The target register's schema ids and the source-to-target maps.
	 *
	 * @param array<mixed>               $schemaIds The source register's schema ids
	 * @param array{0: string, 1: string} $stems     The source and target schema slug stems
	 *
	 * @return array{ids: array<mixed>, maps: array{schemaSlugs: array<string,string>, schemaIds: array<string,string>}}
	 */
	private function carriedSchemas(array $schemaIds, array $stems): array {
		$maps = ['schemaSlugs' => [], 'schemaIds' => []];
		$targetSchemaIds = [];

		foreach ($schemaIds as $sourceSchemaId) {
			// A schema not namespaced to the source version is shared and kept as is.
			$carried = $this->carryOne(sourceSchemaId: $sourceSchemaId, stems: $stems);
			$targetSchemaIds[] = ($carried['targetId'] ?? $sourceSchemaId);
			if ($carried !== null) {
				$maps['schemaSlugs'][$carried['sourceSlug']] = $carried['targetSlug'];
				$maps['schemaIds'][$carried['sourceId']] = (string)$carried['targetId'];
			}
		}

		return ['ids' => $targetSchemaIds, 'maps' => $maps];
	}//end carriedSchemas()

	/**
	 * Carry one schema into the target version, or null for a shared schema.
	 *
	 * @param mixed                       $sourceSchemaId The source version's schema id
	 * @param array{0: string, 1: string} $stems          The source and target schema slug stems
	 *
	 * @return array{sourceSlug: string, sourceId: string, targetSlug: string, targetId: mixed}|null The carried pair, or null.
	 */
	private function carryOne(mixed $sourceSchemaId, array $stems): ?array {
		$sourceSchema = $this->schemaMapper->find($sourceSchemaId, _rbac: false, _multitenancy: false);
		$sourceSlug = (string)$sourceSchema->getSlug();
		if ($stems[0] === '' || str_starts_with($sourceSlug, $stems[0]) === false) {
			return null;
		}

		$targetSlug = $stems[1] . substr($sourceSlug, strlen($stems[0]));
		$targetSchema = $this->syncTargetSchema(sourceSchema: $sourceSchema, targetSlug: $targetSlug);
		return [
			'sourceSlug' => $sourceSlug,
			'sourceId' => (string)$sourceSchema->getId(),
			'targetSlug' => $targetSlug,
			'targetId' => $targetSchema->getId(),
		];
	}//end carryOne()

	/**
	 * Give the target version's schema the source schema's definition.
	 *
	 * Updates the existing target schema when one with `$targetSlug` exists,
	 * otherwise creates it.
	 *
	 * @param Schema $sourceSchema The source version's schema
	 * @param string $targetSlug Slug of the target version's counterpart
	 *
	 * @return Schema The target schema
	 */
	private function syncTargetSchema(Schema $sourceSchema, string $targetSlug): Schema {
		$definition = [];
		foreach (self::CARRIED_SCHEMA_FIELDS as $field) {
			$definition[$field] = $sourceSchema->{'get' . ucfirst($field)}();
		}

		$existing = $this->targetSchema(targetSlug: $targetSlug);
		if ($existing !== null) {
			$existing->hydrate($definition);
			$updated = $this->schemaMapper->update($existing);
			if ($updated instanceof Schema) {
				return $updated;
			}

			return $existing;
		}

		$definition['slug'] = $targetSlug;
		return $this->schemaMapper->createFromArray($definition);
	}//end syncTargetSchema()

	/**
	 * The target version's schema with exactly this slug, or null when there is none.
	 *
	 * @param string $targetSlug Slug of the target version's counterpart.
	 *
	 * @return Schema|null
	 */
	private function targetSchema(string $targetSlug): ?Schema {
		try {
			$existing = $this->schemaMapper->find($targetSlug, _rbac: false, _multitenancy: false);
		} catch (Throwable $e) {
			return null;
		}

		if ($existing instanceof Schema && (string)$existing->getSlug() === $targetSlug) {
			return $existing;
		}

		return null;
	}//end targetSchema()

	/**
	 * The schema slug prefix a per-version register namespaces its schemas with.
	 *
	 * `openbuild-{app}-{version}` owns schemas named `{app}-{version}-{name}`.
	 *
	 * @param string $registerSlug The per-version register slug
	 *
	 * @return string The prefix, or '' when the register does not follow the convention
	 */
	private function schemaStem(string $registerSlug): string {
		if (str_starts_with($registerSlug, ApplicationVersionService::VERSION_REGISTER_PREFIX) === false) {
			return '';
		}

		return substr($registerSlug, strlen(ApplicationVersionService::VERSION_REGISTER_PREFIX)) . '-';
	}//end schemaStem()

	/**
	 * Point the target's manifest at the target version's own data.
	 *
	 * The source manifest names the source register and the source schemas in
	 * every `register` / `schema` key (page configs, widget sources, and so on).
	 * Copied verbatim, production's pages listed development's records. This
	 * walks the whole manifest and swaps each such value for its target
	 * counterpart. Values that name anything else (a shared register, a bound
	 * data register) are left alone.
	 *
	 * @param mixed $node The manifest (or a part of it)
	 * @param string $sourceRegister Source register slug
	 * @param string $targetRegister Target register slug
	 * @param array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} $maps Source to target schema maps
	 *
	 * @return mixed The rewritten node
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function rewriteManifestWiring(mixed $node, string $sourceRegister, string $targetRegister, array $maps): mixed {
		if (is_array($node) === false) {
			return $node;
		}

		foreach ($node as $key => $value) {
			if ($key === 'register' || $key === 'schema') {
				$node[$key] = $this->rewireValue(
					key: (string)$key,
					value: $value,
					registers: ['source' => $sourceRegister, 'target' => $targetRegister],
					maps: $maps
				);
				continue;
			}

			$node[$key] = $this->rewriteManifestWiring(
				node: $value,
				sourceRegister: $sourceRegister,
				targetRegister: $targetRegister,
				maps: $maps
			);
		}

		return $node;
	}//end rewriteManifestWiring()

	/**
	 * The target counterpart of one `register` or `schema` value.
	 *
	 * @param string $key Either `register` or `schema`
	 * @param mixed $value The value in the source manifest
	 * @param array{source: string, target: string} $registers Source and target register slugs
	 * @param array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} $maps Source to target schema maps
	 *
	 * @return mixed The value to write
	 */
	private function rewireValue(mixed $key, mixed $value, array $registers, array $maps): mixed {
		$sourceRegister = $registers['source'];
		$targetRegister = $registers['target'];
		$text = $this->scalarText(value: $value);
		if ($text === null) {
			return $value;
		}

		if ($key !== 'register') {
			return $this->rewiredSchema(value: $value, maps: $maps);
		}

		if ($sourceRegister !== '' && $text === $sourceRegister) {
			return $targetRegister;
		}

		return $value;
	}//end rewireValue()

	/**
	 * A string or integer value as text; null for any other value.
	 *
	 * @param mixed $value The value in the source manifest
	 *
	 * @return string|null The value as text, or null
	 */
	private function scalarText(mixed $value): ?string {
		if (is_string($value) === true || is_int($value) === true) {
			return (string)$value;
		}

		return null;
	}//end scalarText()

	/**
	 * The target counterpart of one `schema` value: by slug first, then by id
	 * (an integer id stays an integer).
	 *
	 * @param string|int $value The schema value in the source manifest
	 * @param array{schemaSlugs: array<string,string>, schemaIds: array<string,string>} $maps Source to target schema maps
	 *
	 * @return string|int The value to write
	 */
	private function rewiredSchema(string|int $value, array $maps): string|int {
		$text = (string)$value;
		if (isset($maps['schemaSlugs'][$text]) === true) {
			return $maps['schemaSlugs'][$text];
		}

		if (isset($maps['schemaIds'][$text]) === false) {
			return $value;
		}

		if (is_int($value) === true) {
			return (int)$maps['schemaIds'][$text];
		}

		return $maps['schemaIds'][$text];
	}//end rewiredSchema()
}//end class
