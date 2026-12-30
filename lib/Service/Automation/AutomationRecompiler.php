<?php

/**
 * Automation Recompiler
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Compiles and applies an automation and saves its provenance. A combination the compiler refuses is answered as 422, not 500.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationShapeException;
use OCA\Buildiq\Kernel\Contracts\AutomationCompilerServiceInterface;
use OCA\Buildiq\Kernel\Contracts\AutomationWriteServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;

/**
 * Compile, apply and persist an automation's provenance.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class AutomationRecompiler {
	/**
	 * Constructor.
	 *
	 * @param AutomationCompilerServiceInterface $compiler     Compiler and applier.
	 * @param AutomationWriteServiceInterface    $writeService Write path for the saved automation.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		private readonly AutomationCompilerServiceInterface $compiler,
		private readonly AutomationWriteServiceInterface $writeService,
	) {
	}//end __construct()

	/**
	 * Compile + apply + persist an automation, answering the uniform success envelope.
	 *
	 * The caller has already passed the permission check; the save runs in system context.
	 *
	 * @param array<string,mixed> $automation The (possibly enabled/disabled-mutated) automation.
	 *
	 * @return JSONResponse The saved automation, or a 422 for a refused combination.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function recompile(array $automation): JSONResponse {
		$priorProvenance = self::priorProvenance(automation: $automation);

		try {
			$plan       = $this->compiler->compile(automation: $automation);
			$provenance = $this->compiler->apply(automation: $automation, plan: $plan, priorProvenance: $priorProvenance);
		} catch (UnsupportedAutomationShapeException $e) {
			return new JSONResponse(
				data: ['error' => $e->getErrorCode(), 'detail' => $e->getMessage()],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		// Logic-script-step D6: the author of the last code change outlives a recompile.
		$automation['provenance'] = $provenance + array_intersect_key($priorProvenance, [ScriptSteps::AUTHOR_KEY => true]);
		return $this->save(automation: $automation);
	}//end recompile()

	/**
	 * The automation's provenance before this compile, empty when it has none.
	 *
	 * @param array<string,mixed> $automation The automation.
	 *
	 * @return array<string,mixed>
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private static function priorProvenance(array $automation): array {
		$prior = $automation['provenance'] ?? null;
		if (is_array($prior) === true) {
			return $prior;
		}

		return [];
	}//end priorProvenance()

	/**
	 * Persist the compiled automation under its own uuid.
	 *
	 * @param array<string,mixed> $automation The compiled automation.
	 *
	 * @return JSONResponse The saved automation.
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	private function save(array $automation): JSONResponse {
		$uuid  = (string)($automation['id'] ?? $automation['uuid'] ?? '');
		$saved = $this->writeService->saveCompiled(automation: $automation, uuid: $uuid);

		return new JSONResponse(data: $saved, statusCode: Http::STATUS_OK);
	}//end save()
}//end class
