<?php

/**
 * Buildiq CopilotAskValidator
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

use OCA\Buildiq\Exception\CopilotException;

/**
 * Checks that a copilot ask names a known target and mode, and that its texts fit the length limit.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */
class CopilotAskValidator {
	/**
	 * Refuse a target, mode, request or app slug the assist cannot take.
	 *
	 * @param array{target: string, mode: string, request: string, current: string} $ask The target, mode, request and current value.
	 * @param string                                                                 $appSlug The app slug.
	 *
	 * @return void
	 *
	 * @throws CopilotException (422 invalid_arguments).
	 *
	 * @spec openspec/specs/ai-builder-assist/spec.md
	 */
	public function assertArguments(array $ask, string $appSlug): void {
		$problem = $this->shapeProblem(target: $ask['target'], mode: $ask['mode'], appSlug: $appSlug);
		if ($problem === null) {
			$problem = $this->textProblem(mode: $ask['mode'], request: $ask['request'], current: $ask['current']);
		}

		if ($problem !== null) {
			throw new CopilotException(errorCode: 'invalid_arguments', message: $problem, httpStatus: 422);
		}
	}//end assertArguments()
	/**
	 * What is wrong with the target, mode or app slug, or null.
	 *
	 * @param string $target  The editor field.
	 * @param string $mode    `write` or `explain`.
	 * @param string $appSlug The app slug.
	 *
	 * @return string|null
	 */
	private function shapeProblem(string $target, string $mode, string $appSlug): ?string {
		if (in_array($target, CopilotAssistService::TARGETS, true) === false) {
			return 'target must be one of: ' . implode(', ', CopilotAssistService::TARGETS) . '.';
		}

		if (in_array($mode, CopilotAssistService::MODES, true) === false) {
			return 'mode must be write or explain.';
		}

		if ($appSlug === '') {
			return 'appSlug is required.';
		}

		return null;
	}//end shapeProblem()
	/**
	 * What is wrong with the request or the current value for the mode, or null.
	 *
	 * @param string $mode    `write` or `explain`.
	 * @param string $request The maker's request.
	 * @param string $current The current value.
	 *
	 * @return string|null
	 */
	private function textProblem(string $mode, string $request, string $current): ?string {
		if ($mode === 'write' && (trim($request) === '' || mb_strlen($request) > CopilotAssistService::MAX_TEXT_LENGTH)) {
			return 'The request must be between 1 and ' . CopilotAssistService::MAX_TEXT_LENGTH . ' characters.';
		}

		if ($mode === 'explain' && trim($current) === '') {
			return 'There is nothing to explain yet.';
		}

		if (mb_strlen($current) > CopilotAssistService::MAX_TEXT_LENGTH) {
			return 'The current value is longer than ' . CopilotAssistService::MAX_TEXT_LENGTH . ' characters.';
		}

		return null;
	}//end textProblem()
}//end class
