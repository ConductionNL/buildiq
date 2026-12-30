<?php

/**
 * Buildiq RuleBundles
 *
 * Reads a rule set and the rules that belong to it for the rule engine: the
 * active rule set of a slug, the bundle of a rule set another app resolved,
 * and the bundle of a slug served from the hot-reload cache or OpenRegister.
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
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use Psr\Log\LoggerInterface;

/**
 * Loads rule sets and their rules for RuleEngineService.
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
 */
final class RuleBundles {

	private const CONDITION_RULE_SCHEMA = 'condition-action-rule';

	/**
	 * Constructor.
	 *
	 * @param RuleObjectReader $reader Organisation-scoped reads of rule-engine objects (REQ-BRE-007).
	 * @param StoredDecisionTables $tables A rule set's decision table, held in OpenRegister's decision-tables register (decision 196).
	 * @param RuleSetCacheManager $cacheManager Hot-reload bundle cache.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RuleObjectReader $reader,
		private readonly StoredDecisionTables $tables,
		private readonly RuleSetCacheManager $cacheManager,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * The one active rule set with the slug, or null when there is none or more than one.
	 *
	 * @param string $slug The rule set slug.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	public function activeRuleSet(string $slug): ?array {
		$active = array_values(
			array_filter(
				$this->reader->findAsSystem(schema: RuleEngineServiceInterface::RULE_SET_SCHEMA, filters: ['slug' => $slug]),
				static fn (array $row): bool => ($row['slug'] ?? null) === $slug && ($row['status'] ?? '') === 'active'
			)
		);
		if (count($active) > 1) {
			$this->logger->warning('Buildiq: more than one active rule set has slug "' . $slug . '"; another app is not given either');
		}

		if (count($active) !== 1) {
			return null;
		}

		return $active[0];
	}//end activeRuleSet()

	/**
	 * The bundle of a rule set resolved for a calling app, read without a person's scope.
	 *
	 * Condition-action rules are kept only when they belong to the rule set's
	 * own organisation, so another organisation's rules under the same slug
	 * never join the evaluation.
	 *
	 * @param array<string,mixed> $ruleSet The resolved rule set.
	 *
	 * @return array{ruleSet:array<string,mixed>,decisionTables:array<int,mixed>,conditionRules:array<int,mixed>}
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function resolvedBundle(array $ruleSet): array {
		$organisation = self::organisationOf(row: $ruleSet);
		$rules = array_values(
			array_filter(
				$this->reader->findAsSystem(schema: self::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => (string)($ruleSet['slug'] ?? '')]),
				static fn (array $rule): bool => self::organisationOf(row: $rule) === $organisation
			)
		);

		return [
			'ruleSet' => $ruleSet,
			'decisionTables' => $this->tables->forRuleSet(ruleSet: $ruleSet),
			'conditionRules' => $rules,
		];

	}//end resolvedBundle()

	/**
	 * The organisation an OpenRegister object belongs to, or '' when it names none.
	 *
	 * @param array<string,mixed> $row The object.
	 *
	 * @return string
	 */
	private static function organisationOf(array $row): string {
		$self = $row['@self'] ?? [];
		if (is_array($self) === false) {
			return '';
		}

		return (string)($self['organisation'] ?? '');

	}//end organisationOf()

	/**
	 * Load (and cache) a RuleSet bundle: the RuleSet plus its tables/rules.
	 *
	 * Every read goes through {@see RuleObjectReader}, which applies the
	 * schema's RBAC and the caller's organisation (REQ-BRE-007): a rule set
	 * held by another organisation resolves to null, so the caller answers 404.
	 * The decision table is then read from OpenRegister's decision-tables
	 * register under a key derived from that resolved rule set, so it is only
	 * reachable through a rule set the caller could already see.
	 *
	 * The rule set itself is read on every call, never from the cache. The
	 * cache is distributed and shared by every caller, so a bundle keyed by
	 * slug alone handed the first caller's rule set to everyone for the TTL.
	 * The key now carries the resolved rule set's identity, and only its
	 * tables and rules are served from it.
	 *
	 * @param string $slug The RuleSet slug.
	 * @param string|null $version Optional pinned version.
	 *
	 * @return array{ruleSet:array<string,mixed>,decisionTables:array<int,mixed>,conditionRules:array<int,mixed>}|null
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	public function loadBundle(string $slug, ?string $version): ?array {
		$ruleSet = $this->findOne(schema: RuleEngineServiceInterface::RULE_SET_SCHEMA, filters: ['slug' => $slug]);
		if ($ruleSet === null) {
			return null;
		}

		if ($version !== null && (string)($ruleSet['version'] ?? '') !== $version) {
			// Pinned version requested but the active row is a different one.
			// Without version-history storage we only serve the active row, so
			// a mismatch is a not-found for the pinned request.
			return null;
		}

		$cacheKey = $slug . '#' . $this->identityOf(ruleSet: $ruleSet);
		$cached = $this->cacheManager->get($cacheKey, $version);
		if ($cached !== null) {
			$cached['ruleSet'] = $ruleSet;
			return $cached;
		}

		$bundle = [
			'ruleSet' => $ruleSet,
			'ruleType' => (string)($ruleSet['ruleType'] ?? 'decision-table'),
			'decisionTables' => $this->tables->forRuleSet(ruleSet: $ruleSet),
			'conditionRules' => $this->findMany(schema: self::CONDITION_RULE_SCHEMA, filters: ['ruleSetId' => $slug]),
		];

		$this->cacheManager->set($cacheKey, $bundle, $version);
		return $bundle;
	}//end loadBundle()

	/**
	 * What tells this rule set apart from another organisation's rule set with
	 * the same slug: its object id, and its organisation and version.
	 *
	 * @param array<string,mixed> $ruleSet The resolved rule set.
	 *
	 * @return string
	 */
	private function identityOf(array $ruleSet): string {
		$self = [];
		if (is_array($ruleSet['@self'] ?? null) === true) {
			$self = $ruleSet['@self'];
		}

		return implode(
			'|',
			[
				(string)($ruleSet['id'] ?? ($self['id'] ?? ($self['uuid'] ?? ''))),
				(string)($self['organisation'] ?? ''),
				(string)($ruleSet['version'] ?? ''),
			]
		);
	}//end identityOf()

	/**
	 * Find a single object by schema + filters in the shared register.
	 *
	 * @param string $schema The schema slug.
	 * @param array<string,mixed> $filters Equality filters.
	 *
	 * @return array<string,mixed>|null
	 */
	private function findOne(string $schema, array $filters): ?array {
		$rows = $this->findMany(schema: $schema, filters: $filters, limit: 1);
		if ($rows === []) {
			return null;
		}

		return $rows[0];
	}//end findOne()

	/**
	 * Find objects by schema + filters in the shared register, scoped to the
	 * caller's organisation and the schema's RBAC (REQ-BRE-007).
	 *
	 * @param string $schema The schema slug.
	 * @param array<string,mixed> $filters Equality filters.
	 * @param int|null $limit Optional row limit.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	private function findMany(string $schema, array $filters, ?int $limit = null): array {
		return $this->reader->findScoped(schema: $schema, filters: $filters, limit: $limit);
	}//end findMany()
}//end class
