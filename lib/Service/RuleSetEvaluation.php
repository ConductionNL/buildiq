<?php

/**
 * Buildiq RuleSetEvaluation
 *
 * One evaluation of a rule set: which rule set, against which payload, and how.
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
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;

/**
 * A rule set evaluated against one payload.
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */
final class RuleSetEvaluation {

	/**
	 * When the evaluation started (microtime), for its time budget.
	 *
	 * @var float
	 */
	public readonly float $startedAt;

	/**
	 * Constructor.
	 *
	 * @param string                $ruleSetSlug The RuleSet slug.
	 * @param array<string,mixed>   $payload     The input payload.
	 * @param RuleEvaluationOptions $options     Version, dry-run, PII masking and preview.
	 *
	 * @return void
	 */
	public function __construct(
		public readonly string $ruleSetSlug,
		public readonly array $payload,
		public readonly RuleEvaluationOptions $options,
	) {
		$this->startedAt = microtime(true);
	}//end __construct()
}//end class
