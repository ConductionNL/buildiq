<?php

/**
 * Buildiq ApprovalHoldDeclaration tests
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\ApprovalHoldDeclaration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a held approval compiles to, and what is refused.
 *
 * @spec openspec/specs/automation-approval-action/spec.md#requirement-a-hold-openregister-cannot-apply-is-refused-req-bqhc-003
 */
class ApprovalHoldDeclarationTest extends TestCase {

	/**
	 * A held approval action.
	 *
	 * @param array<int,string>   $fields The held fields.
	 * @param array<string,mixed> $extra  More keys on the action.
	 *
	 * @return array<string,mixed>
	 */
	private static function held(array $fields, array $extra = []): array {
		return ['type' => 'approval', 'assigneeGroup' => 'financieel-beheer', 'holdChange' => ['enabled' => true, 'properties' => $fields]] + $extra;
	}//end held()

	/**
	 * The declaration over a schema with `iban` and `bic`.
	 *
	 * @param string $trigger The trigger type.
	 * @param bool   $gated   Whether OpenRegister has change gates.
	 *
	 * @return ApprovalHoldDeclaration
	 */
	private static function declaration(string $trigger, bool $gated = true): ApprovalHoldDeclaration {
		return new ApprovalHoldDeclaration(
			triggerType: $trigger,
			properties: static fn (): array => ['iban' => ['type' => 'string'], 'bic' => ['type' => 'string']],
			gated: static fn (): bool => $gated
		);
	}//end declaration()

	/**
	 * The trigger decides which write is held.
	 *
	 * @return void
	 */
	public function testTheTriggerDecidesTheHeldWrite(): void {
		self::assertSame(
			expected: ['change' => ['properties' => ['iban', 'bic'], 'on' => ['update']]],
			actual: ApprovalHoldDeclaration::gate(action: self::held(fields: ['iban', 'bic', 'iban']), triggerType: 'object-updated')
		);
		self::assertSame(
			expected: ['change' => ['properties' => ['iban'], 'on' => ['create']]],
			actual: ApprovalHoldDeclaration::gate(action: self::held(fields: ['iban']), triggerType: 'object-created')
		);
	}//end testTheTriggerDecidesTheHeldWrite()

	/**
	 * An approval without a hold, or with the switch off, holds nothing and reads no schema.
	 *
	 * @return void
	 */
	public function testNoHoldHoldsNothing(): void {
		$off = ['type' => 'approval', 'holdChange' => ['enabled' => false, 'properties' => ['iban']]];
		self::assertNull(actual: ApprovalHoldDeclaration::gate(action: $off, triggerType: 'object-updated'));
		self::assertNull(actual: ApprovalHoldDeclaration::gate(action: ['type' => 'approval'], triggerType: 'object-updated'));

		$untouched = new ApprovalHoldDeclaration(
			triggerType: 'lifecycle-transition',
			properties: static fn () => self::fail(message: 'no schema is read without a hold'),
			gated: static fn () => self::fail(message: 'no gate is asked for without a hold')
		);
		$untouched->check(actions: [$off, ['type' => 'approval']]);
		self::assertTrue(condition: true);
	}//end testNoHoldHoldsNothing()

	/**
	 * A valid hold passes.
	 *
	 * @return void
	 */
	public function testAValidHoldPasses(): void {
		self::declaration(trigger: 'object-updated')->check(actions: [self::held(fields: ['iban'])]);
		self::assertTrue(condition: true);
	}//end testAValidHoldPasses()

	/**
	 * Every hold OpenRegister cannot apply is refused, saying why.
	 *
	 * @return array<string, array{0: string, 1: array<string,mixed>, 2: bool, 3: string}>
	 */
	public static function refusals(): array {
		return [
			'a transition trigger' => ['lifecycle-transition', self::held(fields: ['iban']), true, 'not a "lifecycle-transition" trigger'],
			'a delete trigger' => ['object-deleted', self::held(fields: ['iban']), true, 'not a "object-deleted" trigger'],
			'no fields' => ['object-updated', self::held(fields: []), true, 'Choose the fields the hold guards'],
			'an unknown field' => ['object-updated', self::held(fields: ['rekeningnummer']), true, '"rekeningnummer" is not a field'],
			'onApprove actions' => [
				'object-updated',
				self::held(fields: ['iban'], extra: ['onApprove' => [['type' => 'send-notification']]]),
				true,
				'on approve or reject',
			],
			'no change gates' => ['object-updated', self::held(fields: ['iban']), false, ApprovalHoldDeclaration::NOT_GATED],
		];
	}//end refusals()

	/**
	 * Refuse a hold OpenRegister cannot apply.
	 *
	 * @param string              $trigger The trigger type.
	 * @param array<string,mixed> $action  The approval action.
	 * @param bool                $gated   Whether OpenRegister has change gates.
	 * @param string              $message Part of the refusal.
	 *
	 * @return void
	 */
	#[DataProvider('refusals')]
	public function testARefusedHold(string $trigger, array $action, bool $gated, string $message): void {
		$this->expectException(exception: UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage(message: $message);

		self::declaration(trigger: $trigger, gated: $gated)->check(actions: [$action]);
	}//end testARefusedHold()

	/**
	 * When the trigger schema cannot be read the held fields cannot be checked, so the hold is refused.
	 *
	 * @return void
	 */
	public function testAnUnreadableTriggerSchemaRefusesTheHold(): void {
		$declaration = new ApprovalHoldDeclaration(
			triggerType: 'object-updated',
			properties: static fn (): ?array => null,
			gated: static fn (): bool => true
		);

		$this->expectException(exception: UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage(message: 'the trigger schema could not be read');

		$declaration->check(actions: [self::held(fields: ['iban'])]);
	}//end testAnUnreadableTriggerSchemaRefusesTheHold()
}//end class
