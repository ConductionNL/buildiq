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
 * @spec openspec/changes/form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\JourneyWritesCheckInterface;
use OCA\Buildiq\Service\FormDestinationCheck;
use OCA\Buildiq\Service\FormJourneyAuthor;
use OCA\Buildiq\Service\RegistrationFormTargetWarnings;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OutOfBoundsException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for {@see FormJourneyAuthor}.
 *
 * @covers \OCA\Buildiq\Service\FormJourneyAuthor
 *
 * @spec openspec/changes/form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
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
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->writes  = $this->createMock(JourneyWritesCheckInterface::class);
		$this->author  = new FormJourneyAuthor(
			objects: $this->objects,
			forms: new RegistrationFormTargetWarnings(check: $this->createMock(FormDestinationCheck::class)),
			writes: $this->writes
		);
	}//end setUp()

	/**
	 * A published public form becomes a published anonymous journey writing its fields, type and presets.
	 *
	 * @return void
	 */
	public function testAPublicFormBecomesAnAnonymousJourney(): void {
		$journey = $this->author->journeyOf(form: $this->form(), formId: 'f-1');

		$this->assertSame('published', $journey['status']);
		$this->assertSame('anonymous', $journey['access']);
		$this->assertArrayNotHasKey('minTrust', $journey);
		$this->assertSame('f-1', $journey['sourceForm']);
		$this->assertCount(1, $journey['steps']);

		$step = $journey['steps'][0];
		$this->assertSame(FormJourneyAuthor::STEP_ID, $step['id']);
		$this->assertSame('form', $step['type']);
		$this->assertSame('f-1', $step['formId']);

		$write = $step['writes'][0];
		$this->assertSame('dossiq', $write['register']);
		$this->assertSame('case', $write['schema']);
		$this->assertSame(['omschrijving', 'locatie'], array_column($write['mapping']['fields'], 'field'));
		$this->assertSame(['omschrijving', 'locatie'], array_column($write['mapping']['fields'], 'property'));
		$this->assertSame(['caseType' => 'melding', 'intakeChannel' => 'portal'], $write['mapping']['fixed']);
	}//end testAPublicFormBecomesAnAnonymousJourney()

	/**
	 * A form with a sign-in level declares minTrust and the level; a draft form gives a draft journey.
	 *
	 * @return void
	 */
	public function testAFormWithASignInLevel(): void {
		$form = ['isPublic' => false, 'minTrust' => 'substantial', 'status' => 'draft'] + $this->form();

		$journey = $this->author->journeyOf(form: $form, formId: 'f-1');

		$this->assertSame('minTrust', $journey['access']);
		$this->assertSame('substantial', $journey['minTrust']);
		$this->assertSame('draft', $journey['status']);
	}//end testAFormWithASignInLevel()

	/**
	 * A form that is neither public nor asks a sign-in level takes a signed-in filer.
	 *
	 * @return void
	 */
	public function testAPrivateFormTakesASignedInFiler(): void {
		$this->assertSame('authenticated', FormJourneyAuthor::accessOf(form: ['isPublic' => false]));
		$this->assertSame('authenticated', FormJourneyAuthor::accessOf(form: []));
	}//end testAPrivateFormTakesASignedInFiler()

	/**
	 * A destination of the caller's own renames fields, adds fixed values and keys a journey of its own.
	 *
	 * @return void
	 */
	public function testABindingWithItsOwnDestination(): void {
		$own   = $this->author->journeyOf(form: $this->form(), formId: 'f-1');
		$bound = $this->author->journeyOf(
			form: $this->form(),
			formId: 'f-1',
			destination: ['register' => 'dossiq', 'schema' => 'request', 'fields' => ['locatie' => 'adres'], 'fixed' => ['source' => 'portal-x']]
		);

		$write = $bound['steps'][0]['writes'][0];
		$this->assertSame('request', $write['schema']);
		$this->assertSame(['omschrijving', 'adres'], array_column($write['mapping']['fields'], 'property'));
		$this->assertSame(['omschrijving', 'locatie'], array_column($write['mapping']['fields'], 'field'));
		$this->assertSame('portal-x', $write['mapping']['fixed']['source']);
		$this->assertNotSame($own['sourceKey'], $bound['sourceKey']);
		$this->assertNotSame(FormJourneyAuthor::uuidOf(key: $own['sourceKey']), FormJourneyAuthor::uuidOf(key: $bound['sourceKey']));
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
		$this->assertSame($key, FormJourneyAuthor::keyOf(formId: 'f-1', target: $shuffled));
		$this->assertNotSame($key, FormJourneyAuthor::keyOf(formId: 'f-2', target: $target));

		$uuid = FormJourneyAuthor::uuidOf(key: $key);
		$this->assertSame($uuid, FormJourneyAuthor::uuidOf(key: $key));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
	}//end testTheSameFormAndDestinationGiveTheSameJourneyId()

	/**
	 * Authoring stores the journey under the derived uuid and returns it as the reference; again, the same uuid.
	 *
	 * @return void
	 */
	public function testAuthoringStoresUnderTheDerivedId(): void {
		$this->objects->method('find')->willReturn($this->entity(uuid: 'f-1', data: $this->form()));
		$this->writes->expects($this->exactly(2))->method('findings')
			->with($this->callback(static fn (array $journey): bool => ($journey['audience'] ?? null) === 'public'))
			->willReturn([]);

		$saved = [];
		$this->objects->expects($this->exactly(2))->method('saveObject')
			->willReturnCallback(function (array $object, $options) use (&$saved): ObjectEntityInterface {
				$this->assertArrayNotHasKey('audience', $object);
				$saved[] = $options->uuid;
				return $this->entity(uuid: (string)$options->uuid, data: $object);
			});

		$first  = $this->author->author(formId: 'f-1');
		$second = $this->author->author(formId: ' f-1 ');

		$this->assertSame([], $first['findings']);
		$this->assertSame($saved[0], $first['journeyRef']);
		$this->assertSame($first['journeyRef'], $second['journeyRef']);
		$this->assertSame($saved[0], $saved[1]);
		$this->assertSame($first['journeyRef'], $first['journey']['id']);
	}//end testAuthoringStoresUnderTheDerivedId()

	/**
	 * A refused write stores nothing and hands the findings back.
	 *
	 * @return void
	 */
	public function testARefusedWriteIsNotStored(): void {
		$finding = ['step' => 'form', 'property' => 'locatie', 'code' => 'property-unknown', 'message' => 'No such property.'];
		$this->objects->method('find')->willReturn($this->entity(uuid: 'f-1', data: $this->form()));
		$this->writes->method('findings')->willReturn([$finding]);
		$this->objects->expects($this->never())->method('saveObject');

		$result = $this->author->author(formId: 'f-1');

		$this->assertNull($result['journeyRef']);
		$this->assertSame([$finding], $result['findings']);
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
			$this->throwException(new RuntimeException('gone'))
		);
		$this->objects->expects($this->never())->method('saveObject');

		foreach (['missing', 'x', 'broken', ''] as $id) {
			try {
				$this->author->author(formId: $id);
				$this->fail('Expected not found for ' . $id);
			} catch (OutOfBoundsException) {
				$this->addToAssertionCount(1);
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

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('OpenRegister refused the journey: schema missing');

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
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()
}//end class
