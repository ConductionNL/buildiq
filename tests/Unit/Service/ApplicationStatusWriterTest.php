<?php

/**
 * Tests for ApplicationStatusWriter: the status write and the go-live steps of a publish.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\VirtualAppCredentialRegistrarInterface;
use OCA\Buildiq\Service\ApplicationStatusWriter;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Pins that a publish saves the new status and onboards the app, and an unpublish only saves.
 */
#[CoversClass(\OCA\Buildiq\Service\ApplicationStatusWriter::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class ApplicationStatusWriterTest extends TestCase {

	private ObjectServiceInterface&MockObject $objectService;

	private VirtualAppCredentialRegistrarInterface&MockObject $registrar;

	private ApplicationStatusWriter $writer;

	/**
	 * Build the writer over mocked collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->registrar = $this->createMock(VirtualAppCredentialRegistrarInterface::class);
		$this->writer = new ApplicationStatusWriter(logger: new NullLogger(), objectService: $this->objectService, credentialRegistrar: $this->registrar);
	}//end setUp()

	/**
	 * Publishing saves the status, registers the credentials and returns the saved app.
	 *
	 * @return void
	 */
	public function testPublishSavesAndOnboards(): void {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn(['slug' => 'demo', 'status' => 'published']);
		$this->objectService->expects($this->exactly(2))->method('saveObject')->willReturn($entity);
		$this->objectService->method('find')->willThrowException(new RuntimeException('no route'));
		$user = $this->createMock(IUser::class);
		$this->registrar->expects($this->once())->method('onPublish')->with('demo', $user);

		$saved = $this->writer->write(application: ['slug' => 'demo'], change: ['appUuid' => 'u1', 'status' => 'published', 'user' => $user]);

		$this->assertSame('published', $saved['status']);
	}//end testPublishSavesAndOnboards()

	/**
	 * Unpublishing saves the status and onboards nothing.
	 *
	 * @return void
	 */
	public function testUnpublishOnlySaves(): void {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn(['slug' => 'demo', 'status' => 'draft']);
		$this->objectService->expects($this->once())->method('saveObject')->with(
			['slug' => 'demo', 'status' => 'draft'],
			$this->isInstanceOf(ObjectSaveOptions::class)
		)->willReturn($entity);
		$this->registrar->expects($this->never())->method('onPublish');

		$saved = $this->writer->write(application: ['slug' => 'demo'], change: ['appUuid' => 'u1', 'status' => 'draft', 'user' => $this->createMock(IUser::class)]);

		$this->assertSame('draft', $saved['status']);
	}//end testUnpublishOnlySaves()
}//end class
