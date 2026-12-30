<?php

/**
 * Buildiq automation channel collector.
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

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Collects an application's automations for the repo export.
 *
 * Split out of `AppRepoSerializer` for size, with no change in behaviour.
 *
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */
class AutomationChannelCollector {
	/**
	 * Maximum entries collected per channel.
	 *
	 * @var int
	 */
	private const MAX_CHANNEL_ENTRIES = 256;

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface               $logger         PSR logger (server-side diagnostics only).
	 * @param RegisterSlugResolverInterface $slugResolver   Which slug the connector register answers to on THIS instance.
	 * @param ObjectServiceInterface|null   $objectService  Reads connector objects; null collects nothing.
	 * @param AppRepoPayloadSafety          $payloadSafety  Path-safety and secret-redaction primitives.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly RegisterSlugResolverInterface $slugResolver,
		private readonly ?ObjectServiceInterface $objectService = null,
		private readonly AppRepoPayloadSafety $payloadSafety = new AppRepoPayloadSafety(),
	) {
	}//end __construct()

	/**
	 * Collect the application's automations, selected by `applicationSlug`.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,array<string,mixed>> Automation blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	public function collect(string $slug): array {
		// Buildiq's own register is renamed from `openbuild` per instance, so resolve it like the connector register.
		$registerSlug = $this->slugResolver->resolve(canonical: 'buildiq');
		if ($slug === '' || $this->objectService === null || $registerSlug->isResolved() === false) {
			return [];
		}

		try {
			$results = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => $registerSlug->slug,
						'schema' => 'automation',
						'applicationSlug' => $slug,
					],
					'limit' => self::MAX_CHANNEL_ENTRIES,
				]
			);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq AppRepoSerializer: automations for "' . $slug . '" not resolvable: ' . $e->getMessage()
			);
			return [];
		}

		return $this->automationsBySlug(results: (array)$results);
	}//end collect()

	/**
	 * The automation payloads found, keyed by slug; a result without a payload
	 * or with an unsafe slug is left out.
	 *
	 * @param array<int|string,mixed> $results The findAll results.
	 *
	 * @return array<string,array<string,mixed>> Automation blobs keyed by slug.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private function automationsBySlug(array $results): array {
		$out = [];
		foreach ($results as $result) {
			$payload = self::automationPayload(result: $result);
			if ($payload === null) {
				continue;
			}

			$automationSlug = (string)($payload['slug'] ?? '');
			if ($this->payloadSafety->isSafeSlug(slug: $automationSlug) === false) {
				continue;
			}

			$out[$automationSlug] = $payload;
		}

		return $out;
	}//end automationsBySlug()

	/**
	 * The payload of one findAll result: an entity's object, an array as is,
	 * null for anything else.
	 *
	 * @param mixed $result One findAll result.
	 *
	 * @return array<string,mixed>|null The payload.
	 *
	 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
	 */
	private static function automationPayload(mixed $result): ?array {
		if (is_object($result) === true && method_exists($result, 'getObject') === true) {
			return (array)$result->getObject();
		}

		if (is_array($result) === true) {
			return $result;
		}

		return null;
	}//end automationPayload()
}//end class
