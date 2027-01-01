<?php

/**
 * Buildiq Version Manifest Context
 *
 * Fills a version's manifest with its own context: the per-version register
 * slug in every page, and the schema prefix of a connected database's tables.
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

use OCA\Buildiq\Support\PageRegisterBinding;

/**
 * Writes a version's register and schema context into its manifest pages.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class VersionManifestContext {
	/**
	 * Substitute the `{registerSlug}` placeholder in a manifest template.
	 *
	 * Walks through all `pages[*].config.register` fields and replaces the
	 * template token with the actual per-version register slug.
	 *
	 * @param array<string,mixed> $manifest The manifest template blob
	 * @param string $registerSlug The per-version register slug
	 *
	 * @return array<string,mixed> The manifest with the token substituted
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-13
	 */
	public function substituteRegisterSlug(array $manifest, string $registerSlug): array {
		return $this->substituteVersionContext(
			manifest: $manifest,
			registerSlug: $registerSlug,
			schemaSlugPrefix: ''
		);
	}//end substituteRegisterSlug()

	/**
	 * Substitute the per-version context tokens in a manifest template.
	 *
	 * Walks all `pages[*].config` blocks. Replaces the `{registerSlug}`
	 * token in `register` and rewrites every non-empty `config.schema`
	 * to the namespaced seed slug `{schemaSlugPrefix}{originalSchemaSlug}`
	 * so the manifest references the actual per-version schemas created
	 * by {@see provisionRegister()} (buildiq#75 — without this the
	 * KPI / insights cards aggregated against a non-existent schema and
	 * leaked the same numbers across all tiers).
	 *
	 * @param array<string,mixed> $manifest The manifest template blob
	 * @param string $registerSlug The per-version register slug
	 * @param string $schemaSlugPrefix Namespaced prefix for schema slugs (e.g. `permit-flow-development-`)
	 * @param array<int,string> $dataRegisters Register slugs the Application binds in `dataRegisters`;
	 *                                         a page on one of them keeps its schema slug
	 *
	 * @return array<string,mixed> The manifest with tokens substituted
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
	 * @spec openspec/changes/archive/2026-11-20-data-external-database-sources/specs/external-database-sources/spec.md#requirement-generated-pages-keep-the-database-register-req-bqdb-004
	 */
	public function substituteVersionContext(
		array $manifest,
		string $registerSlug,
		string $schemaSlugPrefix,
		array $dataRegisters = [],
	): array {
		if (isset($manifest['pages']) === false || is_array($manifest['pages']) === false) {
			return $manifest;
		}

		foreach ($manifest['pages'] as $index => $page) {
			if (is_array($page) === false || is_array($page['config'] ?? null) === false) {
				continue;
			}

			$config = $this->withVersionRegister(config: $page['config'], registerSlug: $registerSlug);
			$manifest['pages'][$index]['config'] = $this->withSchemaPrefix(
				config: $config,
				schemaSlugPrefix: $schemaSlugPrefix,
				dataRegisters: $dataRegisters
			);
		}

		return $manifest;
	}//end substituteVersionContext()

	/**
	 * Point a page config at the version's own register: replace a register
	 * token, and give a page that names a schema but no register the
	 * version's register, where withSchemaPrefix() already puts its schema
	 * ({@see PageRegisterBinding}).
	 *
	 * @param array<string,mixed> $config       The page config.
	 * @param string              $registerSlug The per-version register slug.
	 *
	 * @return array<string,mixed> The config with the register substituted.
	 *
	 * @spec openspec/specs/openbuild-template-catalogue/spec.md
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) PageRegisterBinding is a pure rule with no collaborators.
	 */
	private function withVersionRegister(array $config, string $registerSlug): array {
		return PageRegisterBinding::forConfig(config: $config, registerSlug: $registerSlug);
	}//end withVersionRegister()

	/**
	 * Prefix a page config's schema slug with the namespaced seed prefix.
	 *
	 * A page on a bound data register keeps its schema (REQ-BQDB-004), as
	 * does an empty schema or one that already carries the prefix.
	 *
	 * @param array<string,mixed> $config           The page config.
	 * @param string              $schemaSlugPrefix Namespaced prefix for schema slugs.
	 * @param array<int,string>   $dataRegisters    Register slugs bound in `dataRegisters`.
	 *
	 * @return array<string,mixed> The config with the schema prefixed where it applies.
	 */
	private function withSchemaPrefix(array $config, string $schemaSlugPrefix, array $dataRegisters): array {
		if ($schemaSlugPrefix === '' || in_array(($config['register'] ?? null), $dataRegisters, true) === true) {
			return $config;
		}

		$schema = $config['schema'] ?? null;
		if (is_string($schema) === true && $schema !== '' && str_starts_with($schema, $schemaSlugPrefix) === false) {
			$config['schema'] = $schemaSlugPrefix . $schema;
		}

		return $config;
	}//end withSchemaPrefix()
}//end class
