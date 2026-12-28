<?php

/**
 * Unit tests for the journey register fragment.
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
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\FormDestinationCheck;
use OCA\Buildiq\Service\FormJourneyAuthor;
use OCA\Buildiq\Kernel\Contracts\JourneyStoreInterface;
use OCA\Buildiq\Kernel\Contracts\JourneyWritesCheckInterface;
use OCA\Buildiq\Service\RegistrationFormTargetWarnings;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The `journey` schema holds what OpenRegister's journey run service reads.
 *
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
#[CoversNothing]
final class JourneyFragmentTest extends TestCase {

	/**
	 * The fragment's path.
	 *
	 * @var string
	 */
	private string $path = __DIR__ . '/../../../lib/Settings/register.d/84-journeys.json';

	/**
	 * The `journey` schema.
	 *
	 * @return array<string, mixed> The schema.
	 */
	private function journeySchema(): array {
		$data = json_decode((string)file_get_contents($this->path), true);
		self::assertSame(expected: JSON_ERROR_NONE, actual: json_last_error(), message: json_last_error_msg());

		return $data['components']['schemas']['journey'];
	}//end journeySchema()

	/**
	 * The schema declares status, access, the sign-in level and the source, at version 0.2.0.
	 *
	 * @return void
	 */
	public function testTheSchemaDeclaresTheRunnableFields(): void {
		$schema = $this->journeySchema();

		self::assertSame(expected: '0.2.0', actual: $schema['version']);
		self::assertSame(expected: ['draft', 'published'], actual: $schema['properties']['status']['enum']);
		self::assertSame(expected: ['anonymous', 'authenticated', 'minTrust'], actual: $schema['properties']['access']['enum']);
		self::assertSame(expected: ['low', 'substantial', 'high'], actual: $schema['properties']['minTrust']['enum']);
		self::assertArrayHasKey(key: 'sourceForm', array: $schema['properties']);
		self::assertArrayHasKey(key: 'sourceKey', array: $schema['properties']);
	}//end testTheSchemaDeclaresTheRunnableFields()

	/**
	 * A journey authored from a form is valid against the schema; an unknown access is not.
	 *
	 * @return void
	 */
	public function testAnAuthoredJourneyIsValid(): void {
		$author = new FormJourneyAuthor(
			objects: $this->createMock(originalClassName: ObjectServiceInterface::class),
			forms: new RegistrationFormTargetWarnings(check: $this->createMock(originalClassName: FormDestinationCheck::class)),
			writes: $this->createMock(originalClassName: JourneyWritesCheckInterface::class),
			journeys: $this->createMock(originalClassName: JourneyStoreInterface::class)
		);
		$journey = $author->journeyOf(
			form: [
				'name'     => 'aanvraag',
				'register' => 'dossiq',
				'schema'   => 'case',
				'minTrust' => 'substantial',
				'status'   => 'published',
				'fields'   => [['name' => 'a']],
			],
			formId: 'f-1'
		);

		$schema = json_decode((string)json_encode($this->journeySchema()));
		$valid  = static fn (array $row): bool => (new Validator())->validate(json_decode((string)json_encode($row)), $schema)->isValid();

		self::assertTrue(condition: $valid($journey));
		self::assertFalse(condition: $valid(['access' => 'everyone'] + $journey));
	}//end testAnAuthoredJourneyIsValid()
}//end class
