<?php

/**
 * Buildiq Draft Register Provisioner
 *
 * On a GitHub pull, provisions the draft register of a new draft version and
 * clones the pulled companion schemas into it under a namespace of the app and
 * version, so the draft never touches the production register or its schemas.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\GitHub
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\GitHub;

use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Provisions a pulled draft's register and clones its companion schemas into it.
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */
final class DraftRegisterProvisioner {
	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Finds or creates the draft register.
	 * @param SchemaMapper $schemaMapper Creates the cloned companion schemas.
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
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
	 * Provision a fresh draft register and clone the pulled companion schemas into
	 * it, namespaced by the draft register scope (isolated from production).
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 * @param string $appSlug The Application slug.
	 * @param string $versionSlug The new draft version slug.
	 * @param string $registerSlug The draft register slug to provision.
	 *
	 * @return array<string,string> Source-slug → namespaced-slug rewrite map.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function reconcileCompanionSchemas(array $template, string $appSlug, string $versionSlug, string $registerSlug): array {
		$companions = $this->companionSchemasOf(template: $template);
		$prefix     = $appSlug . '-' . $versionSlug . '-';
		$map        = [];
		foreach ($companions as $companion) {
			$source       = (string)$companion['slug'];
			$map[$source] = $prefix . $source;
		}

		try {
			$register = $this->findOrCreateRegister(slug: $registerSlug, appSlug: $appSlug);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub pull: could not provision draft register: ' . $e->getMessage());
			return $map;
		}

		$createdIds = [];
		foreach ($companions as $companion) {
			$createdIds = array_merge($createdIds, $this->cloneCompanionSchema(companion: $companion, map: $map));
		}

		if ($createdIds !== []) {
			$this->attachSchemas(register: $register, schemaIds: $createdIds);
		}

		return $map;
	}//end reconcileCompanionSchemas()

	/**
	 * The template's companion schemas that carry a slug.
	 *
	 * @param array<string,mixed> $template The parsed clone-seam array.
	 *
	 * @return array<int|string,array<string,mixed>> The companion schemas, in template order.
	 */
	private function companionSchemasOf(array $template): array {
		$companions = [];
		if (is_array($template['companionSchemas'] ?? null) === true) {
			$companions = $template['companionSchemas'];
		}

		return array_filter(
			$companions,
			static fn (mixed $companion): bool => is_array($companion) === true && isset($companion['slug']) === true
		);
	}//end companionSchemasOf()

	/**
	 * Clone one companion schema under its namespaced slug.
	 *
	 * @param array<string,mixed>  $companion The companion schema.
	 * @param array<string,string> $map       Source-slug → namespaced-slug map.
	 *
	 * @return array<int,mixed> The created schema's id, or nothing when it could not be cloned.
	 */
	private function cloneCompanionSchema(array $companion, array $map): array {
		$source = (string)$companion['slug'];
		$blob   = $this->rewriteSchemaRefs(node: $companion, map: $map);
		if (is_array($blob) === false) {
			return [];
		}

		$blob['slug'] = $map[$source];
		if (isset($blob['version']) === false) {
			$blob['version'] = '0.1.0';
		}

		try {
			return [$this->schemaMapper->createFromArray(object: $blob)->getId()];
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub pull: could not clone schema "' . $source . '": ' . $e->getMessage());
			return [];
		}
	}//end cloneCompanionSchema()

	/**
	 * Attach the cloned schemas to the draft register.
	 *
	 * @param Register $register  The draft register.
	 * @param array<int,mixed>              $schemaIds The cloned schema ids.
	 *
	 * @return void
	 */
	private function attachSchemas(Register $register, array $schemaIds): void {
		try {
			$existing = (array)$register->getSchemas();
			$register->setSchemas(array_values(array_unique(array_merge($existing, $schemaIds))));
			$this->registerMapper->update($register);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq GitHub pull: could not attach schemas to draft register: ' . $e->getMessage());
		}
	}//end attachSchemas()

	/**
	 * Find or create a draft register at an exact slug.
	 *
	 * @param string $slug The register slug.
	 * @param string $appSlug The Application slug (for the title).
	 *
	 * @return \OCA\OpenRegister\Db\Register
	 */
	private function findOrCreateRegister(string $slug, string $appSlug): Register {
		try {
			return $this->registerMapper->find($slug, _multitenancy: false);
		} catch (Throwable) {
			// Not found — create it below.
		}

		return $this->registerMapper->createFromArray(
			[
				'slug' => $slug,
				'title' => 'Buildiq — ' . $appSlug . ' (pulled draft)',
				'description' => 'Draft register for a GitHub-pulled version of Buildiq app `' . $appSlug . '`.',
				'version' => '0.1.0',
				'schemas' => [],
			]
		);
	}//end findOrCreateRegister()

	/**
	 * Recursively rewrite manifest/schema `schema`/`relatedSchema` refs.
	 *
	 * @param mixed $node The node to rewrite.
	 * @param array<string,string> $map Source-slug → namespaced-slug map.
	 *
	 * @return mixed The rewritten node.
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function rewriteSchemaRefs(mixed $node, array $map): mixed {
		if (is_array($node) === false) {
			return $node;
		}

		foreach ($node as $key => $value) {
			if (($key === 'schema' || $key === 'relatedSchema') && is_string($value) === true && isset($map[$value]) === true) {
				$node[$key] = $map[$value];
				continue;
			}

			$node[$key] = $this->rewriteSchemaRefs(node: $value, map: $map);
		}

		return $node;
	}//end rewriteSchemaRefs()
}//end class
