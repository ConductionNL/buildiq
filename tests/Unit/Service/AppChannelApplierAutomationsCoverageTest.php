<?php

/**
 * Buildiq AppChannelApplier automations-channel coverage tests.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AgentChannelProvisioner;
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\ChannelApplyReport;
use OCA\Buildiq\Service\ChannelProvisioners;
use OCA\Buildiq\Service\ConnectorCredentialRefs;
use OCA\Buildiq\Service\ConnectorRegisterAvailability;
use OCA\Buildiq\Service\ContainerLocator;
use OCA\Buildiq\Service\DataRegisterProvisioner;
use OCA\Buildiq\Service\FleetAppId;
use OCA\Buildiq\Service\FlowChannelProvisioner;
use OCA\Buildiq\Service\SkillChannelDelegate;
use OCA\Buildiq\Tests\Unit\Support\FakeSlugResolver;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Flow\FlowService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Drives the private automations channel loop directly with a report the test owns.
 */
#[CoversClass(AppChannelApplier::class)]
#[UsesClass(AgentChannelProvisioner::class)]
#[UsesClass(ChannelApplyReport::class)]
#[UsesClass(ChannelProvisioners::class)]
#[UsesClass(ConnectorRegisterAvailability::class)]
#[UsesClass(DataRegisterProvisioner::class)]
#[UsesClass(FlowChannelProvisioner::class)]
#[UsesClass(SkillChannelDelegate::class)]
#[UsesClass(FleetAppId::class)]
#[UsesClass(ConnectorCredentialRefs::class)]
class AppChannelApplierAutomationsCoverageTest extends TestCase {

	/**
	 * OR object read/write double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objectService;

	/**
	 * Logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Build the collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * Build the applier on an instance where integriq is enabled.
	 *
	 * @return AppChannelApplier
	 */
	private function applier(): AppChannelApplier {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$quiet = $this->createMock(LoggerInterface::class);

		return new AppChannelApplier(
			objectService: $this->objectService,
			connectorRegister: new ConnectorRegisterAvailability(
				new FakeSlugResolver(['integriq']),
				$appManager,
				$quiet
			),
			provisioners: new ChannelProvisioners(
				registerProvisioner: new DataRegisterProvisioner(
					$this->createMock(RegisterMapper::class),
					$this->createMock(SchemaMapper::class),
					$quiet
				),
				skillDelegate: new SkillChannelDelegate($appManager, $this->createMock(ContainerLocator::class), $quiet),
				flowProvisioner: new FlowChannelProvisioner($this->createMock(FlowService::class), $this->objectService, $quiet),
				agentProvisioner: new AgentChannelProvisioner($this->objectService, $quiet)
			),
			logger: $this->logger,
		);
	}//end applier()

	/**
	 * Invoke the private automations loop.
	 *
	 * @param array<string,mixed> $automations The channel.
	 * @param ChannelApplyReport $report The report.
	 *
	 * @return void
	 */
	private function applyAutomations(array $automations, ChannelApplyReport $report): void {
		$method = new ReflectionMethod(AppChannelApplier::class, 'applyAutomations');
		$method->invoke($this->applier(), $automations, $report);
	}//end applyAutomations()

	/**
	 * Each automation is written as a `job` object at its published uuid,
	 * insert-only, in the resolved connector register.
	 *
	 * @return void
	 */
	public function testAutomationIsWrittenAsAJobAtItsPublishedUuid(): void {
		$captured = [];
		$this->objectService->expects(self::exactly(2))
			->method('saveObject')
			->willReturnCallback(
				function (...$args) use (&$captured) {
					$captured[] = $args;
					return null;
				}
			);

		$report = new ChannelApplyReport();
		$this->applyAutomations(
			automations: [
				'nightly' => ['id' => 'uuid-nightly', 'name' => 'Nightly'],
				7 => ['id' => 'uuid-seven'],
			],
			report: $report
		);

		self::assertCount(2, $captured);
		$options = $captured[0]['options'] ?? $captured[0][1];
		self::assertSame('integriq', $options->target->register);
		self::assertSame('job', $options->target->schema);
		self::assertSame('uuid-nightly', $options->uuid);
		self::assertTrue($options->policy->failIfExists);
		self::assertSame(['id' => 'uuid-nightly', 'name' => 'Nightly'], $captured[0]['object'] ?? $captured[0][0]);

		$second = $captured[1]['options'] ?? $captured[1][1];
		self::assertSame('uuid-seven', $second->uuid);

		$state = $this->reportState($report);
		self::assertSame(2, $state['automations']['declared']);
		self::assertSame(0, $state['automations']['truncated']);
		$items = array_column($state['connectors']['items'], 'item');
		// Integer slugs are cast to string in the item identity.
		self::assertSame(['automations/nightly', 'automations/7'], $items);
	}//end testAutomationIsWrittenAsAJobAtItsPublishedUuid()

	/**
	 * Past the bound, every further automation is recorded as truncated and
	 * logged, never silently dropped and never written.
	 *
	 * @return void
	 */
	public function testAutomationsPastTheBoundAreTruncatedAndLogged(): void {
		$automations = [];
		for ($i = 0; $i < 514; $i++) {
			$automations['a' . $i] = ['id' => 'uuid-' . $i];
		}

		$this->objectService->expects(self::exactly(512))->method('saveObject');
		$this->logger->expects(self::atLeastOnce())
			->method('warning')
			->with(self::stringContains('automations'));

		$report = new ChannelApplyReport();
		$this->applyAutomations(automations: $automations, report: $report);

		$state = $this->reportState($report);
		self::assertSame(514, $state['automations']['declared']);
		self::assertSame(2, $state['automations']['truncated']);
		self::assertSame(2, $state['automations']['skipped']);
		self::assertSame(
			['a512', 'a513'],
			array_column($state['automations']['items'], 'item')
		);
		self::assertSame(
			ChannelApplyReport::REASON_TRUNCATED,
			$state['automations']['items'][0]['reason']
		);
	}//end testAutomationsPastTheBoundAreTruncatedAndLogged()

	/**
	 * Read the report's per-channel state without going through toArray().
	 *
	 * @param ChannelApplyReport $report The report.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function reportState(ChannelApplyReport $report): array {
		$prop = new \ReflectionProperty(ChannelApplyReport::class, 'channels');
		return $prop->getValue($report);
	}//end reportState()
}//end class
