<?php

/**
 * Buildiq Agent Run Reader
 *
 * Reads an Agent, its parent Application and the Agent's run history from OpenRegister, so the
 * agents controller holds only the access checks and the HTTP answers.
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
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use Throwable;

/**
 * Reads agents, their parent apps and their run history.
 *
 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
 */
final class AgentRunReader {
	/**
	 * Shared Buildiq register slug.
	 */
	private const REGISTER_SLUG = 'buildiq';

	/**
	 * Schema slug of the Agent object.
	 */
	private const AGENT_SCHEMA = 'buildAgent';

	/**
	 * Schema slug of the AgentRun object.
	 */
	private const AGENT_RUN_SCHEMA = 'agentRun';

	/**
	 * Constructor.
	 *
	 * @param RegisterStore $store OpenRegister's object service and the register and schema mappers.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterStore $store,
	) {
	}//end __construct()

	/**
	 * Load every `AgentRun` row belonging to the given agent uuid, newest first.
	 *
	 * OR's `searchObjects` does not reliably filter by relation-string
	 * equality on the `agentId` field (mirrors the same limitation
	 * `ApplicationVersionsController::index()` documents) — fetch every row
	 * in the `agentRun` schema and filter client-side. Cheap: run volume per
	 * agent is expected to stay small (design.md Risks — retention is a
	 * follow-up, not a v1 blocker).
	 *
	 * PROPAGATION IS DELIBERATE, AND IT IS THE SAFER OF THE TWO OPTIONS.
	 * `RegisterMapper::find()` / `SchemaMapper::find()` throw
	 * `DoesNotExistException` when the `buildiq` register or the `agentRun`
	 * schema is not installed, and `\Exception` when their RBAC check refuses
	 * — both are deployment faults, not "this agent has no runs". Swallowing
	 * them here and returning `[]` would render an empty run list that is
	 * indistinguishable from a genuinely empty history, in the one endpoint
	 * whose whole purpose is that agent runs are "transparently logged and
	 * reviewable". So they travel to `runs()`, whose `catch (Throwable)` logs
	 * the cause and answers HTTP 500 — the honest status for a broken
	 * install. This is why the sibling `loadAgent()` / `loadApplication()`
	 * helpers may return `null` and this one may not: there, `null` is
	 * translated to a 404 the caller can act on.
	 *
	 * @param string $agentUuid The Agent object uuid.
	 *
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the buildiq register or the agentRun schema is absent.
	 * @throws \Exception When the register/schema RBAC check refuses, or the object search fails.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	public function runsForAgent(string $agentUuid): array {
		return $this->runsOfAgent(rows: $this->agentRunRows(), agentUuid: $agentUuid);
	}//end runsForAgent()

	/**
	 * Every agentRun row in the buildiq register, as a list.
	 *
	 * @return array<int, mixed>
	 *
	 * @throws \OCP\AppFramework\Db\DoesNotExistException When the buildiq register or the agentRun schema is absent.
	 * @throws \Exception When the register/schema RBAC check refuses, or the object search fails.
	 */
	private function agentRunRows(): array {
		$registerId = $this->store->registerMapper->find(self::REGISTER_SLUG, _multitenancy: false)->getId();
		$schemaId = $this->store->schemaMapper->find(self::AGENT_RUN_SCHEMA, _multitenancy: false)->getId();

		$rows = $this->store->objectService->searchObjects(query: ['@self' => ['register' => $registerId, 'schema' => $schemaId]]);

		if (is_array($rows) === true) {
			return $rows;
		}

		return [];
	}//end agentRunRows()

	/**
	 * The rows that belong to one agent, newest first.
	 *
	 * @param array<int, mixed> $rows The agentRun rows.
	 * @param string $agentUuid The Agent object uuid.
	 *
	 * @return array<int, array<string, mixed>>
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function runsOfAgent(array $rows, string $agentUuid): array {
		$matching = [];
		foreach ($rows as $row) {
			$normalised = ObjectRecord::toArray(object: $row);
			if ((string)($normalised['agentId'] ?? '') !== $agentUuid) {
				continue;
			}

			$matching[] = $normalised;
		}

		usort(
			$matching,
			static fn (array $a, array $b): int => strcmp((string)($b['createdAt'] ?? ''), (string)($a['createdAt'] ?? ''))
		);

		// `$matching` is appended to with `[]=` and usort() reindexes in place,
		// so it is already a list.
		return $matching;
	}//end runsOfAgent()

	/**
	 * Load an Agent object by uuid.
	 *
	 * @param string $uuid The Agent object uuid.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	public function loadAgent(string $uuid): ?array {
		return $this->find(id: $uuid, schema: self::AGENT_SCHEMA);
	}//end loadAgent()

	/**
	 * Load the parent Application by slug.
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	public function loadApplication(string $slug): ?array {
		if ($slug === '') {
			return null;
		}

		return $this->find(id: $slug, schema: 'built-app');
	}//end loadApplication()

	/**
	 * Find one object in buildiq's register, or null when it is missing or cannot be read.
	 *
	 * @param string $id     The object's uuid or slug.
	 * @param string $schema The schema slug.
	 *
	 * @return array<string,mixed>|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 *
	 * @spec openspec/changes/archive/2026-07-24-agent-workspace/specs/agent-workspace/spec.md
	 */
	private function find(string $id, string $schema): ?array {
		try {
			$entity = $this->store->objectService->find(id: $id, options: new ObjectFindOptions(register: self::REGISTER_SLUG, schema: $schema));
		} catch (Throwable $e) {
			return null;
		}

		return match ($entity) {
			null => null,
			default => ObjectRecord::toArray(object: $entity),
		};
	}//end find()
}//end class
