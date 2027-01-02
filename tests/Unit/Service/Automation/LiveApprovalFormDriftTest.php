<?php

/**
 * Unit tests for the form a live approval chain is read back with, which is what
 * shows a form changed outside buildiq as drift.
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

use OCA\Buildiq\Service\Automation\ApprovalFormDeclaration;
use OCA\Buildiq\Service\AutomationCompilerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Tests for the live approval form read back by AutomationCompilerService.
 */
#[CoversClass(AutomationCompilerService::class)]
#[UsesClass(ApprovalFormDeclaration::class)]
final class LiveApprovalFormDriftTest extends TestCase {

	/**
	 * Read the form of a live chain spec the way the drift comparison does.
	 *
	 * @param array<string,mixed> $spec The live chain's spec.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function liveForm(array $spec): ?array {
		$method = new ReflectionMethod(AutomationCompilerService::class, 'liveApprovalForm');

		return $method->invoke(null, $spec);
	}//end liveForm()

	/**
	 * The form the compiler writes for the two fields of the scenario.
	 *
	 * @return array<string,mixed>
	 */
	private static function compiledForm(): array {
		return (ApprovalFormDeclaration::chainForm(
			action: ['form' => ['fields' => [['field' => 'bedrag', 'required' => true], ['field' => 'motivering']]]]
		) ?? []);
	}//end compiledForm()

	/**
	 * A live chain that still holds the compiled form reads back as that exact form, so no drift shows.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#scenario-changing-the-fields-shows-as-drift
	 */
	public function testAnUnchangedLiveFormReadsBackAsTheCompiledForm(): void {
		$spec = ['approvers' => [['role' => 'team-leads', 'form' => self::compiledForm()]]];

		$this->assertSame(self::compiledForm(), self::liveForm(spec: $spec));
	}//end testAnUnchangedLiveFormReadsBackAsTheCompiledForm()

	/**
	 * A field removed from the live position reads back as a different form than the compiled one.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#scenario-changing-the-fields-shows-as-drift
	 */
	public function testARemovedFieldReadsBackAsADifferentForm(): void {
		$spec = ['approvers' => [['role' => 'team-leads', 'form' => ['kind' => 'fields', 'fields' => [['field' => 'bedrag', 'required' => true]]]]]];

		$live = self::liveForm(spec: $spec);

		$this->assertSame(
			['kind' => 'fields', 'fields' => [['field' => 'bedrag', 'required' => true]]],
			$live
		);
		$this->assertNotSame(self::compiledForm(), $live);
	}//end testARemovedFieldReadsBackAsADifferentForm()

	/**
	 * A position with no form, or none on the first approver, reads back as no form at all.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#scenario-changing-the-fields-shows-as-drift
	 */
	public function testAPositionWithoutAFormReadsBackAsNone(): void {
		$this->assertNull(self::liveForm(spec: ['approvers' => [['role' => 'team-leads']]]));
		$this->assertNull(self::liveForm(spec: []));
	}//end testAPositionWithoutAFormReadsBackAsNone()

	/**
	 * A form of another kind is handed back untouched, so a change of kind also shows as drift.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-approval-action/spec.md#scenario-changing-the-fields-shows-as-drift
	 */
	public function testAFormOfAnotherKindIsReadBackUntouched(): void {
		$form = ['kind' => 'schema', 'ref' => 'x'];

		$this->assertSame($form, self::liveForm(spec: ['approvers' => [['role' => 'g', 'form' => $form]]]));
	}//end testAFormOfAnotherKindIsReadBackUntouched()
}//end class
