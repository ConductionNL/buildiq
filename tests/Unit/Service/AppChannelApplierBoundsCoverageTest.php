<?php

/**
 * Coverage tests for AppChannelApplier: malformed channels, identity-less blobs, automations and channel bounds.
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

use OCA\Buildiq\Kernel\Values\RepoSource;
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
use OCA\OpenRegister\Contract\ObjectEntityInterface;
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

/**
 * Pins how the applier treats a non-array channel, a connector without an id,
 * an automations channel without integriq, and connectors beyond their bound.
 */
#[CoversClass(AppChannelApplier::class)]
#[UsesClass(AgentChannelProvisioner::class)]
#[UsesClass(ChannelApplyReport::class)]
#[UsesClass(ChannelProvisioners::class)]
#[UsesClass(ConnectorRegisterAvailability::class)]
#[UsesClass(DataRegisterProvisioner::class)]
#[UsesClass(FleetAppId::class)]
#[UsesClass(FlowChannelProvisioner::class)]
#[UsesClass(SkillChannelDelegate::class)]
#[UsesClass(RepoSource::class)]
#[UsesClass(ConnectorCredentialRefs::class)]
class AppChannelApplierBoundsCoverageTest extends TestCase {

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * The app manager double.
	 *
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $appManager;

	/**
	 * The applier's own logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Every saveObject() call: [schema, uuid].
	 *
	 * @var list<array{0:string,1:string|null}>
	 */
	private array $saves = [];

	/**
	 * Wire the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->saves = [];
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->objects->method('findAll')->willReturn([]);
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object, $options): ObjectEntityInterface {
				$this->saves[] = [$options->target->schema, $options->uuid];
				return $this->createMock(ObjectEntityInterface::class);
			}
		);
		$this->appManager = $this->createMock(IAppManager::class);
		$this->appManager->method('isInstalled')->willReturn(true);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * A `channels` value or a channel that is not an array is read as an empty channel.
	 *
	 * @return void
	 */
	public function testANonArrayChannelIsEmpty(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$scalarChannels = $this->applier()->apply(template: ['channels' => 'nope']);
		$scalarChannel = $this->applier()->apply(template: ['channels' => ['connectors' => 'nope', 'automations' => 5]]);

		foreach ([$scalarChannels, $scalarChannel] as $report) {
			self::assertSame(0, $report['channels']['connectors']['declared']);
			self::assertSame(0, $report['channels']['automations']['declared']);
		}

		self::assertSame([], $this->saves);
	}//end testANonArrayChannelIsEmpty()

	/**
	 * A connector blob without an id is a failure, never a write.
	 *
	 * @return void
	 */
	public function testAConnectorWithoutAnIdFails(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);

		$report = $this->applier()->apply(template: ['channels' => ['connectors' => ['source' => ['example' => ['name' => 'No id']]]]]);

		self::assertSame(1, $report['channels']['connectors']['failed']);
		self::assertSame('no-identity-in-blob', $report['channels']['connectors']['items'][0]['reason']);
		self::assertSame('source/example', $report['channels']['connectors']['items'][0]['item']);
		self::assertSame([], $this->saves);
	}//end testAConnectorWithoutAnIdFails()

	/**
	 * Without integriq the automations channel is skipped whole and nothing is written.
	 *
	 * @return void
	 */
	public function testAutomationsAreSkippedWithoutIntegriq(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(false);

		$report = $this->applier()->apply(template: ['channels' => ['automations' => ['a' => ['id' => 'x'], 'b' => ['id' => 'y']]]]);

		self::assertSame('skipped', $report['channels']['automations']['status']);
		self::assertSame(2, $report['channels']['automations']['skipped']);
		self::assertSame([], $this->saves);
	}//end testAutomationsAreSkippedWithoutIntegriq()

	/**
	 * More connectors of one kind than the bound: the excess is reported truncated per kind.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#scenario-exceeding-a-channel-bound-is-reported-not-silent
	 */
	public function testConnectorsBeyondTheBoundAreTruncated(): void {
		$this->appManager->method('isEnabledForUser')->willReturn(true);
		$sources = [];
		for ($i = 0; $i < 2049; $i++) {
			$sources['s' . $i] = ['id' => 'src-' . $i];
		}

		$this->logger->expects(self::once())->method('warning')
			->with('Buildiq channel apply: channel "connectors/source" declared 2049 items but the bound is 2048 — the excess was NOT applied.');

		$report = $this->applier()->apply(template: ['channels' => ['connectors' => ['source' => $sources]]]);

		self::assertSame(2048, $report['channels']['connectors']['created']);
		self::assertSame(1, $report['channels']['connectors']['truncated']);
		self::assertSame('source/s2048', $report['channels']['connectors']['items'][2048]['item']);
		self::assertCount(2048, $this->saves);
	}//end testConnectorsBeyondTheBoundAreTruncated()

	/**
	 * The applier over the doubles, on a migrated (integriq) instance.
	 *
	 * @return AppChannelApplier
	 */
	private function applier(): AppChannelApplier {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new \RuntimeException('absent'));

		return new AppChannelApplier(
			objectService: $this->objects,
			connectorRegister: new ConnectorRegisterAvailability(
				new FakeSlugResolver(['integriq']),
				$this->appManager,
				$this->createMock(LoggerInterface::class)
			),
			provisioners: new ChannelProvisioners(
				registerProvisioner: new DataRegisterProvisioner($registerMapper, $this->createMock(SchemaMapper::class), $this->createMock(LoggerInterface::class)),
				skillDelegate: new SkillChannelDelegate($this->appManager, $this->createMock(ContainerLocator::class), $this->createMock(LoggerInterface::class)),
				flowProvisioner: new FlowChannelProvisioner($this->createMock(FlowService::class), $this->objects, $this->createMock(LoggerInterface::class)),
				agentProvisioner: new AgentChannelProvisioner($this->objects, $this->createMock(LoggerInterface::class))
			),
			logger: $this->logger,
		);
	}//end applier()
}//end class
