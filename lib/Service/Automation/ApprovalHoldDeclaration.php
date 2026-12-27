<?php

/**
 * Buildiq Approval Hold Declaration
 *
 * "Hold the change until it is approved" on an automation's approval action,
 * declared as `holdChange: {enabled, properties}`, checked when the automation
 * is compiled and turned into OpenRegister's change gate.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Automation
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/automation-approval-action/spec.md#requirement-a-hold-openregister-cannot-apply-is-refused-req-bqhc-003
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;

/**
 * Checks the holds of an automation and writes the gate a hold compiles to (design D2 and D3).
 *
 * OpenRegister holds a create or an update behind an approval chain whose
 * `gate.change` names the guarded properties, and applies it on approval
 * (`onApprove: applyChange`). It cannot hold a lifecycle transition through
 * the same chain, or a delete, so a hold on those triggers is refused, as is
 * a hold without fields, a field the schema lacks, a hold beside the
 * action's own onApprove/onReject lists, and a hold beside an OpenRegister
 * without change gates.
 *
 * @spec openspec/specs/automation-approval-action/spec.md#requirement-a-hold-openregister-cannot-apply-is-refused-req-bqhc-003
 */
final class ApprovalHoldDeclaration {

	/**
	 * The write each holdable trigger holds.
	 *
	 * @var array<string,string>
	 */
	public const HELD_WRITE = [
		'object-created' => 'create',
		'object-updated' => 'update',
	];

	/**
	 * Refusal when the installed OpenRegister has no change gates.
	 *
	 * @var string
	 */
	public const NOT_GATED = 'Holding a change needs OpenRegister with change gates.';

	/**
	 * The held fields of an approval action, or null when it holds nothing.
	 *
	 * @param array<string,mixed> $action The approval action.
	 *
	 * @return list<string>|null The fields, in order and without repeats; null without a hold.
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#requirement-a-maker-can-hold-the-change-until-it-is-approved-req-bqhc-001
	 */
	public static function heldFields(array $action): ?array {
		$hold = ($action['holdChange'] ?? null);
		if (is_array($hold) === false || ($hold['enabled'] ?? false) !== true) {
			return null;
		}

		return self::uniqueNames(properties: (array)($hold['properties'] ?? []));
	}//end heldFields()

	/**
	 * The trimmed, non-empty property names, each once, in their order.
	 *
	 * @param array<int|string,mixed> $properties The declared property names.
	 *
	 * @return array<int,string>
	 */
	private static function uniqueNames(array $properties): array {
		$fields = [];
		foreach ($properties as $field) {
			$name = trim((string)$field);
			if ($name !== '' && in_array($name, $fields, true) === false) {
				$fields[] = $name;
			}
		}

		return $fields;
	}//end uniqueNames()

	/**
	 * The `gate` block a held approval compiles to, or null without a hold.
	 *
	 * @param array<string,mixed> $action      The approval action.
	 * @param string              $triggerType The automation's trigger type.
	 *
	 * @return array{change: array{properties: list<string>, on: list<string>}}|null
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#requirement-the-hold-compiles-to-an-openregister-change-gate-req-bqhc-002
	 */
	public static function gate(array $action, string $triggerType): ?array {
		$fields = self::heldFields(action: $action);
		if ($fields === null || $fields === [] || isset(self::HELD_WRITE[$triggerType]) === false) {
			return null;
		}

		return ['change' => ['properties' => $fields, 'on' => [self::HELD_WRITE[$triggerType]]]];
	}//end gate()

	/**
	 * Constructor.
	 *
	 * @param string   $triggerType The automation's trigger type.
	 * @param \Closure $properties  Reads the trigger schema's properties, or null when it cannot; called only when a hold is declared.
	 * @param \Closure $gated       Whether OpenRegister holds changes behind approval chains; called only when a hold is declared.
	 */
	public function __construct(
		private readonly string $triggerType,
		private readonly \Closure $properties,
		private readonly \Closure $gated,
	) {
	}//end __construct()

	/**
	 * Refuse the first hold OpenRegister cannot apply, saying why.
	 *
	 * @param array<int,mixed> $actions The automation's actions.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException For the first hold refused.
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#requirement-a-hold-openregister-cannot-apply-is-refused-req-bqhc-003
	 */
	public function check(array $actions): void {
		$holds = self::holdsOf(actions: $actions);
		if ($holds === []) {
			return;
		}

		if (isset(self::HELD_WRITE[$this->triggerType]) === false) {
			throw new UnsupportedAutomationCombinationException(
				message: 'Only a new or a changed record can be held for approval, not a "' . $this->triggerType . '" trigger.'
			);
		}

		$declared = ($this->properties)();
		foreach ($holds as $action) {
			$this->checkOne(action: $action, declared: $declared);
		}

		if (($this->gated)() !== true) {
			throw new UnsupportedAutomationCombinationException(message: self::NOT_GATED);
		}
	}//end check()

	/**
	 * The approval actions that hold a field.
	 *
	 * @param array<int,mixed> $actions The automation's actions.
	 *
	 * @return array<int,array<string,mixed>> The held approval actions.
	 */
	private static function holdsOf(array $actions): array {
		$holds = [];
		foreach ($actions as $action) {
			if (is_array($action) === true && ($action['type'] ?? '') === 'approval' && self::heldFields(action: $action) !== null) {
				$holds[] = $action;
			}
		}

		return $holds;
	}//end holdsOf()

	/**
	 * Refuse one held approval: no fields, an unknown field, or follow-up action lists.
	 *
	 * @param array<string,mixed>      $action   The approval action.
	 * @param array<string,mixed>|null $declared The trigger schema's properties, or null when unreadable.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException Saying why.
	 */
	private function checkOne(array $action, ?array $declared): void {
		$fields = (array)self::heldFields(action: $action);
		if ($fields === []) {
			throw new UnsupportedAutomationCombinationException(message: 'Choose the fields the hold guards.');
		}

		self::assertNoFollowUps(action: $action);
		if (is_array($declared) === false) {
			throw new UnsupportedAutomationCombinationException(message: 'The held fields cannot be checked: the trigger schema could not be read.');
		}

		self::assertDeclared(fields: $fields, declared: $declared);
	}//end checkOne()

	/**
	 * Refuse a held approval that also lists follow-up actions.
	 *
	 * @param array<string,mixed> $action The approval action.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException When it does.
	 */
	private static function assertNoFollowUps(array $action): void {
		if (($action['onApprove'] ?? []) !== [] || ($action['onReject'] ?? []) !== []) {
			throw new UnsupportedAutomationCombinationException(
				message: 'A held change cannot run other actions on approve or reject yet; remove them or turn the hold off.'
			);
		}
	}//end assertNoFollowUps()

	/**
	 * Refuse a held field the trigger schema does not have.
	 *
	 * @param array<int,string>   $fields   The held fields.
	 * @param array<string,mixed> $declared The trigger schema's properties.
	 *
	 * @return void
	 *
	 * @throws UnsupportedAutomationCombinationException Naming the first unknown field.
	 */
	private static function assertDeclared(array $fields, array $declared): void {
		foreach ($fields as $field) {
			if (array_key_exists($field, $declared) === false) {
				throw new UnsupportedAutomationCombinationException(message: 'The held field "' . $field . '" is not a field of the trigger schema.');
			}
		}
	}//end assertDeclared()
}//end class
