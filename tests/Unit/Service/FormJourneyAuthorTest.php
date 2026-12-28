<?php

/**
 * Unit tests for FormJourneyAuthor.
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

use OCA\Buildiq\Kernel\Contracts\JourneyWritesCheckInterface;
use OCA\Buildiq\Service\FormDestinationCheck;
use OCA\Buildiq\Service\FormJourneyAuthor;
use OCA\Buildiq\Service\JourneyStore;
use OCA\Buildiq\Service\RegistrationFormTargetWarnings;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for {@see FormJourneyAuthor}.
 *
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
#[CoversClass(\OCA\Buildiq\Service\FormJourneyAuthor::class)]
#[UsesClass(\OCA\Buildiq\Service\JourneyStore::class)]
#[UsesClass(\OCA\Buildiq\Service\RegistrationFormTargetWarnings::class)]
final class FormJourneyAuthorTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * The writes check double.
	 *
	 * @var JourneyWritesCheckInterface&MockObject
	 */
	private JourneyWritesCheckInterface&MockObject $writes;

	/**
	 * The class under test.
	 *
	 * @var FormJourneyAuthor
	 */
	private FormJourneyAuthor $author;

	/**
	 * Wire the author with the real form mapping and doubles for OpenRegister.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(originalClassName: ObjectServiceInterface::class);
		$this->writes  = $this->createMock(originalClassName: JourneyWritesCheckInterface::class);
		$this->author  = new FormJourneyAuthor(
			objects: $this->objects,
			forms: new RegistrationFormTargetWarnings(check: $this->createMock(originalClassName: FormDestinationCheck::class)),
			writes: $this->writes,
			journeys: new JourneyStore(objects: $this->objects)
		);
	}//end setUp()

	/**
	 * A published public form becomes a published anonymous journey writing its fields, type and presets.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/journey-designer/spec.md#a-public-form-becomes-an-anonymous-journey
	 */
	public function testAPublicFormBecomesAnAnonymousJourney(): void {
		$journey = $this->author->journeyOf(form: $this->form(), formId: 'f-1');

		$this->assertSame(expected: 'published', actual: $journey['status']);
		$this->assertSame(expected: 'anonymous', actual: $journey['access']);
		$this->assertArrayNotHasKey(key: 'minTrust', array: $journey);
		$this->assertSame(expected: 'f-1', actual: $journey['sourceForm']);
		$this->assertCount(expectedCount: 1, haystack: $journey['steps']);

		$step = $journey['steps'][0];
		$this->assertSame(expected: FormJourneyAuthor::STEP_ID, actual: $step['id']);
		$this->assertSame(expected: 'form', actual: $step['type']);
		$this->assertSame(expected: 'f-1', actual: $step['formId']);

		$write = $step['writes'][0];
		$this->assertSame(expected: 'dossiq', actual: $write['register']);
		$this->assertSame(expected: 'case', actual: $write['schema']);
		$this->assertSame(expected: ['omschrijving', 'locatie'], actual: array_column($write['mapping']['fields'], 'field'));
		$this->assertSame(expected: ['omschrijving', 'locatie'], actual: array_column($write['mapping']['fields'], 'property'));
		$this->assertSame(expected: ['caseType' => 'melding', 'intakeChannel' => 'portal'], actual: $write['mapping']['fixed']);
	}//end testAPublicFormBecomesAnAnonymousJourney()

	/**
	 * A form with a sign-in level declares minTrust and the level; a draft form gives a draft journey.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/journey-designer/spec.md#a-form-with-a-sign-in-level
	 */
	public function testAFormWithASignInLevel(): void {
		$form = ['isPublic' => false, 'minTrust' => 'substantial', 'status' => 'draft'] + $this->form();

		$journey = $this->author->journeyOf(form: $form, formId: 'f-1');

		$this->assertSame(expected: 'minTrust', actual: $journey['access']);
		$this->assertSame(expected: 'substantial', actual: $journey['minTrust']);
		$this->assertSame(expected: 'draft', actual: $journey['status']);
	}//end testAFormWithASignInLevel()

	/**
	 * A form that is neither public nor asks a sign-in level takes a signed-in filer.
	 *
	 * @return void
	 */
	public function testAPrivateFormTakesASignedInFiler(): void {
		$this->assertSame(expected: 'authenticated', actual: FormJourneyAuthor::accessOf(form: ['isPublic' => false]));
		$this->assertSame(expected: 'authenticated', actual: FormJourneyAuthor::accessOf(form: []));
	}//end testAPrivateFormTakesASignedInFiler()

	/**
	 * A form that asks the lowest sign-in takes any signed-in filer: OpenRegister
	 * refuses every `minTrust` journey, so `low` there would refuse a resident
	 * who is signed in.
	 *
	 * @return void
	 */
	public function testALowSignInLevelTakesASignedInFiler(): void {
		$this->assertSame(expected: 'authenticated', actual: FormJourneyAuthor::accessOf(form: ['isPublic' => false, 'minTrust' => 'low']));
		$this->assertSame(expected: 'authenticated', actual: FormJourneyAuthor::accessOf(form: ['minTrust' => ' low ']));
		$this->assertSame(expected: 'minTrust', actual: FormJourneyAuthor::accessOf(form: ['minTrust' => 'substantial']));
		$this->assertSame(expected: 'minTrust', actual: FormJourneyAuthor::accessOf(form: ['minTrust' => 'high']));
	}//end testALowSignInLevelTakesASignedInFiler()

	/**
	 * A destination of the caller's own renames fields, adds fixed values and keys a journey of its own.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/journey-designer/spec.md#a-binding-with-its-own-destination
	 */
	public function testABindingWithItsOwnDestination(): void {
		$own   = $this->author->journeyOf(form: $this->form(), formId: 'f-1');
		$bound = $this->author->journeyOf(
			form: $this->form(),
			formId: 'f-1',
			destination: ['register' => 'dossiq', 'schema' => 'request', 'fields' => ['locatie' => 'adres'], 'fixed' => ['source' => 'portal-x']]
		);

		$write = $bound['steps'][0]['writes'][0];
		$this->assertSame(expected: 'request', actual: $write['schema']);
		$this->assertSame(expected: ['omschrijving', 'adres'], actual: array_column($write['mapping']['fields'], 'property'));
		$this->assertSame(expected: ['omschrijving', 'locatie'], actual: array_column($write['mapping']['fields'], 'field'));
		$this->assertSame(expected: 'portal-x', actual: $write['mapping']['fixed']['source']);
		$this->assertNotSame(expected: $own['sourceKey'], actual: $bound['sourceKey']);
		$this->assertNotSame(expected: FormJourneyAuthor::uuidOf(key: $own['sourceKey']), actual: FormJourneyAuthor::uuidOf(key: $bound['sourceKey']));
	}//end testABindingWithItsOwnDestination()

	/**
	 * The same form and destination always give the same key and a well-formed uuid, whatever the order of renames.
	 *
	 * @return void
	 */
	public function testTheSameFormAndDestinationGiveTheSameJourneyId(): void {
		$target = ['register' => 'r', 'schema' => 's', 'fields' => ['a' => 'x', 'b' => 'y'], 'fixed' => ['p' => 1, 'q' => 2]];
		$shuffled = ['register' => 'r', 'schema' => 's', 'fields' => ['b' => 'y', 'a' => 'x'], 'fixed' => ['q' => 2, 'p' => 1]];

		$key = FormJourneyAuthor::keyOf(formId: 'f-1', target: $target);
		$this->assertSame(expected: $key, actual: FormJourneyAuthor::keyOf(formId: 'f-1', target: $shuffled));
		$this->assertNotSame(expected: $key, actual: FormJourneyAuthor::keyOf(formId: 'f-2', target: $target));

		$uuid = FormJourneyAuthor::uuidOf(key: $key);
		$this->assertSame(expected: $uuid, actual: FormJourneyAuthor::uuidOf(key: $key));
		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', string: $uuid);
	}//end testTheSameFormAndDestinationGiveTheSameJourneyId()

	/**
	 * Authoring stores the journey under the derived uuid and returns it as the reference; again, the same uuid.
	 *
	 * @return void
	 */
	public function testAuthoringStoresUnderTheDerivedId(): void {
		$this->objects->method('find')->willReturn($this->entity(uuid: 'f-1', data: $this->form()));
		$this->writes->expects($this->exactly(count: 2))->method('findings')
			->with($this->callback(callback: static fn (array $journey): bool => ($journey['audience'] ?? null) === 'public'))
			->willReturn([]);

		$saved = [];
		$this->objects->expects($this->exactly(count: 2))->method('saveObject')
			->willReturnCallback(function (array $object, $options) use (&$saved): ObjectEntityInterface {
				$this->assertArrayNotHasKey(key: 'audience', array: $object);
				$saved[] = $options->uuid;
				return $this->entity(uuid: (string)$options->uuid, data: $object);
			});

		$first  = $this->author->author(formId: 'f-1');
		$second = $this->author->author(formId: ' f-1 ');

		$this->assertSame(expected: [], actual: $first['findings']);
		$this->assertSame(expected: $saved[0], actual: $first['journeyRef']);
		$this->assertSame(expected: $first['journeyRef'], actual: $second['journeyRef']);
		$this->assertSame(expected: $saved[0], actual: $saved[1]);
		$this->assertSame(expected: $first['journeyRef'], actual: $first['journey']['id']);
	}//end testAuthoringStoresUnderTheDerivedId()

	/**
	 * A field added to the form after its journey was authored: authoring again answers
	 * the same journey id, and the stored journey now writes the new field.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/journey-designer/spec.md#the-form-changed
	 */
	public function testAFormThatChangedIsAuthoredUnderTheSameJourney(): void {
		$changed = $this->form();
		$changed['fields'][] = ['name' => 'foto', 'label' => 'Foto', 'type' => 'text'];
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(uuid: 'f-1', data: $this->form()),
			$this->entity(uuid: 'f-1', data: $changed)
		);
		$this->writes->method('findings')->willReturn([]);
		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$saved): ObjectEntityInterface {
				$saved[] = $object;
				return $this->entity(uuid: (string)$options->uuid, data: $object);
			}
		);

		$first  = $this->author->author(formId: 'f-1');
		$second = $this->author->author(formId: 'f-1');

		$this->assertSame(expected: $first['journeyRef'], actual: $second['journeyRef']);
		$fieldsOf = static fn (array $journey): array => array_column($journey['steps'][0]['writes'][0]['mapping']['fields'], 'field');
		$this->assertSame(expected: ['omschrijving', 'locatie'], actual: $fieldsOf($saved[0]));
		$this->assertSame(expected: ['omschrijving', 'locatie', 'foto'], actual: $fieldsOf($saved[1]));
	}//end testAFormThatChangedIsAuthoredUnderTheSameJourney()

	/**
	 * A refused write stores nothing and hands the findings back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/journey-designer/spec.md#a-refused-write-is-not-stored
	 */
	public function testARefusedWriteIsNotStored(): void {
		$finding = ['step' => 'form', 'property' => 'locatie', 'code' => 'property-unknown', 'message' => 'No such property.'];
		$this->objects->method('find')->willReturn($this->entity(uuid: 'f-1', data: $this->form()));
		$this->writes->method('findings')->willReturn([$finding]);
		$this->objects->expects($this->never())->method('saveObject');

		$result = $this->author->author(formId: 'f-1');

		$this->assertNull(actual: $result['journeyRef']);
		$this->assertSame(expected: [$finding], actual: $result['findings']);
	}//end testARefusedWriteIsNotStored()

	/**
	 * An unknown id, a read that fails, or an object that is no registration form: not found.
	 *
	 * @return void
	 */
	public function testAnUnknownFormIsNotFound(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			null,
			$this->entity(uuid: 'x', data: ['title' => 'not a form']),
			$this->throwException(exception: new RuntimeException('gone'))
		);
		$this->objects->expects($this->never())->method('saveObject');

		foreach (['missing', 'x', 'broken', ''] as $id) {
			try {
				$this->author->author(formId: $id);
				$this->fail(message: 'Expected not found for ' . $id);
			} catch (OutOfBoundsException) {
				$this->addToAssertionCount(count: 1);
			}
		}
	}//end testAnUnknownFormIsNotFound()

	/**
	 * OpenRegister refusing the write surfaces as a runtime failure.
	 *
	 * @return void
	 */
	public function testARefusedSaveIsAFailure(): void {
		$this->objects->method('find')->willReturn($this->entity(uuid: 'f-1', data: $this->form()));
		$this->writes->method('findings')->willReturn([]);
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('schema missing'));

		$this->expectException(exception: RuntimeException::class);
		$this->expectExceptionMessage(message: 'OpenRegister refused the journey: schema missing');

		$this->author->author(formId: 'f-1');
	}//end testARefusedSaveIsAFailure()

	/**
	 * A published public form on dossiq/case.
	 *
	 * @return array<string, mixed> The form.
	 */
	private function form(): array {
		return [
			'name'         => 'melding-openbare-ruimte',
			'audience'     => 'client',
			'isPublic'     => true,
			'status'       => 'published',
			'targetApp'    => 'dossiq',
			'register'     => 'dossiq',
			'schema'       => 'case',
			'typeProperty' => 'caseType',
			'typeValue'    => 'melding',
			'fields'       => [
				['name' => 'omschrijving', 'label' => 'Omschrijving', 'type' => 'textarea'],
				['name' => 'locatie', 'label' => 'Locatie', 'type' => 'text'],
			],
			'presets'      => [['field' => 'intakeChannel', 'value' => 'portal', 'hidden' => true]],
		];
	}//end form()

	/**
	 * An object double.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntityInterface The double.
	 */
	private function entity(string $uuid, array $data): ObjectEntityInterface {
		$entity = $this->createMock(originalClassName: ObjectEntityInterface::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()
}//end class
