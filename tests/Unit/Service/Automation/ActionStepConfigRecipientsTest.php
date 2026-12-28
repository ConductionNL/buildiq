<?php

/**
 * Tests for the recipients of a notification step.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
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

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\ActionStepConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Who a notification step tells.
 */
#[CoversClass(\OCA\Buildiq\Service\Automation\ActionStepConfig::class)]
#[UsesClass(\OCA\Buildiq\Exception\UnsupportedAutomationCombinationException::class)]
class ActionStepConfigRecipientsTest extends TestCase {
	/**
	 * User and group entries and plain ids all count, trimmed and without repeats.
	 *
	 * @return void
	 */
	public function testUserGroupAndPlainIdsAreTrimmedAndDeduplicated(): void {
		$config = ActionStepConfig::notificationConfig(
			action: [
				'subject' => 'Hello',
				'recipients' => [
					['kind' => 'group', 'id' => ' staff '],
					['kind' => 'user', 'id' => 'alice'],
					' alice ',
					'{{ owner }}',
				],
			]
		);

		$this->assertSame(['staff', 'alice', '{{ owner }}'], $config['recipients']);

	}//end testUserGroupAndPlainIdsAreTrimmedAndDeduplicated()

	/**
	 * An entry that derives people from the access list names nobody a flow can reach.
	 *
	 * @return void
	 */
	public function testAnAccessListEntryAloneIsRefused(): void {
		$this->expectException(UnsupportedAutomationCombinationException::class);

		ActionStepConfig::notificationConfig(
			action: ['subject' => 'Hello', 'recipients' => [['kind' => 'object-acl']]]
		);

	}//end testAnAccessListEntryAloneIsRefused()

	/**
	 * A single plain id is a recipient list of one.
	 *
	 * @return void
	 */
	public function testASinglePlainIdIsOneRecipient(): void {
		$config = ActionStepConfig::notificationConfig(action: ['subject' => 'Hello', 'recipients' => 'bob']);

		$this->assertSame(['bob'], $config['recipients']);

	}//end testASinglePlainIdIsOneRecipient()
}//end class
