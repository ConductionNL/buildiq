<?php

/**
 * Handler for the buildiq.listApps MCP tool.
 *
 * Returns matching virtual apps with source descriptors, applying an optional
 * status filter and a result-count cap.
 *
 * @category Service
 * @package  OCA\Buildiq\Mcp\Handler
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Mcp\Handler;
use OCA\Buildiq\Support\SlugSearch;

/**
 * Handles the buildiq.listApps tool invocation.
 */
class ListAppsHandler extends AbstractToolHandler {

	private const ITEMS_CAP = 20;

	private const APP_STATUSES = ['any', 'draft', 'published', 'archived'];

	/**
	 * Execute the listApps tool.
	 *
	 * @param array<string, mixed> $args Tool arguments (limit, statusFilter).
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function handle(array $args): array {
		$validation = $this->validateArgs(args: $args);
		if (isset($validation['error']) === true) {
			return $this->errorResult(error: 'invalid_arguments', message: $validation['error']);
		}

		if ($this->requireAuthenticatedUser() === null) {
			return $this->errorResult(error: 'forbidden', message: 'You must be signed in to list virtual apps.');
		}

		try {
			return $this->listApps(validation: $validation);
		} catch (\Throwable $e) {
			$this->logger->error('Buildiq MCP: listApps failed', ['exception' => $e->getMessage()]);
			return $this->errorResult(error: 'internal_error', message: 'Failed to retrieve virtual apps.');
		}//end try

	}//end handle()

	/**
	 * List the virtual apps the caller holds a role on, capped at the requested limit.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private function listApps(array $validation): array {
		$rawApps = array_slice(
			array: $this->authorisedApps(statusFilter: $validation['statusFilter']),
			offset: 0,
			length: min($validation['limit'], self::ITEMS_CAP)
		);

		$apps = [];
		$sources = [];
		foreach ($rawApps as $raw) {
			$mapped = $this->mapApplication(raw: $this->toArray(item: $raw));
			$apps[] = $mapped;
			$sources[] = $this->sourceDescriptor(uuid: $mapped['uuid'], slug: $mapped['slug'], label: $mapped['name']);
		}

		return ['success' => true, 'apps' => $apps, 'sources' => $sources];
	}//end listApps()

	/**
	 * The apps of the status the caller holds a role on.
	 *
	 * C1 fix: filter to apps the caller has at least one role on before
	 * the count cap applies, so the cap is against authorised results only.
	 *
	 * @param string $statusFilter The status to list, or `any`.
	 *
	 * @return array<int, mixed>
	 */
	private function authorisedApps(string $statusFilter): array {
		return array_values(
			array_filter(
				$this->searchApps(statusFilter: $statusFilter),
				fn (mixed $raw): bool => $this->requireAnyRoleOnApp(app: $this->toArray(item: $raw)) === null
			)
		);
	}//end authorisedApps()

	/**
	 * Search the built apps of the status.
	 *
	 * @param string $statusFilter The status to list, or `any`.
	 *
	 * @return array<int, mixed>
	 */
	private function searchApps(string $statusFilter): array {
		$filters = array_filter(['status' => $statusFilter], static fn (string $status): bool => $status !== 'any');

		// ADR-083 rule 1 / ADR-084: use the constructor-injected contract
		// rather than reaching into the container by string name.
		$rawApps = (new SlugSearch(register: self::REGISTER_SLUG, schema: 'built-app'))->run(
			objectService: $this->objectService,
			filters: $filters,
			rbac: true,
			multitenancy: false
		);

		if (is_array(value: $rawApps) === false) {
			return [];
		}

		return $rawApps;
	}//end searchApps()

	/**
	 * Validate and normalise arguments for the listApps tool.
	 *
	 * @param array<string, mixed> $args Raw tool arguments.
	 *
	 * @return array{limit?: int, statusFilter?: string, error?: string}
	 */
	private function validateArgs(array $args): array {
		$limit = self::limitOf(args: $args);
		if ($limit < 1 || $limit > 50) {
			return ['error' => "Invalid limit {$limit}."];
		}

		$statusFilter = (string)($args['statusFilter'] ?? 'any');
		if (in_array(needle: $statusFilter, haystack: self::APP_STATUSES, strict: true) === false) {
			return ['error' => "Invalid statusFilter '{$statusFilter}'."];
		}

		return ['limit' => $limit, 'statusFilter' => $statusFilter];
	}//end validateArgs()

	/**
	 * The requested limit, or the items cap when none is given.
	 *
	 * @param array<string, mixed> $args The tool arguments.
	 *
	 * @return int
	 */
	private static function limitOf(array $args): int {
		if (isset($args['limit']) === true) {
			return (int)$args['limit'];
		}

		return self::ITEMS_CAP;
	}//end limitOf()

	/**
	 * Map a raw Application object/array into the compact representation returned by listApps.
	 *
	 * @param mixed $raw Raw OR Application entity, array, or any JSON-serialisable value.
	 *
	 * @return array{uuid: string, slug: string, name: string, description: string, status: string, version: string}
	 */
	private function mapApplication(mixed $raw): array {
		$app = $this->toArray(item: $raw);
		$slug = (string)($app['slug'] ?? '');
		return [
			'uuid' => $this->extractUuid(item: $app),
			'slug' => $slug,
			'name' => (string)($app['name'] ?? $slug),
			'description' => (string)($app['description'] ?? ''),
			'status' => (string)($app['status'] ?? 'draft'),
			'version' => (string)($app['version'] ?? ''),
		];

	}//end mapApplication()
}//end class
