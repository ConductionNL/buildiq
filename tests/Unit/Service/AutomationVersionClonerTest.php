<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-009
 */

declare(strict_types=1);

// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.
// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit assertion helpers use positional args.

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\VersionBranch;
use OCA\Buildiq\Service\AutomationCompilerService;
use OCA\Buildiq\Service\AutomationVersionCloner;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Branching a version copies its automations onto the new version, one failure never stops the rest.
 */
class AutomationVersionClonerTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objectService;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * @var AutomationCompilerService&MockObject
	 */
	private AutomationCompilerService $compiler;

	/**
	 * The cloner under test.
	 *
	 * @var AutomationVersionCloner
	 */
	private AutomationVersionCloner $cloner;

	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->compiler = $this->createMock(AutomationCompilerService::class);
		$this->cloner = new AutomationVersionCloner(
			logger: $this->logger,
			objectService: $this->objectService,
			automationCompiler: $this->compiler
		);
	}

	/**
	 * An empty or identical version pair clones nothing and reads nothing.
	 *
	 * @return void
	 */
	public function testNoOpForEmptyOrIdenticalVersions(): void {
		$this->objectService->expects($this->never())->method('findAll');

		$this->assertSame(0, $this->cloner->cloneToVersion('claims', new VersionBranch(sourceVersionUuid: '', newVersionUuid: 'new')));
		$this->assertSame(0, $this->cloner->cloneToVersion('claims', new VersionBranch(sourceVersionUuid: 'old', newVersionUuid: '')));
		$this->assertSame(0, $this->cloner->cloneToVersion('claims', new VersionBranch(sourceVersionUuid: 'same', newVersionUuid: 'same')));
	}

	/**
	 * A failed lookup is logged and clones nothing.
	 *
	 * @return void
	 */
	public function testFailedLookupClonesNothingAndLogs(): void {
		$this->objectService->method('findAll')->willThrowException(new RuntimeException('down'));
		$this->logger->expects($this->once())->method('warning')->with('Buildiq: cloneAutomationsToVersion lookup failed: down');
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertSame(0, $this->cloner->cloneToVersion('claims', new VersionBranch(sourceVersionUuid: 'old', newVersionUuid: 'new')));
	}

	/**
	 * A failing automation is logged by slug and the next one is still cloned.
	 *
	 * @return void
	 */
	public function testOneFailureIsLoggedAndTheNextAutomationIsStillCloned(): void {
		$first = ['id' => 'a-1', 'slug' => 'broken', 'applicationSlug' => 'claims', 'versionUuid' => 'old'];
		$second = ['id' => 'a-2', 'slug' => 'fine', 'applicationSlug' => 'claims', 'versionUuid' => 'old'];
		$this->objectService->method('findAll')->willReturn([$first, $second]);

		$calls = 0;
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$calls): ObjectEntity {
				$calls++;
				if ($object['slug'] === 'broken') {
					throw new RuntimeException('boom');
				}

				$entity = new ObjectEntity();
				$entity->setUuid($options->uuid ?? 'new-uuid');
				$entity->setObject($object);

				return $entity;
			}
		);
		$this->compiler->method('compile')->willReturn([]);
		$this->compiler->method('apply')->willReturn(['compiledHash' => 'sha256:new']);
		$this->logger->expects($this->once())->method('error')->with($this->stringContains('automation "broken"'));

		$this->assertSame(1, $this->cloner->cloneToVersion('claims', new VersionBranch(sourceVersionUuid: 'old', newVersionUuid: 'new')));
		$this->assertSame(3, $calls);
	}

}//end class
