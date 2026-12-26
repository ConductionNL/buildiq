<?php

/**
 * Buildiq OpenRegister Aggregation Gateway
 *
 * Runs a scalar aggregation through OpenRegister's in-process aggregation
 * runner. OpenRegister publishes no aggregation method on
 * `OCA\OpenRegister\Contract\ObjectServiceInterface`. The only aggregation
 * surface is the REST endpoint and the `Service\Aggregation\AggregationRunner`
 * behind it, so the runner is resolved duck-typed, the same way this app
 * already reaches `ObjectEventSubscription`. When it is absent the gateway
 * returns null and the caller renders an honest empty state rather than a
 * guessed number.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Dashboard
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-each-openregister-endpoint-is-queried-in-its-own-filter-grammar
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Dashboard;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * OpenRegister-backed implementation of {@see AggregationGateway}.
 */
class OpenRegisterAggregationGateway implements AggregationGateway {
	/**
	 * OpenRegister's ad-hoc aggregation runner.
	 */
	private const RUNNER_CLASS = '\\OCA\\OpenRegister\\Service\\Aggregation\\AggregationRunner';

	/**
	 * OpenRegister's validated aggregation query value object.
	 */
	private const QUERY_CLASS = '\\OCA\\OpenRegister\\Search\\Service\\Aggregation\\AggregationQuery';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Server container, used to resolve OpenRegister's runner.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Run a scalar aggregation.
	 *
	 * @param string $register Register slug.
	 * @param string $schema Schema slug.
	 * @param array<string,mixed> $requestParams Aggregations request params; filter map nested under `filter`.
	 *
	 * @return int|float|null The aggregated value, or null when it cannot be computed.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess)
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-each-openregister-endpoint-is-queried-in-its-own-filter-grammar
	 */
	#[\Override]
	public function value(string $register, string $schema, array $requestParams): int|float|null {
		$runnerClass = self::RUNNER_CLASS;
		$queryClass = self::QUERY_CLASS;

		if (class_exists($runnerClass) === false || class_exists($queryClass) === false) {
			$this->logger->debug(
				'Buildiq: OpenRegister aggregation runner unavailable; widget renders an empty state.'
			);
			return null;
		}

		try {
			$envelope = $this->runQuery(refs: ['register' => $register, 'schema' => $schema], requestParams: $requestParams);
		} catch (\Throwable $e) {
			$this->logger->warning(
				'Buildiq: aggregation for a promoted dashboard widget failed: ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}

		return self::scalarOf(envelope: $envelope);
	}//end value()

	/**
	 * Build the aggregation query from the request params and run it ad hoc.
	 *
	 * The widget's params map one to one onto the query:
	 * - `metric` is the aggregation to compute, `count` when the widget names none;
	 * - `field` is the property the metric reads, absent for a plain count;
	 * - `filter` narrows the rows first, and anything that is not a list of
	 *   conditions counts as no filter at all.
	 * The query and the runner are looked up by class name, so this gateway still
	 * loads on an OpenRegister without the aggregation runner; the caller checks
	 * that both classes exist before it gets here.
	 *
	 * @param array{register: string, schema: string} $refs          Register and schema reference.
	 * @param array<string, mixed>                    $requestParams `{metric?, field?, filter?}` from the widget.
	 *
	 * @return mixed The runner's envelope.
	 *
	 * @throws \Throwable When the container, the query or the runner fails.
	 */
	private function runQuery(array $refs, array $requestParams): mixed {
		$queryClass = self::QUERY_CLASS;
		$filter = ($requestParams['filter'] ?? []);
		if (is_array($filter) === false) {
			$filter = [];
		}

		$query = $queryClass::create(metric: (string)($requestParams['metric'] ?? 'count'), field: ($requestParams['field'] ?? null), filter: $filter);

		return $this->container->get(self::RUNNER_CLASS)->runAdhocByRef(registerRef: $refs['register'], schemaRef: $refs['schema'], query: $query);
	}//end runQuery()

	/**
	 * The aggregated number in a runner's envelope, or null when it holds none.
	 *
	 * @param mixed $envelope The runner's answer: `{value: number|numeric-string, ...}`.
	 *
	 * @return int|float|null
	 *
	 * @spec openspec/changes/archive/2026-11-24-publish-widgets-to-nc-dashboard/specs/nc-dashboard-widgets/spec.md#requirement-each-openregister-endpoint-is-queried-in-its-own-filter-grammar
	 */
	private static function scalarOf(mixed $envelope): int|float|null {
		if (is_array($envelope) === false) {
			return null;
		}

		return self::numberOf(value: ($envelope['value'] ?? null));
	}//end scalarOf()

	/**
	 * An int or float as it is, a numeric string as its number, anything else null.
	 *
	 * @param mixed $value The envelope's value.
	 *
	 * @return int|float|null
	 */
	private static function numberOf(mixed $value): int|float|null {
		if (is_int($value) === true || is_float($value) === true) {
			return $value;
		}

		if (is_numeric($value) === true) {
			return (+$value);
		}

		return null;
	}//end numberOf()
}//end class
