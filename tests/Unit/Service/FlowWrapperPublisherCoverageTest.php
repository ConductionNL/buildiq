<?php

/**
 * Coverage tests for FlowWrapperPublisher.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-binding-runs-the-flow-on-the-apps-records-req-bqsf-002
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\FlowBindingWrapperService;
use OCA\Buildiq\Service\FlowWrapperPublisher;
use OCA\Buildiq\Tests\Support\FunctionShadow;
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
 * Wrapper flows are published, and kept drafts of the app re-saved and published.
 */
#[CoversClass(FlowWrapperPublisher::class)]
#[UsesClass(FlowBindingWrapperService::class)]
final class FlowWrapperPublisherCoverageTest extends TestCase {

	private FlowService&MockObject $flows;

	private ContainerInterface&MockObject $container;

	private LoggerInterface&MockObject $logger;

	private FlowVersionServiceInterface&MockObject $versions;

	/**
	 * Mock the collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->flows     = $this->createMock(FlowService::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->logger    = $this->createMock(LoggerInterface::class);
		$this->versions  = $this->createMock(FlowVersionServiceInterface::class);
	}//end setUp()

	/**
	 * The publisher under test.
	 *
	 * @return FlowWrapperPublisher
	 */
	private function publisher(): FlowWrapperPublisher {
		return new FlowWrapperPublisher(flowService: $this->flows, container: $this->container, logger: $this->logger);
	}//end publisher()

	/**
	 * A flow.
	 *
	 * @param string $app   The owning app.
	 * @param string $slug  The application slug.
	 * @param string $state The lifecycle state.
	 *
	 * @return Flow
	 */
	private static function flow(string $app = 'buildiq', string $slug = 'permits', string $state = 'draft'): Flow {
		$flow = new Flow();
		$flow->setApp($app);
		$flow->setApplicationSlug($slug);
		$flow->setLifecycleStatus($state);
		return $flow;
	}//end flow()

	/**
	 * publish hands the flow to the versioning service.
	 *
	 * @return void
	 */
	public function testPublishPublishesFlow(): void {
		$flow = self::flow();
		$this->container->method('get')->with(FlowVersionServiceInterface::class)->willReturn($this->versions);
		$this->versions->expects($this->once())->method('publish')->with($flow);
		$this->logger->expects($this->never())->method('warning');

		self::assertTrue($this->publisher()->publish(flow: $flow, name: 'W'));
	}//end testPublishPublishesFlow()

	/**
	 * A failing publish is logged and reported false.
	 *
	 * @return void
	 */
	public function testPublishFailureLogged(): void {
		$this->container->method('get')->willThrowException(new RuntimeException('no versioning'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: wrapper flow "W" could not be published: no versioning');

		self::assertFalse($this->publisher()->publish(flow: self::flow(), name: 'W'));
	}//end testPublishFailureLogged()

	/**
	 * A kept draft wrapper of the app is re-saved with its definition and published.
	 *
	 * @return void
	 */
	public function testRepublishDraftSavesAndPublishes(): void {
		$saved = self::flow();
		$this->flows->method('find')->with('f-1')->willReturn(self::flow());
		$this->flows->expects($this->once())->method('save')->with(['name' => 'W'], 'f-1')->willReturn($saved);
		$this->container->method('get')->willReturn($this->versions);
		$this->versions->expects($this->once())->method('publish')->with($saved);

		self::assertNull($this->publisher()->republishDraft(uuid: 'f-1', name: 'W', appSlug: 'permits', definition: ['name' => 'W']));
	}//end testRepublishDraftSavesAndPublishes()

	/**
	 * An unreadable flow, a published one and another app's flow are left alone.
	 *
	 * @return void
	 */
	public function testRepublishDraftLeavesOthersAlone(): void {
		$this->flows->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('gone')),
			self::flow(state: 'published'),
			self::flow(app: 'other'),
			self::flow(slug: 'elsewhere')
		);
		$this->flows->expects($this->never())->method('save');

		$publisher = $this->publisher();
		for ($i = 0; $i < 4; $i++) {
			self::assertNull($publisher->republishDraft(uuid: 'f-1', name: 'W', appSlug: 'permits', definition: []));
		}
	}//end testRepublishDraftLeavesOthersAlone()

	/**
	 * A save that fails is reported save_failed.
	 *
	 * @return void
	 */
	public function testRepublishDraftSaveFailed(): void {
		$this->flows->method('find')->willReturn(self::flow());
		$this->flows->method('save')->willThrowException(new RuntimeException('invalid'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: wrapper flow "W" could not be saved: invalid');

		self::assertSame(
			['name' => 'W', 'reason' => 'save_failed'],
			$this->publisher()->republishDraft(uuid: 'f-1', name: 'W', appSlug: 'permits', definition: [])
		);
	}//end testRepublishDraftSaveFailed()

	/**
	 * A saved wrapper that cannot be published is reported not_published.
	 *
	 * @return void
	 */
	public function testRepublishDraftNotPublished(): void {
		$this->flows->method('find')->willReturn(self::flow());
		$this->flows->method('save')->willReturn(self::flow());
		$this->container->method('get')->willThrowException(new RuntimeException('down'));

		self::assertSame(
			['name' => 'W', 'reason' => 'not_published'],
			$this->publisher()->republishDraft(uuid: 'f-1', name: 'W', appSlug: 'permits', definition: [])
		);
	}//end testRepublishDraftNotPublished()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Without OpenRegister's flow versioning interface nothing is published and the container is not asked.
	 *
	 * @return void
	 */
	public function testPublishIsRefusedWithoutTheVersioningInterface(): void {
		FunctionShadow::override(
			'interface_exists',
			static fn (array $args, callable $real): bool => ltrim((string)$args[0], '\\') === FlowVersionServiceInterface::class ? false : $real(...$args)
		);
		$this->container->expects($this->never())->method('get');
		$this->versions->expects($this->never())->method('publish');

		self::assertFalse($this->publisher()->publish(flow: self::flow(), name: 'W'));
	}//end testPublishIsRefusedWithoutTheVersioningInterface()
}//end class
