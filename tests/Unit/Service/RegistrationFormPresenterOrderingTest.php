<?php

/**
 * Unit tests for the order and the presets of a served registration form.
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
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-008)
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RegistrationFormPresenter;
use PHPUnit\Framework\TestCase;

/**
 * Sections follow the administrator's order, fields follow their section, defaults come first.
 */
final class RegistrationFormPresenterOrderingTest extends TestCase {
	/**
	 * Sections are sorted by their order; a section without a name, or that is not a section, is dropped.
	 *
	 * @return void
	 */
	public function testSectionsAreSortedAndNamelessOnesDropped(): void {
		$sections = (new RegistrationFormPresenter())->orderedSections(
			form: ['sections' => [
				['name' => 'contact', 'order' => 2],
				['name' => '', 'order' => 0],
				'not a section',
				['name' => 'person', 'order' => 1],
			]]
		);

		self::assertSame(['person', 'contact'], array_column($sections, 'name'));
	}//end testSectionsAreSortedAndNamelessOnesDropped()

	/**
	 * Fields group by section in the section order, sit by their own order inside it, and the section-less ones come last.
	 *
	 * @return void
	 */
	public function testFieldsFollowTheirSectionThenTheirOwnOrder(): void {
		$sections = [['name' => 'person'], ['name' => 'contact']];
		$fields = [
			['name' => 'loose', 'order' => 0],
			['name' => 'email', 'section' => 'contact', 'order' => 1],
			['name' => 'surname', 'section' => 'person', 'order' => 2],
			['name' => 'phone', 'section' => 'contact', 'order' => 0],
			['name' => 'first', 'section' => 'person', 'order' => 1],
		];

		$ordered = (new RegistrationFormPresenter())->orderFields(fields: $fields, sections: $sections);

		self::assertSame(['first', 'surname', 'phone', 'email', 'loose'], array_column($ordered, 'name'));
	}//end testFieldsFollowTheirSectionThenTheirOwnOrder()

	/**
	 * The default form moves to the front and the rest keep their stored order.
	 *
	 * @return void
	 */
	public function testDefaultsComeFirstAndTheRestKeepTheirOrder(): void {
		$forms = [
			['id' => 'a'],
			['id' => 'b', 'isDefault' => true],
			['id' => 'c', 'isDefault' => 'yes'],
			['id' => 'd', 'isDefault' => true],
		];

		$ordered = (new RegistrationFormPresenter())->defaultsFirst(forms: $forms);

		self::assertSame(['b', 'd', 'a', 'c'], array_column($ordered, 'id'));
	}//end testDefaultsComeFirstAndTheRestKeepTheirOrder()

	/**
	 * A hidden preset removes its field from the served form, a visible one fills in the default, and both travel beside the form.
	 *
	 * @return void
	 */
	public function testAHiddenPresetRemovesItsFieldAndAVisibleOneFillsTheDefault(): void {
		$served = (new RegistrationFormPresenter())->serve(
			form: [
				'name' => 'intake',
				'fields' => [
					['name' => 'municipality'],
					['name' => 'channel'],
					'not a field',
					['name' => 'phone'],
				],
				'presets' => [
					['field' => 'municipality', 'value' => 'Utrecht', 'hidden' => true],
					['field' => 'channel', 'value' => 'web'],
					['field' => '', 'value' => 'dropped'],
				],
			]
		);

		self::assertSame(['channel', 'phone'], array_column($served['fields'], 'name'));
		self::assertSame('web', $served['fields'][0]['default']);
		self::assertArrayNotHasKey('default', $served['fields'][1]);
		self::assertSame(['municipality', 'channel'], array_column($served['presets'], 'field'));
		self::assertSame([], $served['steps']);
		self::assertSame([], $served['formLogic']);
	}//end testAHiddenPresetRemovesItsFieldAndAVisibleOneFillsTheDefault()
}//end class
