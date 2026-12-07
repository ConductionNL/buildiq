<?php

/**
 * Coverage tests for FlowBindingWrapperService: a failed republish and a wrapper without a flow.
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

use OCA\Buildiq\Service\FlowBindingWrapperService;
use OCA\Buildiq\Service\FlowWrapperPublisher;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Service\Flow\FlowService;
use OCA\OpenRegister\Service\Flow\FlowVersionServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins that a kept draft wrapper whose republish fails is reported, and that a
 * no-longer-wanted wrapper binding without a flow uuid is simply dropped.
 */
#[CoversClass(FlowBindingWrapperService::class)]
#[UsesClass(FlowWrapperPublisher::class)]
class FlowBindingWrapperServiceRepublishCoverageTest extends TestCase {

	private const BOUND = '6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc';

	private const APP = 'a1b2c3d4-0000-4000-8000-000000000001';

	/**
	 * The flows the flow service holds, by uuid.
	 *
	 * @var array<string,Flow>
	 */
	private array $stored = [];

	/**
	 * The flow service double.
	 *
	 * @var FlowService&MockObject
	 */
	private FlowService&MockObject $flows;

	/**
	 * The flow versioning double.
	 *
	 * @var FlowVersionServiceInterface&MockObject
	 */
	private FlowVersionServiceInterface&MockObject $versions;

	/**
	 * Wire the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->flows = $this->createMock(FlowService::class);
		$this->flows->method('save')->willReturnCallback(
			function (array $data, ?string $uuid = null): Flow {
				$flow = new Flow();
				$flow->setUuid($uuid ?? 'wrapper-' . (count($this->stored) + 1));
				$flow->setApp($data['app'] ?? null);
				$flow->setApplicationSlug($data['applicationSlug'] ?? null);
				$this->stored[$flow->getUuid()] = $flow;
				return $flow;
			}
		);
		$this->flows->method('find')->willReturnCallback(
			function (string $uuid): Flow {
				if (isset($this->stored[$uuid]) === false) {
					throw new RuntimeException('No such flow');
				}

				return $this->stored[$uuid];
			}
		);
		$this->versions = $this->createMock(FlowVersionServiceInterface::class);
	}//end setUp()

	/**
	 * A kept wrapper still in draft whose publish fails is reported as not_published, and stays bound.
	 *
	 * @return void
	 */
	public function testAKeptDraftWrapperThatCannotBePublishedIsReported(): void {
		$application = ['slug' => 'permits', 'flows' => [['flow' => self::BOUND, 'label' => 'Archiveer dossier', 'runOn' => [['schema' => 'vergunning', 'event' => 'object.updated']]]]];
		$first = $this->service()->sync(applicationUuid: self::APP, application: $application, register: 'r');
		self::assertSame([], $first['failed']);
		foreach ($this->stored as $flow) {
			$flow->setLifecycleStatus('draft');
		}

		$this->versions->method('publish')->willThrowException(new RuntimeException('still draft'));
		$again = $this->service()->sync(applicationUuid: self::APP, application: ['slug' => 'permits', 'flows' => $first['flows']], register: 'r');

		self::assertCount(1, $again['failed']);
		self::assertSame('not_published', $again['failed'][0]['reason']);
		self::assertSame($first['flows'], $again['flows']);
		self::assertSame(0, $again['created']);
	}//end testAKeptDraftWrapperThatCannotBePublishedIsReported()

	/**
	 * An unwanted wrapper binding that names no flow is dropped and counted as removed, without a delete.
	 *
	 * @return void
	 */
	public function testAnUnwantedWrapperWithoutAFlowIsDropped(): void {
		$this->flows->expects(self::never())->method('delete');
		$application = ['slug' => 'permits', 'flows' => [['flow' => self::BOUND, 'label' => 'Archiveer dossier', 'runOn' => [['schema' => 'vergunning', 'event' => 'object.updated']]]]];
		$first = $this->service()->sync(applicationUuid: self::APP, application: $application, register: 'r');
		$wrapper = $first['flows'][1];
		self::assertTrue(FlowBindingWrapperService::isWrapper(binding: $wrapper));
		$wrapper['flow'] = '';

		$result = $this->service()->sync(applicationUuid: self::APP, application: ['slug' => 'permits', 'flows' => [$wrapper]], register: 'r');

		self::assertSame(1, $result['removed']);
		self::assertSame([], $result['flows']);
		self::assertSame([], $result['failed']);
	}//end testAnUnwantedWrapperWithoutAFlowIsDropped()

	/**
	 * The service over the doubles.
	 *
	 * @return FlowBindingWrapperService
	 */
	private function service(): FlowBindingWrapperService {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('saveObject')->willReturn($this->createMock(ObjectEntityInterface::class));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturnCallback(static fn (string $id): bool => $id === FlowVersionServiceInterface::class);
		$container->method('get')->willReturnCallback(fn (): object => $this->versions);

		return new FlowBindingWrapperService(
			flowService: $this->flows,
			objectService: $objects,
			container: $container,
			logger: $this->createMock(LoggerInterface::class)
		);
	}//end service()
}//end class
