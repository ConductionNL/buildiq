<?php

/**
 * Buildiq RuleObjectReader
 *
 * The one read path for rule-engine objects (rule sets, decision tables,
 * condition-action rules, test cases), scoped to the caller's organisation
 * (REQ-BRE-007, buildiq#988).
 *
 * The `buildiq` register is system-wide, so resolving it through the
 * organisation filter throws for a caller outside the organisation that
 * holds it. That is why the reads used to switch the filter off altogether,
 * which let every signed-in user read and evaluate every rule set on the
 * instance. The filter belongs on the OBJECTS, not on the register: the
 * register and schema are looked up once with the filter off, and the object
 * search then runs with it on, the same split `ApplicationsController`
 * uses for the app routes.
 *
 * The schema is resolved within the register (a slug such as `rule-test-case`
 * is not unique across apps), and an ambiguous or missing schema reads as
 * nothing rather than as some other app's schema.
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

use OCA\Buildiq\Kernel\Contracts\RuleObjectReaderInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Organisation-scoped reads of rule-engine objects in the `buildiq` register.
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
 */
class RuleObjectReader implements RuleObjectReaderInterface {

	/**
	 * Resolved `[registerId, schemaId]` per schema slug, or null when the
	 * schema cannot be resolved, for the life of the request.
	 *
	 * @var array<string,array{0:int,1:int}|null>
	 */
	private array $scopes = [];

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService  OpenRegister object service.
	 * @param RegisterMapper         $registerMapper OpenRegister register lookup.
	 * @param SchemaMapper           $schemaMapper   OpenRegister schema lookup.
	 * @param LoggerInterface        $logger         PSR logger.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * Objects of a rule-engine schema matching equality filters, as arrays.
	 *
	 * Schema RBAC and the caller's organisation both apply: an object held by
	 * another organisation is not returned. A lookup or search failure reads as
	 * no rows, so a caller answers "not found" rather than falling back to an
	 * unscoped read. It never throws.
	 *
	 * @param string              $schema  The schema slug.
	 * @param array<string,mixed> $filters Equality filters on object fields.
	 * @param int|null            $limit   Optional row cap.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-007-per-tenant-isolation-and-multitenancy
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	public function findScoped(string $schema, array $filters, ?int $limit = null): array {
		return $this->find(schema: $schema, filters: $filters, limit: $limit, scoped: true);

	}//end findScoped()

	/**
	 * Objects of a rule-engine schema matching equality filters, read as the system.
	 *
	 * For the one path that serves another app rather than a person
	 * (rules-evaluation-for-other-apps D1): neither schema RBAC nor an
	 * organisation applies, so the caller MUST check what it may hand out
	 * before using a row. Read only; nothing is written this way.
	 *
	 * @param string              $schema  The schema slug.
	 * @param array<string,mixed> $filters Equality filters on object fields.
	 * @param int|null            $limit   Optional row cap.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @spec openspec/changes/rules-evaluation-for-other-apps/specs/rules-evaluation-for-other-apps/spec.md#requirement-another-app-evaluates-a-rule-set-through-a-typed-command-req-bqrx-002
	 */
	public function findAsSystem(string $schema, array $filters, ?int $limit = null): array {
		return $this->find(schema: $schema, filters: $filters, limit: $limit, scoped: false);

	}//end findAsSystem()

	/**
	 * The search behind findScoped() and findAsSystem().
	 *
	 * @param string              $schema  The schema slug.
	 * @param array<string,mixed> $filters Equality filters on object fields.
	 * @param int|null            $limit   Optional row cap.
	 * @param bool                $scoped  Whether schema RBAC and the caller's organisation apply.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) The flag is private and named at each call.
	 */
	private function find(string $schema, array $filters, ?int $limit, bool $scoped): array {
		$scope = $this->scopeOf(schema: $schema);
		if ($scope === null) {
			return [];
		}

		$filters['@self'] = ['register' => $scope[0], 'schema' => $scope[1]];

		try {
			$results = $this->objectService->searchObjects(query: $filters, _rbac: $scoped, _multitenancy: $scoped);
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: rule-engine search failed',
				['schema' => $schema, 'exception' => $e->getMessage()]
			);
			return [];
		}

		return self::rowsOf(results: $results, limit: $limit);

	}//end find()

	/**
	 * The search results as non-empty arrays, at most `$limit` of them.
	 *
	 * @param mixed    $results What the search returned.
	 * @param int|null $limit   Optional row cap.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private static function rowsOf(mixed $results, ?int $limit): array {
		if (is_array($results) === false) {
			return [];
		}

		$rows = array_map(static fn (mixed $row): array => ObjectRecord::toArray(object: $row), array_values($results));
		$rows = array_values(array_filter($rows, static fn (array $row): bool => $row !== []));
		if ($limit !== null) {
			$rows = array_slice($rows, 0, $limit);
		}

		return $rows;
	}//end rowsOf()

	/**
	 * The `buildiq` register id and the id of one of its schemas.
	 *
	 * The lookup runs with the organisation filter off because the register is
	 * system-wide; only the object search that follows is organisation-scoped.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return array{0:int,1:int}|null Null when the register or schema cannot be resolved.
	 */
	private function scopeOf(string $schema): ?array {
		if (array_key_exists($schema, $this->scopes) === true) {
			return $this->scopes[$schema];
		}

		$scope = $this->lookupScope(schema: $schema);
		if ($scope === null) {
			$this->logger->warning('Buildiq: rule-engine schema "' . $schema . '" is not resolvable in the buildiq register');
		}

		$this->scopes[$schema] = $scope;
		return $scope;

	}//end scopeOf()

	/**
	 * Read the register id and schema id of a schema slug in the buildiq register.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return array{0:int,1:int}|null Null when the register or schema cannot be resolved.
	 */
	private function lookupScope(string $schema): ?array {
		try {
			$register = $this->registerMapper->find(RuleEngineService::REGISTER_SLUG, _multitenancy: false);
			$schemaId = $this->schemaIdInRegister(schema: $schema, held: ($register->getSchemas() ?? []));
			if ($schemaId !== null) {
				return [(int)$register->getId(), $schemaId];
			}
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: could not resolve the rule-engine register or schema',
				['schema' => $schema, 'exception' => $e->getMessage()]
			);
		}

		return null;
	}//end lookupScope()

	/**
	 * The id of the schema with this slug that the register holds.
	 *
	 * The register lists schemas by id, or by slug for an older import.
	 *
	 * @param string            $schema The schema slug.
	 * @param array<int,mixed>  $held   The register's schema entries.
	 *
	 * @return int|null Null when none or more than one schema matches.
	 */
	private function schemaIdInRegister(string $schema, array $held): ?int {
		$held = array_map('strval', $held);
		$candidates = $this->candidateIds(schema: $schema);
		$inRegister = array_values(array_unique(array_intersect($candidates, $held)));
		if ($inRegister === [] && in_array($schema, $held, true) === true && count($candidates) === 1) {
			$inRegister = $candidates;
		}

		return self::soleId(ids: $inRegister);

	}//end schemaIdInRegister()

	/**
	 * Every schema id, as a string, that the slug resolves to in any register.
	 *
	 * @param string $schema The schema slug.
	 *
	 * @return array<int,string>
	 */
	private function candidateIds(string $schema): array {
		$candidates = [];
		foreach ($this->schemaMapper->findIdsBySlugs([$schema]) as $ids) {
			foreach ($ids as $id) {
				$candidates[] = (string)$id;
			}
		}

		return $candidates;
	}//end candidateIds()

	/**
	 * The one id of a list, or null when it holds none or several.
	 *
	 * @param array<int,string> $ids The ids.
	 *
	 * @return int|null
	 */
	private static function soleId(array $ids): ?int {
		if (count($ids) !== 1) {
			return null;
		}

		return (int)$ids[0];
	}//end soleId()
}//end class
