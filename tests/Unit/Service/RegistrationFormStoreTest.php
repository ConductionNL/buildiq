<?php

/**
 * RegistrationFormStore lists the published registration forms of a schema and sets one back to draft.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RegistrationFormStore;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Buildiq\Tests\Support\LegacyObjectArgs;

/**
 * Tests for RegistrationFormStore.
 */
final class RegistrationFormStoreTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The store over the doubles, with the register slug config answering the given value.
	 *
	 * @param string $slug What the register config answers.
	 *
	 * @return RegistrationFormStore The store.
	 */
	private function store(string $slug = 'buildiq'): RegistrationFormStore {
		$this->objects = $this->getMockBuilder(ObjectServiceInterface::class)
			->disableOriginalConstructor()
			->onlyMethods(['setRegister', 'setSchema', 'findAll', 'saveObject'])
			->getMockForAbstractClass();
		$this->logger  = $this->createMock(LoggerInterface::class);
		$appConfig     = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn($slug);

		return new RegistrationFormStore(objectService: $this->objects, appConfig: $appConfig, logger: $this->logger);
	}//end store()

	/**
	 * Only forms that are published and post to the schema come back.
	 *
	 * @return void
	 */
	public function testOnlyPublishedFormsOfTheSchemaAreListed(): void {
		$store = $this->store();
		$this->objects->method('setRegister')->willReturnSelf();
		$this->objects->method('setSchema')->willReturnSelf();
		$this->objects->method('findAll')->willReturn(
			[
				['id' => 'a', 'status' => 'published', 'schema' => 'Case'],
				['id' => 'b', 'status' => 'draft', 'schema' => 'case'],
				['id' => 'c', 'status' => 'published', 'schema' => 'person'],
				'not a row',
			]
		);

		$forms = $store->publishedFor(schemaSlug: 'case');

		$this->assertCount(1, $forms);
		$this->assertSame('a', $forms[0]['id']);
	}//end testOnlyPublishedFormsOfTheSchemaAreListed()

	/**
	 * A failed listing answers no forms and logs the failure.
	 *
	 * @return void
	 */
	public function testAFailedListingIsLoggedAndAnswersNoForms(): void {
		$store = $this->store();
		$this->objects->method('setRegister')->willThrowException(new RuntimeException('down'));
		$this->logger->expects($this->once())->method('error');

		$this->assertSame([], $store->publishedFor(schemaSlug: 'case'));
	}//end testAFailedListingIsLoggedAndAnswersNoForms()

	/**
	 * Unpublishing saves the form as a draft under its own id, without its owner block.
	 *
	 * @return void
	 */
	public function testUnpublishSavesTheFormAsADraftUnderItsId(): void {
		$store = $this->store();
		$this->objects->expects($this->once())
			->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
					'object' => $this->identicalTo(['id' => 'f-1', 'status' => 'draft']),
					'extend' => [],
					'register' => 'buildiq',
					'schema' => 'registrationForm',
					'uuid' => 'f-1',
					'_rbac' => false,
					'_multitenancy' => false,
				]))
			->willReturn($this->createMock(ObjectEntityInterface::class));

		$store->unpublish(form: ['id' => 'f-1', 'status' => 'published', '@self' => ['owner' => 'ann']]);
	}//end testUnpublishSavesTheFormAsADraftUnderItsId()
}//end class
