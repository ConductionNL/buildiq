<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Copilot;

use OCA\Buildiq\Exception\CopilotException;
use OCA\Buildiq\Service\Copilot\CopilotAskValidator;
use PHPUnit\Framework\TestCase;

/**
 * An ask names a known target and mode, and its texts fit the length limit.
 *
 * @spec openspec/specs/ai-builder-assist/spec.md
 */
class CopilotAskValidatorTest extends TestCase {

	/**
	 * A well-formed ask passes; an unknown target or an empty write request is refused with 422.
	 *
	 * @return void
	 */
	public function testRefusesABadAsk(): void {
		$validator = new CopilotAskValidator();
		$ask       = ['target' => 'feel-condition', 'mode' => 'write', 'request' => 'age over 18', 'current' => ''];

		$validator->assertArguments(ask: $ask, appSlug: 'my-app');

		foreach ([['target' => 'nope'], ['request' => ''], ['mode' => 'sing']] as $change) {
			try {
				$validator->assertArguments(ask: $change + $ask, appSlug: 'my-app');
				self::fail('Accepted ' . json_encode($change));
			} catch (CopilotException $e) {
				self::assertSame(422, $e->getHttpStatus());
			}
		}
	}//end testRefusesABadAsk()
}//end class
