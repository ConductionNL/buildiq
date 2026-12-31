<?php

/**
 * Handler for the buildiq.promoteVersion MCP tool.
 *
 * Promotes a virtual app from one version (e.g. development) to its downstream
 * target (e.g. production) using the configured strategy.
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

use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\Buildiq\Service\AdminBypass;

/**
 * Handles the buildiq.promoteVersion tool invocation.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
 */
class PromoteVersionHandler extends AbstractToolHandler {

	private const PROMOTE_STRATEGIES = ['empty-start', 'start-with-source-data', 'migrate-existing-data'];

	/**
	 * Execute the promoteVersion tool.
	 *
	 * @param array<string, mixed> $args Tool arguments (appSlug, sourceVersionSlug, strategy).
	 *
	 * @return array<string, mixed>
	 */
	#[\Override]
	public function handle(array $args): array {
		$validation = $this->validateArgs(args: $args);
		if (isset($validation['error']) === true) {
			return $this->errorResult(error: 'invalid_arguments', message: $validation['error']);
		}

		$appSlug = $validation['appSlug'];
		$sourceVersionSlug = $validation['sourceVersionSlug'];

		// Spec REQ-OBVP-007 — NC admins are NOT auto-granted; caller must hold
		// an explicit owners or editors entry on the Application.
		$rbacError = $this->requireWriteRole(appSlug: $appSlug, adminBypass: AdminBypass::Denied);
		if ($rbacError !== null) {
			return $rbacError;
		}

		try {
			return $this->promote(validation: $validation);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq MCP: promoteVersion failed',
				['appSlug' => $appSlug, 'source' => $sourceVersionSlug, 'exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]
			);
			return $this->errorResult(error: 'promote_failed', message: 'Failed to promote version. See server logs for details.');
		}//end try

	}//end handle()

	/**
	 * Promote the source version along its promotesTo chain.
	 *
	 * @param array<string, mixed> $validation The validated tool arguments.
	 *
	 * @return array<string, mixed>
	 */
	private function promote(array $validation): array {
		$appSlug = $validation['appSlug'];
		$sourceVersionSlug = $validation['sourceVersionSlug'];
		$strategy = $validation['strategy'];

		// ADR-083 rule 1 / ADR-084: use the constructor-injected contract
		// rather than reaching into the container by string name.
		$objectService = $this->objectService;

		$loaded = $this->loadVersion(objectService: $objectService, appSlug: $appSlug, versionSlug: $sourceVersionSlug);
		if (isset($loaded['error']) === true) {
			return $this->errorResult(error: $loaded['error'], message: $loaded['message']);
		}

		$source = $loaded['version'];
		if ($this->hasPromoteTarget(source: $source) === false) {
			return $this->errorResult(
				error: 'no_promote_target',
				message: "Version '{$sourceVersionSlug}' has no downstream target."
			);
		}

		$promotionService = $this->container->get(VersionPromotionServiceInterface::class);
		$updatedTarget = $promotionService->promote($source, $strategy);

		return $this->promotedResult(
			promotion: ['source' => $source, 'target' => $updatedTarget, 'strategy' => $strategy, 'sourceSlug' => $sourceVersionSlug],
			loaded: $loaded + ['appSlug' => $appSlug]
		);
	}//end promote()

	/**
	 * Whether the source version names a downstream promotion target.
	 *
	 * @param array<string, mixed> $source The source version.
	 *
	 * @return bool
	 */
	private function hasPromoteTarget(array $source): bool {
		return ($source['promotesTo'] ?? null) !== null && $source['promotesTo'] !== '';
	}//end hasPromoteTarget()

	/**
	 * Build the success payload of a promotion.
	 *
	 * @param array<string, mixed> $promotion The source, updated target, strategy and source slug.
	 * @param array<string, mixed> $loaded    The loaded source version context plus the app slug.
	 *
	 * @return array<string, mixed>
	 */
	private function promotedResult(array $promotion, array $loaded): array {
		$source = $promotion['source'];

		return [
			'success' => true,
			'promoted' => true,
			'strategy' => $promotion['strategy'],
			'from' => ['uuid' => $this->extractUuid(item: $source), 'slug' => $promotion['sourceSlug']],
			'to' => $this->targetSummary(target: $promotion['target']),
			'sources' => [$this->sourceDescriptor(uuid: $loaded['appUuid'], slug: $loaded['appSlug'], label: $loaded['appName'])],
		];
	}//end promotedResult()

	/**
	 * Describe the promoted target version.
	 *
	 * @param array<string, mixed> $target The updated target version.
	 *
	 * @return array<string, string>
	 */
	private function targetSummary(array $target): array {
		return [
			'uuid' => $this->extractUuid(item: $target),
			'slug' => (string)($target['slug'] ?? ''),
			'status' => (string)($target['status'] ?? ''),
		];
	}//end targetSummary()

	/**
	 * Validate and extract typed arguments for promoteVersion.
	 *
	 * @param array<string, mixed> $args Raw tool arguments.
	 *
	 * @return array{appSlug?: string, sourceVersionSlug?: string, strategy?: string, error?: string}
	 */
	private function validateArgs(array $args): array {
		['appSlug' => $appSlug, 'sourceVersionSlug' => $sourceVersionSlug, 'strategy' => $strategy] = self::givenArgs(args: $args);

		if ($this->isGivenSlug(slug: $appSlug) === false) {
			return ['error' => "Invalid appSlug '{$appSlug}'."];
		}

		if ($this->isGivenSlug(slug: $sourceVersionSlug) === false) {
			return ['error' => "Invalid sourceVersionSlug '{$sourceVersionSlug}'."];
		}

		if (in_array(needle: $strategy, haystack: self::PROMOTE_STRATEGIES, strict: true) === false) {
			return ['error' => "Invalid strategy '{$strategy}'."];
		}

		return ['appSlug' => $appSlug, 'sourceVersionSlug' => $sourceVersionSlug, 'strategy' => $strategy];

	}//end validateArgs()

	/**
	 * The three arguments as strings, the strategy defaulting to empty-start.
	 *
	 * @param array<string, mixed> $args The tool arguments.
	 *
	 * @return array{appSlug: string, sourceVersionSlug: string, strategy: string}
	 */
	private static function givenArgs(array $args): array {
		return [
			'appSlug' => (string)($args['appSlug'] ?? ''),
			'sourceVersionSlug' => (string)($args['sourceVersionSlug'] ?? ''),
			'strategy' => (string)($args['strategy'] ?? 'empty-start'),
		];
	}//end givenArgs()

	/**
	 * Whether a slug argument is given and well-formed.
	 *
	 * @param string $slug The slug.
	 *
	 * @return bool
	 */
	private function isGivenSlug(string $slug): bool {
		return $slug !== '' && $this->isValidSlug(candidate: $slug) === true;
	}//end isGivenSlug()
}//end class
