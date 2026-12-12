<?php

/**
 * Coverage tests for FormJourneyAuthor, with every collaborator doubled.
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
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\JourneyStoreInterface;
use OCA\Buildiq\Kernel\Contracts\JourneyWritesCheckInterface;
use OCA\Buildiq\Kernel\Contracts\RegistrationFormTargetWarningsInterface;
use OCA\Buildiq\Service\FormJourneyAuthor;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for {@see FormJourneyAuthor} with the form mapping, the writes check and the store doubled.
 */
#[CoversClass(FormJourneyAuthor::class)]
final class FormJourneyAuthorFlowCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var RegistrationFormTargetWarningsInterface&MockObject
	 */
	private RegistrationFormTargetWarningsInterface&MockObject $forms;

	/**
	 * @var JourneyWritesCheckInterface&MockObject
	 */
	private JourneyWritesCheckInterface&MockObject $writes;

	/**
	 * @var JourneyStoreInterface&MockObject
	 */
	private JourneyStoreInterface&MockObject $journeys;

	/**
	 * @var FormJourneyAuthor
	 */
	private FormJourneyAuthor $author;

	/**
	 * Wire the author with doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects  = $this->createMock(ObjectServiceInterface::class);
		$this->forms    = $this->createMock(RegistrationFormTargetWarningsInterface::class);
		$this->writes   = $this->createMock(JourneyWritesCheckInterface::class);
		$this->journeys = $this->createMock(JourneyStoreInterface::class);
		$this->forms->method('mappingOf')->willReturn(
			[
				'fields' => [
					['field' => 'omschrijving', 'property' => 'omschrijving'],
					['field' => 'locatie', 'property' => 'locatie'],
				],
				'fixed'  => ['caseType' => 'melding', 'source' => 'form'],
			]
		);
		$this->author = new FormJourneyAuthor(
			objects: $this->objects,
			forms: $this->forms,
			writes: $this->writes,
			journeys: $this->journeys
		);
	}//end setUp()

	/**
	 * A public published form is read past RBAC, checked as the public, and stored under the derived uuid.
	 *
	 * @return void
	 */
	public function testAuthorStoresAPublicFormUnderItsDerivedUuid(): void {
		$this->objects->expects($this->once())->method('find')
			->with(
				'f-1',
				$this->callback(static fn (ObjectFindOptions $o): bool => true),
				false,
				false
			)
			->willReturn($this->entity(data: $this->form()));

		$this->writes->expects($this->once())->method('findings')
			->with($this->callback(static fn (array $j): bool => ($j['audience'] ?? null) === 'public' && $j['access'] === 'anonymous'))
			->willReturn([]);

		$this->journeys->expects($this->once())->method('put')
			->with(
				$this->callback(static fn (array $row): bool => isset($row['audience']) === false && $row['sourceForm'] === 'f-1'),
				$this->callback(
					static fn (?string $uuid): bool => $uuid === FormJourneyAuthor::uuidOf(
						key: FormJourneyAuthor::keyOf(
							formId: 'f-1',
							target: ['register' => 'dossiq', 'schema' => 'case', 'fields' => [], 'fixed' => []]
						)
					)
				)
			)
			->willReturnCallback(static fn (array $row, ?string $uuid): array => $row + ['id' => $uuid]);

		$result = $this->author->author(formId: '  f-1 ');

		$this->assertSame([], $result['findings']);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string)$result['journeyRef']);
		$this->assertSame($result['journeyRef'], $result['journey']['id']);
		$this->assertSame('published', $result['journey']['status']);
		$this->assertSame('Buurtfeest', $result['journey']['title']);
		$this->assertSame('Buurtfeest', $result['journey']['steps'][0]['title']);
		$this->assertStringContainsString('registration form Buurtfeest,', $result['journey']['description']);
		$this->assertSame('submission', $result['journey']['steps'][0]['writes'][0]['as']);
	}//end testAuthorStoresAPublicFormUnderItsDerivedUuid()

	/**
	 * Findings from the writes check stop the store; a signed-in journey is checked without an audience.
	 *
	 * @return void
	 */
	public function testFindingsStopTheStore(): void {
		$finding = ['code' => 'property-unknown'];
		$this->objects->method('find')->willReturn($this->entity(data: ['isPublic' => false] + $this->form()));
		$this->writes->expects($this->once())->method('findings')
			->with($this->callback(static fn (array $j): bool => array_key_exists('audience', $j) === false && $j['access'] === 'authenticated'))
			->willReturn([$finding]);
		$this->journeys->expects($this->never())->method('put');

		$result = $this->author->author(formId: 'f-1');

		$this->assertNull($result['journeyRef']);
		$this->assertSame([$finding], $result['findings']);
		$this->assertSame('f-1', $result['journey']['sourceForm']);
	}//end testFindingsStopTheStore()

	/**
	 * An empty id never reaches OpenRegister; null, a throwing read, and a form without register or schema are not found.
	 *
	 * @return void
	 */
	public function testUnknownFormsAreNotFound(): void {
		$this->objects->expects($this->exactly(4))->method('find')->willReturnOnConsecutiveCalls(
			null,
			$this->throwException(new RuntimeException('gone')),
			$this->entity(data: ['register' => 'r', 'schema' => ' ']),
			$this->entity(data: ['register' => '', 'schema' => 's'])
		);
		$this->writes->expects($this->never())->method('findings');

		foreach (['   ', 'missing', 'broken', 'no-schema', 'no-register'] as $id) {
			try {
				$this->author->author(formId: $id);
				$this->fail('Expected not found for ' . $id);
			} catch (OutOfBoundsException $e) {
				$this->assertSame('No registration form has the id ' . trim($id) . '.', $e->getMessage());
			}
		}
	}//end testUnknownFormsAreNotFound()

	/**
	 * The caller's destination overrides the form's target, renames fields and lays fixed values over the form's.
	 *
	 * @return void
	 */
	public function testDestinationOverridesTarget(): void {
		$journey = $this->author->journeyOf(
			form: $this->form(),
			formId: 'f-1',
			destination: [
				'register' => ' other ',
				'schema'   => ' request ',
				'fields'   => ['locatie' => ' adres ', ' ' => 'x', 'blank' => ' ', 'number' => 5],
				'fixed'    => ['source' => 'portal', ' ' => 'dropped', ' extra ' => true],
			]
		);

		$write = $journey['steps'][0]['writes'][0];
		$this->assertSame('other', $write['register']);
		$this->assertSame('request', $write['schema']);
		$this->assertSame(['omschrijving', 'adres'], array_column($write['mapping']['fields'], 'property'));
		$this->assertSame(['caseType' => 'melding', 'source' => 'portal', 'extra' => true], $write['mapping']['fixed']);
		$this->assertSame(
			FormJourneyAuthor::keyOf(
				formId: 'f-1',
				target: ['register' => 'other', 'schema' => 'request', 'fields' => ['locatie' => 'adres'], 'fixed' => ['source' => 'portal', 'extra' => true]]
			),
			$journey['sourceKey']
		);
	}//end testDestinationOverridesTarget()

	/**
	 * A destination naming only a register falls back to the form's own register and schema.
	 *
	 * @return void
	 */
	public function testHalfADestinationFallsBackToTheForm(): void {
		$journey = $this->author->journeyOf(form: $this->form(), formId: 'f-1', destination: ['register' => 'other']);

		$this->assertSame('dossiq', $journey['steps'][0]['writes'][0]['register']);
		$this->assertSame('case', $journey['steps'][0]['writes'][0]['schema']);
	}//end testHalfADestinationFallsBackToTheForm()

	/**
	 * A nameless draft form gives a draft journey titled Form; a trust level is carried as minTrust.
	 *
	 * @return void
	 */
	public function testNamelessDraftFormWithTrustLevel(): void {
		$form = ['name' => '  ', 'status' => 'concept', 'minTrust' => ' high ', 'isPublic' => true] + $this->form();

		$journey = $this->author->journeyOf(form: $form, formId: 'f-2');

		$this->assertSame('Form', $journey['title']);
		$this->assertSame('Form', $journey['steps'][0]['title']);
		$this->assertSame('draft', $journey['status']);
		$this->assertSame('minTrust', $journey['access']);
		$this->assertSame('high', $journey['minTrust']);
	}//end testNamelessDraftFormWithTrustLevel()

	/**
	 * Access follows the sign-in level first, then isPublic (strictly true).
	 *
	 * @return void
	 */
	public function testAccessOf(): void {
		$this->assertSame('minTrust', FormJourneyAuthor::accessOf(form: ['minTrust' => 'substantial', 'isPublic' => true]));
		$this->assertSame('authenticated', FormJourneyAuthor::accessOf(form: ['minTrust' => ' low ', 'isPublic' => true]));
		$this->assertSame('anonymous', FormJourneyAuthor::accessOf(form: ['isPublic' => true]));
		$this->assertSame('authenticated', FormJourneyAuthor::accessOf(form: ['isPublic' => 'true']));
		$this->assertSame('authenticated', FormJourneyAuthor::accessOf(form: []));
	}//end testAccessOf()

	/**
	 * The uuid is a deterministic version-5 shape built from sha1 of the prefixed key.
	 *
	 * @return void
	 */
	public function testUuidOfShape(): void {
		$hex  = sha1('buildiq-form-journey:k');
		$uuid = FormJourneyAuthor::uuidOf(key: 'k');

		$this->assertSame(substr($hex, 0, 8), substr($uuid, 0, 8));
		$this->assertSame(substr($hex, 8, 4), substr($uuid, 9, 4));
		$this->assertSame('5', $uuid[14]);
		$this->assertContains($uuid[19], ['8', '9', 'a', 'b']);
		$this->assertSame(substr($hex, 20, 12), substr($uuid, 24, 12));
		$this->assertNotSame($uuid, FormJourneyAuthor::uuidOf(key: 'k2'));
	}//end testUuidOfShape()

	/**
	 * The key sorts renames and fixed values, so order does not matter, but values do.
	 *
	 * @return void
	 */
	public function testKeyOfIsOrderIndependent(): void {
		$a = ['register' => 'r', 'schema' => 's', 'fields' => ['a' => 'x', 'b' => 'y'], 'fixed' => ['p' => 1, 'q' => 2]];
		$b = ['register' => 'r', 'schema' => 's', 'fields' => ['b' => 'y', 'a' => 'x'], 'fixed' => ['q' => 2, 'p' => 1]];
		$c = ['register' => 'r', 'schema' => 's2'] + $a;

		$this->assertSame(FormJourneyAuthor::keyOf(formId: 'f', target: $a), FormJourneyAuthor::keyOf(formId: 'f', target: $b));
		$this->assertNotSame(FormJourneyAuthor::keyOf(formId: 'f', target: $a), FormJourneyAuthor::keyOf(formId: 'f', target: $c));
		$this->assertSame(
			sha1((string)json_encode(['f', 'r', 's', ['a' => 'x', 'b' => 'y'], ['p' => 1, 'q' => 2]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
			FormJourneyAuthor::keyOf(formId: 'f', target: $b)
		);
	}//end testKeyOfIsOrderIndependent()

	/**
	 * A published public form.
	 *
	 * @return array<string, mixed> The form.
	 */
	private function form(): array {
		return [
			'name'     => ' Buurtfeest ',
			'isPublic' => true,
			'status'   => 'published',
			'register' => 'dossiq',
			'schema'   => 'case',
		];
	}//end form()

	/**
	 * An object double.
	 *
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntityInterface The double.
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()
}//end class
