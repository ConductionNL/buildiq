<?php

/**
 * Buildiq RuleEvaluationOptions
 *
 * How one rule-set evaluation runs: which version, whether it may act, whether
 * its log masks personal data, and whether it is a live form preview.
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

namespace OCA\Buildiq\Kernel\Values;

/**
 * The optional settings of one rule-set evaluation.
 *
 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#5.1
 */
final class RuleEvaluationOptions {

	/**
	 * Whether side-effecting actions are suppressed (a dry run, and so a preview).
	 *
	 * @var bool
	 */
	public readonly bool $dryRun;

	/**
	 * Whether the audit log masks PII fields.
	 *
	 * @var bool
	 */
	public readonly bool $maskPii;

	/**
	 * Whether this is a live form preview: no execution log entry is written.
	 *
	 * @var bool
	 */
	public readonly bool $preview;

	/**
	 * Constructor.
	 *
	 * @param string|null    $version   Pinned version (null: the active one).
	 * @param EvaluationMode $mode      Whether the run acts, only reports (dry run) or is a form preview.
	 * @param PiiMasking     $pii       Whether the audit log masks PII fields.
	 * @param string         $callerApp The app that asked through RuleEvaluationRequestedEvent;
	 *                                  empty for an evaluation through the API (REQ-BQRX-002).
	 *
	 * @return void
	 */
	public function __construct(
		public readonly ?string $version = null,
		public readonly EvaluationMode $mode = EvaluationMode::Live,
		public readonly PiiMasking $pii = PiiMasking::Masked,
		public readonly string $callerApp = '',
	) {
		$this->dryRun = ($mode !== EvaluationMode::Live);
		$this->maskPii = ($pii === PiiMasking::Masked);
		$this->preview = ($mode === EvaluationMode::Preview);
	}//end __construct()

	/**
	 * The evaluation options a request asks for: preview or dry-run mode, and a pinned version.
	 *
	 * @param array<string,mixed> $params The request parameters (`mode`, `dryRun`, `version`).
	 *
	 * @return self The options.
	 *
	 * @spec openspec/changes/archive/2026-06-14-business-rules-engine/tasks.md#9.1
	 */
	public static function fromRequest(array $params): self {
		$mode = match (true) {
			($params['mode'] ?? null) === 'preview' => EvaluationMode::Preview,
			(bool)($params['dryRun'] ?? false) === true => EvaluationMode::DryRun,
			default => EvaluationMode::Live,
		};

		$version = null;
		if (isset($params['version']) === true) {
			$version = (string)$params['version'];
		}

		return new self(version: $version, mode: $mode);
	}//end fromRequest()
}//end class
