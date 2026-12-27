<?php

/**
 * Buildiq VersionDataSourceResolver
 *
 * Finds the (register, schema) pairs that hold an application version's data,
 * for the insights KPIs and the per-schema object counts.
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
 * @spec openspec/specs/application-insights/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use Throwable;

/**
 * Resolves where a version's data lives.
 *
 * @spec openspec/specs/application-insights/spec.md
 */
class VersionDataSourceResolver {
	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Register lookup
	 * @param SchemaMapper $schemaMapper Schema lookup
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
	) {
	}//end __construct()

	/**
	 * The (register, schema) pairs that hold this version's data.
	 *
	 * The KPIs used to count only manifest pages whose register equals the
	 * version's register. That read 0 whenever the pages pointed elsewhere
	 * (Hello World keeps its messages in the `buildiq` register) and ignored
	 * every schema in the version's register that no page names yet.
	 *
	 * Now: every schema the version's register lists, plus the schemas its
	 * pages name in that register. A version without a register of its own
	 * keeps its data where its pages say, so then every page's register and
	 * schema counts.
	 *
	 * @param array<string, mixed>|null $manifest The version's manifest.
	 * @param string $registerSlug The version's register slug.
	 * @param array<int, mixed> $pageSchemaRefs Schemas the pages name in the version's register.
	 *
	 * @return array<int, array{register: string, schemaId: int, schemaSlug: string}> Unique data sources.
	 *
	 * @spec openspec/specs/application-insights/spec.md
	 */
	public function resolve(?array $manifest, string $registerSlug, array $pageSchemaRefs): array {
		try {
			$ownRegister = $this->registerMapper->find($registerSlug, _multitenancy: false);
			$pairs = $this->ownRegisterPairs(
				schemaRefs: (array)($ownRegister->getSchemas() ?? []),
				pageSchemaRefs: $pageSchemaRefs,
				registerSlug: $registerSlug
			);
		} catch (Throwable $e) {
			$pairs = $this->pagePairs(manifest: $manifest);
		}

		return $this->sourcesOf(pairs: $pairs);
	}//end resolve()

	/**
	 * The unique data sources of register/schema pairs; a schema that does not
	 * resolve, or has no id, is left out.
	 *
	 * @param iterable<array{0: string, 1: mixed}> $pairs Register slug and schema reference pairs.
	 *
	 * @return array<int, array{register: string, schemaId: int, schemaSlug: string}> Unique data sources.
	 */
	private function sourcesOf(iterable $pairs): array {
		$sources = [];
		foreach ($pairs as [$register, $schemaRef]) {
			$schema = $this->schemaOrNull(schemaRef: $schemaRef);
			if ($schema === null) {
				continue;
			}

			$schemaId = (int)$schema->getId();
			$key = $register . '#' . $schemaId;
			if ($schemaId !== 0 && isset($sources[$key]) === false) {
				$sources[$key] = ['register' => $register, 'schemaId' => $schemaId, 'schemaSlug' => (string)$schema->getSlug()];
			}
		}

		return array_values($sources);
	}//end sourcesOf()

	/**
	 * A schema by reference, or null when it does not resolve.
	 *
	 * @param mixed $schemaRef The schema id or slug.
	 *
	 * @return Schema|null The schema.
	 */
	private function schemaOrNull(mixed $schemaRef): ?Schema {
		try {
			return $this->schemaMapper->find($schemaRef, _multitenancy: false);
		} catch (Throwable $e) {
			return null;
		}
	}//end schemaOrNull()

	/**
	 * Data sources of a version that has its own register.
	 *
	 * @param array<int, mixed> $schemaRefs The schemas the register lists.
	 * @param array<int, mixed> $pageSchemaRefs Schemas the pages name in that register.
	 * @param string $registerSlug The version's register slug.
	 *
	 * @return array<int, array{0: string, 1: string}> (register, schema ref) pairs.
	 *
	 * @spec openspec/specs/application-insights/spec.md
	 */
	private function ownRegisterPairs(array $schemaRefs, array $pageSchemaRefs, string $registerSlug): array {
		$pairs = [];
		$refs = array_merge($schemaRefs, $pageSchemaRefs);
		foreach ($refs as $schemaRef) {
			$pairs[] = [$registerSlug, (string)$schemaRef];
		}

		return $pairs;
	}//end ownRegisterPairs()

	/**
	 * Data sources of a version without a register: wherever its pages point.
	 *
	 * @param array<string, mixed>|null $manifest The version's manifest.
	 *
	 * @return array<int, array{0: string, 1: string}> (register, schema ref) pairs.
	 *
	 * @spec openspec/specs/application-insights/spec.md
	 */
	private function pagePairs(?array $manifest): array {
		$pairs = [];
		foreach ((array)($manifest['pages'] ?? []) as $page) {
			$pair = $this->pairOf(page: $page);
			if ($pair !== null) {
				$pairs[] = $pair;
			}
		}

		return $pairs;
	}//end pagePairs()

	/**
	 * The (register, schema ref) pair one page declares, or null when it names neither.
	 *
	 * @param mixed $page One manifest page.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private function pairOf(mixed $page): ?array {
		$config   = self::configOf(page: $page);
		$register = ($config['register'] ?? '');
		$schema   = ($config['schema'] ?? '');
		if (is_string($register) === false || is_scalar($schema) === false) {
			return null;
		}

		return self::pairFrom(register: $register, schema: (string)$schema);
	}//end pairOf()

	/**
	 * The config block of a manifest page, empty when it has none.
	 *
	 * @param mixed $page One manifest page.
	 *
	 * @return array<string, mixed>
	 */
	private static function configOf(mixed $page): array {
		if (is_array($page) === true && is_array($page['config'] ?? null) === true) {
			return $page['config'];
		}

		return [];
	}//end configOf()

	/**
	 * The pair, or null when either side is blank.
	 *
	 * @param string $register The register ref.
	 * @param string $schema   The schema ref.
	 *
	 * @return array{0: string, 1: string}|null
	 */
	private static function pairFrom(string $register, string $schema): ?array {
		if ($register === '' || $schema === '') {
			return null;
		}

		return [$register, $schema];
	}//end pairFrom()
}//end class
