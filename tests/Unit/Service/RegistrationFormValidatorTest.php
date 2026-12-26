<?php

/**
 * Unit tests for RegistrationFormValidator.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005, REQ-OBRF-007, REQ-OBRF-008)
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Buildiq\Service\RegistrationFormValidator;
use PHPUnit\Framework\TestCase;

/**
 * Covers the uniqueness rules, the one-default rule, the section refusal and
 * the channel refusal.
 */
final class RegistrationFormValidatorTest extends TestCase {
	/**
	 * The validator under test.
	 *
	 * @var RegistrationFormValidator
	 */
	private RegistrationFormValidator $validator;

	/**
	 * Build the validator.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->validator = new RegistrationFormValidator();
	}//end setUp()

	/**
	 * A published form for the bouwvergunning case type.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 *
	 * @return array<string, mixed> The form.
	 */
	private function form(array $overrides = []): array {
		return array_merge(
			[
				'id' => 'rf-1',
				'name' => 'client-intake',
				'audience' => 'client',
				'isDefault' => true,
				'status' => 'published',
				'targetApp' => 'dossiq',
				'register' => 'dossiq',
				'schema' => 'Zaak',
				'typeProperty' => 'caseType',
				'typeValue' => 'bouwvergunning',
				'fields' => [['name' => 'applicantRole']],
			],
			$overrides
		);
	}//end form()

	/**
	 * Three forms, one per audience, all default and all accepted: that is the
	 * whole point of an audience (REQ-OBRF-004).
	 *
	 * @return void
	 */
	public function testThreeFormsOneForEachAudienceAllStandAsDefaults(): void {
		$client = $this->form();
		$internal = $this->form(['id' => 'rf-2', 'name' => 'desk-intake', 'audience' => 'internal']);
		$supplier = $this->form(['id' => 'rf-3', 'name' => 'architect-intake', 'audience' => 'supplier']);

		$this->validator->validate($internal, [$client]);
		$this->validator->validate($supplier, [$client, $internal]);

		self::assertTrue(true);
	}//end testThreeFormsOneForEachAudienceAllStandAsDefaults()

	/**
	 * A second default for the SAME audience is refused, and the refusal names
	 * the form that already holds it (REQ-OBRF-004).
	 *
	 * @return void
	 */
	public function testASecondClientDefaultIsRefusedByName(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('client-intake');

		$this->validator->validate(
			$this->form(['id' => 'rf-9', 'name' => 'client-intake-2']),
			[$this->form()]
		);
	}//end testASecondClientDefaultIsRefusedByName()

	/**
	 * A second default on a DIFFERENT channel is fine: the portal and the desk
	 * each get their own (REQ-OBRF-007).
	 *
	 * @return void
	 */
	public function testASecondDefaultOnAnotherChannelIsAccepted(): void {
		$this->validator->validate(
			$this->form(['id' => 'rf-9', 'name' => 'desk-client-intake', 'channel' => 'desk']),
			[$this->form(['channel' => 'portal'])]
		);

		self::assertTrue(true);
	}//end testASecondDefaultOnAnotherChannelIsAccepted()

	/**
	 * A DRAFT second default does not collide: an administrator has to be able to
	 * prepare the replacement before switching over.
	 *
	 * @return void
	 */
	public function testADraftDefaultDoesNotCollide(): void {
		$this->validator->validate(
			$this->form(['id' => 'rf-9', 'name' => 'client-intake-2026', 'status' => 'draft']),
			[$this->form()]
		);

		self::assertTrue(true);
	}//end testADraftDefaultDoesNotCollide()

	/**
	 * Editing the existing default does not make it collide with itself.
	 *
	 * @return void
	 */
	public function testAFormDoesNotCollideWithItself(): void {
		$this->validator->validate($this->form(['confirmationText' => 'Dank u wel.']), [$this->form()]);

		self::assertTrue(true);
	}//end testAFormDoesNotCollideWithItself()

	/**
	 * Two forms on one type cannot share a name, because a consumer asks by name
	 * and would get whichever came back first (REQ-OBRF-004).
	 *
	 * @return void
	 */
	public function testTwoFormsOnOneTypeCannotShareAName(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('already exists');

		$this->validator->validate(
			$this->form(['id' => 'rf-9', 'audience' => 'internal', 'isDefault' => false]),
			[$this->form()]
		);
	}//end testTwoFormsOnOneTypeCannotShareAName()

	/**
	 * A form saved without an id still clashes with a stored form of the same name that has none.
	 *
	 * @return void
	 */
	public function testAnIdlessFormClashesWithAnIdlessStoredFormOfTheSameName(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('already exists');

		$this->validator->validate($this->form(['id' => '']), [$this->form(['id' => ''])]);
	}//end testAnIdlessFormClashesWithAnIdlessStoredFormOfTheSameName()

	/**
	 * A consumer that declares an empty channel list refuses nothing.
	 *
	 * @return void
	 */
	public function testAConsumerWithAnEmptyChannelListRefusesNothing(): void {
		$this->validator->validate($this->form(['channel' => 'fax']), [], []);

		self::assertTrue(true);
	}//end testAConsumerWithAnEmptyChannelListRefusesNothing()

	/**
	 * The same name on ANOTHER type is free: names are scoped to their type.
	 *
	 * @return void
	 */
	public function testTheSameNameOnAnotherTypeIsFree(): void {
		$this->validator->validate(
			$this->form(['id' => 'rf-9', 'typeValue' => 'melding']),
			[$this->form()]
		);

		self::assertTrue(true);
	}//end testTheSameNameOnAnotherTypeIsFree()

	/**
	 * A field in a section the form does not declare is refused, naming the
	 * sections that do exist. It would otherwise simply never be asked
	 * (REQ-OBRF-008).
	 *
	 * @return void
	 */
	public function testAFieldInAnUndeclaredSectionIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('uw-gegevens');

		$this->validator->validate(
			$this->form(
				[
					'sections' => [['name' => 'uw-gegevens', 'label' => 'Uw gegevens', 'order' => 1]],
					'fields' => [['name' => 'applicantRole', 'section' => 'uw-bouwwerk']],
				]
			)
		);
	}//end testAFieldInAnUndeclaredSectionIsRefused()

	/**
	 * A field with no section at all is fine: sections are optional.
	 *
	 * @return void
	 */
	public function testAFieldWithNoSectionIsFine(): void {
		$this->validator->validate($this->form());

		self::assertTrue(true);
	}//end testAFieldWithNoSectionIsFine()

	/**
	 * A channel the consumer does not accept is refused, and the refusal names
	 * the values it does accept (REQ-OBRF-007).
	 *
	 * @return void
	 */
	public function testAChannelTheConsumerDoesNotAcceptIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('portal, desk');

		$this->validator->validate(
			$this->form(['channel' => 'fax']),
			[],
			['portal', 'desk']
		);
	}//end testAChannelTheConsumerDoesNotAcceptIsRefused()

	/**
	 * A form with no channel is accepted whatever the consumer declares: a
	 * channel-less form serves every channel.
	 *
	 * @return void
	 */
	public function testAChannellessFormIsAlwaysAccepted(): void {
		$this->validator->validate($this->form(), [], null, ['portal', 'desk']);

		self::assertTrue(true);
	}//end testAChannellessFormIsAlwaysAccepted()

	/**
	 * A consumer that declares no channels at all cannot refuse one, so the
	 * validation stands down rather than blocking every save.
	 *
	 * @return void
	 */
	public function testAConsumerWithNoDeclaredChannelsRefusesNothing(): void {
		$this->validator->validate($this->form(['channel' => 'fax']), [], null);

		self::assertTrue(true);
	}//end testAConsumerWithNoDeclaredChannelsRefusesNothing()

	/**
	 * An unknown audience is refused: it decides what the form asks and which
	 * default a consumer gets.
	 *
	 * @return void
	 */
	public function testAnUnknownAudienceIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('audience');

		$this->validator->validate($this->form(['audience' => 'iedereen']));
	}//end testAnUnknownAudienceIsRefused()

	/**
	 * A form with no name is refused.
	 *
	 * @return void
	 */
	public function testAFormWithNoNameIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('name');

		$this->validator->validate($this->form(['name' => '  ']));
	}//end testAFormWithNoNameIsRefused()

	/**
	 * Each sign-in level portaliq enforces is accepted (buildiq#935).
	 *
	 * @return void
	 */
	public function testEachSignInLevelIsAccepted(): void {
		foreach (['low', 'substantial', 'high'] as $level) {
			$this->validator->validate($this->form(['minTrust' => $level]));
		}

		self::assertTrue(true, 'No level was refused.');
	}//end testEachSignInLevelIsAccepted()

	/**
	 * A form without a sign-in level is anonymous, and accepted.
	 *
	 * @return void
	 */
	public function testAFormWithoutASignInLevelIsAccepted(): void {
		$this->validator->validate($this->form(['minTrust' => null]));

		self::assertTrue(true, 'An anonymous form was not refused.');
	}//end testAFormWithoutASignInLevelIsAccepted()

	/**
	 * A level portaliq does not know is refused here rather than stored: the
	 * portal would refuse every visitor on it, and the maker would never know
	 * why (buildiq#935, the invalid `0` of buildiq#921 included).
	 *
	 * @return void
	 */
	public function testAnUnknownSignInLevelIsRefused(): void {
		foreach (['digid', 0, '0'] as $level) {
			try {
				$this->validator->validate($this->form(['minTrust' => $level]));
				self::fail('minTrust ' . var_export($level, true) . ' was accepted');
			} catch (InvalidArgumentException $e) {
				self::assertStringContainsString('sign-in level', $e->getMessage());
			}
		}
	}//end testAnUnknownSignInLevelIsRefused()

	/**
	 * A form cannot be open to anyone without signing in and require a sign-in
	 * at the same time.
	 *
	 * @return void
	 */
	public function testAPublicFormThatRequiresASignInIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('sign-in level');

		$this->validator->validate($this->form(['isPublic' => true, 'minTrust' => 'substantial']));
	}//end testAPublicFormThatRequiresASignInIsRefused()

	/**
	 * A permit with a fee and sign-in at level substantial is saved
	 * (REQ-OBRF-010, scenario "A permit with a fee").
	 *
	 * @return void
	 */
	public function testAFormWithAFeeAndSubstantialSignInIsAccepted(): void {
		foreach (['substantial', 'high'] as $level) {
			$this->validator->validate(
				$this->form(['minTrust' => $level, 'fee' => ['amount' => 25, 'currency' => 'EUR', 'description' => 'Leges evenementenvergunning']])
			);
		}

		self::assertTrue(true, 'A paid form signed in at substantial or high was not refused.');
	}//end testAFormWithAFeeAndSubstantialSignInIsAccepted()

	/**
	 * A fee on an anonymous form, or on one signed in at level low, is
	 * refused with the reason (REQ-OBRF-010, scenario "A fee on an anonymous form").
	 *
	 * @return void
	 */
	public function testAFeeBelowSubstantialSignInIsRefused(): void {
		foreach ([[], ['minTrust' => 'low'], ['minTrust' => '']] as $signIn) {
			try {
				$this->validator->validate($this->form(array_merge($signIn, ['fee' => ['amount' => 25]])));
				self::fail('A fee with sign-in ' . var_export($signIn, true) . ' was accepted');
			} catch (InvalidArgumentException $e) {
				self::assertStringContainsString('needs sign-in at level substantial', $e->getMessage());
			}
		}
	}//end testAFeeBelowSubstantialSignInIsRefused()

	/**
	 * Re-saving the current default is not a clash with itself, a draft or
	 * unflagged form of the same type does not hold the default, and a field
	 * that is not an object is ignored by the section check.
	 *
	 * @return void
	 */
	public function testOnlyAnotherPublishedDefaultClashes(): void {
		$form = $this->form(overrides: ['fields' => ['loose', ['name' => 'applicantRole']]]);
		$existing = [
			$this->form(overrides: ['name' => 'renamed-self']),
			$this->form(overrides: ['id' => 'rf-draft', 'name' => 'draft-intake', 'status' => 'draft']),
			$this->form(overrides: ['id' => 'rf-plain', 'name' => 'plain-intake', 'isDefault' => false]),
		];

		$this->validator->validate($form, $existing);

		$existing[] = $this->form(overrides: ['id' => 'rf-other', 'name' => 'other-intake']);
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: '"other-intake" is already the default client form for this type');
		$this->validator->validate($form, $existing);
	}//end testOnlyAnotherPublishedDefaultClashes()

	/**
	 * A clash on a channel names that channel in the refusal.
	 *
	 * @return void
	 */
	public function testADefaultClashOnAChannelNamesTheChannel(): void {
		$existing = [$this->form(overrides: ['id' => 'rf-web', 'name' => 'web-intake', 'channel' => 'web'])];

		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: '"web-intake" is already the default client form on channel web for this type');
		$this->validator->validate($this->form(overrides: ['channel' => 'web']), $existing, ['web', 'balie']);
	}//end testADefaultClashOnAChannelNamesTheChannel()

	/**
	 * A field that is not an object is skipped, not the end of the section
	 * check: a later field in an undeclared section is still refused.
	 *
	 * @return void
	 */
	public function testANonObjectFieldDoesNotEndTheSectionCheck(): void {
		$this->expectException(exception: InvalidArgumentException::class);
		$this->expectExceptionMessage(message: 'This form puts a field in nowhere, which it does not declare.');
		$this->validator->validate($this->form(overrides: ['fields' => ['loose', ['name' => 'role', 'section' => 'nowhere']]]));
	}//end testANonObjectFieldDoesNotEndTheSectionCheck()
}//end class
