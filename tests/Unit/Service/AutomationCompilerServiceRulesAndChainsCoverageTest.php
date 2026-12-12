<?php

/**
 * Coverage tests for AutomationCompilerService: the rule-set, approval-chain,
 * inbound-trigger and live-status paths of apply(), remove(), status() and
 * approvalState(), plus compileDryRunRule().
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\AutomationFlowBackend;
use OCA\Buildiq\Service\Automation\InboundTriggerDeclarations;
use OCA\Buildiq\Service\AutomationCompilerService;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Db\TaskSequenceMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ApprovalChainAnnotationInstaller;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for the rule-set / approval-chain / inbound / status paths of {@see AutomationCompilerService}.
 */
#[CoversClass(AutomationCompilerService::class)]
#[UsesClass(\OCA\Buildiq\Exception\UnsupportedAutomationCombinationException::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\AiStepNodes::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\AutomationFlowBuilder::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\CompileInput::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\FlowNodeAvailability::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\ScriptStepNodes::class)]
#[UsesClass(\OCA\Buildiq\Service\FeelToJsonLogic::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
#[UsesClass(\OCA\Buildiq\Service\AutomationOutcomeKeys::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\ApprovalFormDeclaration::class)]
#[UsesClass(\OCA\Buildiq\Service\Automation\ApprovalHoldDeclaration::class)]
final class AutomationCompilerServiceRulesAndChainsCoverageTest extends TestCase {

	private ObjectServiceInterface&MockObject $objectService;

	private SchemaMapper&MockObject $schemaMapper;

	private ContainerInterface&MockObject $container;

	private ApprovalChainAnnotationInstaller&MockObject $annotationInstaller;

	private TaskSequenceMapper&MockObject $sequenceMapper;

	private AutomationFlowBackend&MockObject $flowBackend;

	private InboundTriggerDeclarations&MockObject $inbound;

	private LoggerInterface&MockObject $logger;

	/**
	 * Wire the collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->schemaMapper = $this->createMock(SchemaMapper::class);
		$this->annotationInstaller = $this->createMock(ApprovalChainAnnotationInstaller::class);
		$this->sequenceMapper = $this->createMock(TaskSequenceMapper::class);
		$this->flowBackend = $this->createMock(AutomationFlowBackend::class);
		$this->inbound = $this->createMock(InboundTriggerDeclarations::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->container->method('get')->willReturnCallback(
			fn (string $id): object => match ($id) {
				ApprovalChainAnnotationInstaller::class => $this->annotationInstaller,
				TaskSequenceMapper::class => $this->sequenceMapper,
				InboundTriggerDeclarations::class => $this->inbound,
				default => $this->objectService,
			}
		);
	}//end setUp()

	/**
	 * The compiler under test.
	 *
	 * @param bool $injectInbound Whether the inbound declarations arrive through the constructor.
	 *
	 * @return AutomationCompilerService
	 */
	private function compiler(bool $injectInbound = true): AutomationCompilerService {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isInstalled')->willReturn(true);
		$appManager->method('isEnabledForUser')->willReturn(true);

		return new AutomationCompilerService(
			container: $this->container,
			objectService: $this->objectService,
			schemaMapper: $this->schemaMapper,
			appManager: $appManager,
			logger: $this->logger,
			flowBackend: $this->flowBackend,
			inbound: $injectInbound === true ? $this->inbound : null,
		);
	}//end compiler()

	/**
	 * An empty plan, optionally overridden.
	 *
	 * @param array<string,mixed> $overrides Plan keys to replace.
	 *
	 * @return array<string,mixed>
	 */
	private static function plan(array $overrides = []): array {
		return array_merge(
			[
				'notifications' => [],
				'lifecycleActions' => [],
				'schedules' => [],
				'ruleSet' => null,
				'conditionActionRule' => null,
				'approvalChain' => null,
				'hash' => 'sha256:plan',
			],
			$overrides
		);
	}//end plan()

	/**
	 * A rule set plus its condition-action rule.
	 *
	 * @return array<string,mixed>
	 */
	private static function rulePlan(): array {
		return self::plan([
			'ruleSet' => ['slug' => 'aut-abcd1234', 'name' => 'Flag'],
			'conditionActionRule' => ['ruleSetId' => 'aut-abcd1234', 'name' => 'Flag', 'condition' => 'x > 1'],
		]);
	}//end rulePlan()

	/**
	 * Make findAll() answer per schema filter.
	 *
	 * @param array<string,list<mixed>|\Throwable> $bySchema Rows (or a throwable) per schema slug.
	 * @param array<int,array<string,mixed>>       $calls    Captured filter sets.
	 *
	 * @return void
	 */
	private function findAllBySchema(array $bySchema, array &$calls = []): void {
		$this->objectService->method('findAll')->willReturnCallback(
			static function (array $config = []) use ($bySchema, &$calls): array {
				$calls[] = $config['filters'];
				$rows = ($bySchema[$config['filters']['schema']] ?? []);
				if ($rows instanceof \Throwable) {
					throw $rows;
				}

				return $rows;
			}
		);
	}//end findAllBySchema()

	/**
	 * A schema mock with an id and configuration whose writes are captured.
	 *
	 * @param int                  $id       Schema id.
	 * @param array<string,mixed>  $config   Initial configuration.
	 * @param array<string,mixed>|null $captured Last configuration written.
	 *
	 * @return Schema&MockObject
	 */
	private function schema(int $id, array $config, ?array &$captured = null): Schema&MockObject {
		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn($id);
		$current = $config;
		$schema->method('getConfiguration')->willReturnCallback(static function () use (&$current): array {
			return $current;
		});
		$schema->method('setConfiguration')->willReturnCallback(static function ($c) use (&$current, &$captured): void {
			$current = $c;
			$captured = $c;
		});

		return $schema;
	}//end schema()

	/**
	 * A new rule set and its rule are created (no uuid) under the buildiq register.
	 *
	 * @return void
	 */
	public function testApplyCreatesANewRuleSetAndItsRule(): void {
		$calls = [];
		$this->findAllBySchema([], $calls);
		$saved = [];
		$this->objectService->expects($this->exactly(2))->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$saved): ObjectEntityInterface {
				$saved[] = [$object, $options];
				return $this->createMock(ObjectEntityInterface::class);
			}
		);

		$provenance = $this->compiler()->apply(['slug' => 'flag', 'trigger' => ['type' => 'manual']], self::rulePlan());

		self::assertSame('aut-abcd1234', $provenance['ruleSetSlug']);
		self::assertSame(['slug' => 'aut-abcd1234', 'name' => 'Flag'], $saved[0][0]);
		self::assertSame('rule-set', $saved[0][1]->target->schema);
		self::assertSame('buildiq', $saved[0][1]->target->register);
		self::assertNull($saved[0][1]->uuid);
		self::assertSame('x > 1', $saved[1][0]['condition']);
		self::assertSame('condition-action-rule', $saved[1][1]->target->schema);
		self::assertNull($saved[1][1]->uuid);
		self::assertSame(
			[
				['register' => 'buildiq', 'schema' => 'rule-set', 'slug' => 'aut-abcd1234'],
				['register' => 'buildiq', 'schema' => 'condition-action-rule', 'ruleSetId' => 'aut-abcd1234'],
			],
			$calls
		);
	}//end testApplyCreatesANewRuleSetAndItsRule()

	/**
	 * An existing rule set and rule are updated in place by their id/uuid.
	 *
	 * @return void
	 */
	public function testApplyUpdatesTheExistingRuleSetAndRuleByUuid(): void {
		$this->findAllBySchema([
			'rule-set' => [['id' => 'rs-1', 'slug' => 'aut-abcd1234']],
			'condition-action-rule' => [['uuid' => 'car-9']],
		]);
		$uuids = [];
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object, ObjectSaveOptions $options) use (&$uuids): ObjectEntityInterface {
				$uuids[] = [$options->target->schema, $options->uuid];
				return $this->createMock(ObjectEntityInterface::class);
			}
		);

		$this->compiler()->apply(['slug' => 'flag'], self::rulePlan());

		self::assertSame([['rule-set', 'rs-1'], ['condition-action-rule', 'car-9']], $uuids);
	}//end testApplyUpdatesTheExistingRuleSetAndRuleByUuid()

	/**
	 * A failed save is logged, and the slug is still recorded.
	 *
	 * @return void
	 */
	public function testApplyLogsAFailedRuleSetSave(): void {
		$this->findAllBySchema([
			'condition-action-rule' => [['id' => 'car-1']],
		]);
		$this->objectService->method('saveObject')->willThrowException(new RuntimeException('db down'));
		$messages = [];
		$this->logger->expects($this->exactly(2))->method('error')->willReturnCallback(
			static function (string $m) use (&$messages): void {
				$messages[] = $m;
			}
		);

		$provenance = $this->compiler()->apply(['slug' => 'flag'], self::rulePlan());

		self::assertSame('aut-abcd1234', $provenance['ruleSetSlug']);
		self::assertStringContainsString('failed to save RuleSet "aut-abcd1234": db down', $messages[0]);
		self::assertStringContainsString('failed to save ConditionActionRule for "aut-abcd1234": db down', $messages[1]);
	}//end testApplyLogsAFailedRuleSetSave()

	/**
	 * A plan without a rule set removes the prior rule and rule set by id.
	 *
	 * @return void
	 */
	public function testApplyWithoutARuleSetRemovesThePriorOne(): void {
		$this->findAllBySchema([
			'condition-action-rule' => [['uuid' => 'car-1']],
			'rule-set' => [['id' => 'rs-1']],
		]);
		$deleted = [];
		$this->objectService->method('deleteObject')->willReturnCallback(
			static function (ObjectDeletion $d) use (&$deleted): bool {
				$deleted[] = [$d->target->schema, $d->uuid, $d->target->register];
				return true;
			}
		);

		$provenance = $this->compiler()->apply(['slug' => 'flag'], self::plan(), ['ruleSetSlug' => 'aut-old']);

		self::assertArrayNotHasKey('ruleSetSlug', $provenance);
		self::assertSame(
			[['condition-action-rule', 'car-1', 'buildiq'], ['rule-set', 'rs-1', 'buildiq']],
			$deleted
		);
	}//end testApplyWithoutARuleSetRemovesThePriorOne()

	/**
	 * A failed lookup or delete during removal is logged and never thrown; a row without id is not deleted.
	 *
	 * @return void
	 */
	public function testRemoveRuleSetSurvivesFailedLookupAndDelete(): void {
		$this->findAllBySchema([
			'condition-action-rule' => new RuntimeException('lookup broke'),
			'rule-set' => [['id' => 'rs-1']],
		]);
		$this->objectService->expects($this->once())->method('deleteObject')->willThrowException(new RuntimeException('gone'));
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $m) use (&$warnings): void {
			$warnings[] = $m;
		});

		$this->compiler()->remove(['slug' => 'flag'], ['ruleSetSlug' => 'aut-old']);

		self::assertCount(2, $warnings);
		self::assertStringContainsString('findOneObject failed for schema "condition-action-rule": lookup broke', $warnings[0]);
		self::assertStringContainsString('failed to delete rule-set "rs-1": gone', $warnings[1]);
	}//end testRemoveRuleSetSurvivesFailedLookupAndDelete()

	/**
	 * A row without an id is never deleted.
	 *
	 * @return void
	 */
	public function testRemoveRuleSetSkipsRowsWithoutAnId(): void {
		$this->findAllBySchema([
			'condition-action-rule' => [['name' => 'x']],
			'rule-set' => [['slug' => 'aut-old']],
		]);
		$this->objectService->expects($this->never())->method('deleteObject');

		$this->compiler()->remove(['slug' => 'flag'], ['ruleSetSlug' => 'aut-old']);
	}//end testRemoveRuleSetSkipsRowsWithoutAnId()

	/**
	 * Remove drops the provenance-named chain and keeps a hand-authored one.
	 *
	 * @return void
	 */
	public function testRemoveDropsOnlyTheNamedApprovalChain(): void {
		$captured = null;
		$schema = $this->schema(7, [
			'x-openregister-approval-chains' => ['aut-route' => ['approvers' => []], 'manual' => ['approvers' => []]],
			'other' => 1,
		], $captured);
		$this->schemaMapper->method('find')->with('permit')->willReturn($schema);
		$this->schemaMapper->expects($this->once())->method('update')->with($schema);

		$this->compiler()->remove(['trigger' => ['schema' => 'permit']], ['approvalChainName' => 'aut-route']);

		self::assertSame(['x-openregister-approval-chains' => ['manual' => ['approvers' => []]], 'other' => 1], $captured);
	}//end testRemoveDropsOnlyTheNamedApprovalChain()

	/**
	 * Removing the last chain drops the whole configuration key.
	 *
	 * @return void
	 */
	public function testRemoveDropsTheChainsKeyWithTheLastChain(): void {
		$captured = null;
		$schema = $this->schema(7, ['x-openregister-approval-chains' => ['aut-route' => []], 'other' => 1], $captured);
		$this->schemaMapper->method('find')->willReturn($schema);

		$this->compiler()->remove(['trigger' => ['schema' => 'permit']], ['approvalChainName' => 'aut-route']);

		self::assertSame(['other' => 1], $captured);
	}//end testRemoveDropsTheChainsKeyWithTheLastChain()

	/**
	 * No write when the chain is not declared, or the schema is missing.
	 *
	 * @return void
	 */
	public function testRemoveApprovalChainWritesNothingWhenThereIsNothingToRemove(): void {
		$undeclared = $this->schema(3, ['x-openregister-approval-chains' => ['other' => []]]);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string $slug): Schema => match ($slug) {
				'undeclared' => $undeclared,
				default => throw new RuntimeException('missing'),
			}
		);
		$this->schemaMapper->expects($this->never())->method('update');

		$compiler = $this->compiler();
		foreach (['undeclared', 'missing'] as $slug) {
			$compiler->remove(['trigger' => ['schema' => $slug]], ['approvalChainName' => 'aut-route']);
		}
	}//end testRemoveApprovalChainWritesNothingWhenThereIsNothingToRemove()

	/**
	 * Remove hands the prior inbound declarations to integriq (resolved through the container).
	 *
	 * @return void
	 */
	public function testRemoveRemovesTheInboundDeclarations(): void {
		$this->inbound->expects($this->once())->method('remove')->with(['event_subscription' => 'sub-1']);

		$this->compiler(injectInbound: false)->remove(['slug' => 'x'], ['inbound' => ['event_subscription' => 'sub-1']]);
	}//end testRemoveRemovesTheInboundDeclarations()

	/**
	 * An inbound trigger is checked before anything is written, and its declarations are recorded.
	 *
	 * @return void
	 */
	public function testApplyOfAnInboundTriggerRecordsItsDeclarations(): void {
		$order = [];
		$trigger = ['type' => 'webhook-called', 'path' => 'in'];
		$this->inbound->expects($this->once())->method('assertReady')->with($trigger)->willReturnCallback(
			static function () use (&$order): void {
				$order[] = 'assertReady';
			}
		);
		$this->flowBackend->method('apply')->willReturn('flow-1');
		$this->inbound->expects($this->once())->method('apply')
			->with(['slug' => 'hook', 'trigger' => $trigger], 'flow-1', ['event_subscription' => 'old'])
			->willReturnCallback(static function () use (&$order): array {
				$order[] = 'apply';
				return ['event_subscription' => 'new'];
			});

		$provenance = $this->compiler()->apply(
			['slug' => 'hook', 'trigger' => $trigger],
			self::plan(['flow' => ['name' => 'aut-hook']]),
			['inbound' => ['event_subscription' => 'old']]
		);

		self::assertSame(['assertReady', 'apply'], $order);
		self::assertSame('flow-1', $provenance['flowUuid']);
		self::assertSame(['event_subscription' => 'new'], $provenance['inbound']);
	}//end testApplyOfAnInboundTriggerRecordsItsDeclarations()

	/**
	 * A trigger that is no longer inbound clears the prior declarations and records none.
	 *
	 * @return void
	 */
	public function testApplyOfAFormerlyInboundAutomationRecordsNoInbound(): void {
		$this->inbound->expects($this->never())->method('assertReady');
		$this->inbound->expects($this->once())->method('apply')
			->with(['slug' => 'x', 'trigger' => ['type' => 'manual']], null, ['event_subscription' => 'old'])
			->willReturn([]);

		$provenance = $this->compiler()->apply(
			['slug' => 'x', 'trigger' => ['type' => 'manual']],
			self::plan(),
			['inbound' => ['event_subscription' => 'old']]
		);

		self::assertArrayNotHasKey('inbound', $provenance);
	}//end testApplyOfAFormerlyInboundAutomationRecordsNoInbound()

	/**
	 * Status reads the live rule set, rule, schedules and flow; matching state shows no drift.
	 *
	 * @return void
	 */
	public function testStatusComparesTheLiveRuleSetRuleAndSchedules(): void {
		$this->findAllBySchema([
			'rule-set' => [['slug' => 'aut-a', 'name' => 'A', 'version' => '1.0.0', 'status' => 'active', 'ruleType' => 'condition-action', 'ownerApp' => 'claims', 'extra' => 'ignored']],
			'condition-action-rule' => [['ruleSetId' => 'aut-a', 'name' => 'A', 'condition' => 'x', 'actions' => [['type' => 'webhook']], 'active' => false]],
		]);
		$version = $this->createMock(ObjectEntityInterface::class);
		$version->method('jsonSerialize')->willReturn([
			'manifest' => ['schedules' => [['id' => 'aut-a-1', 'cron' => '* * * * *'], ['id' => 'hand'], 'junk']],
		]);
		$this->objectService->method('find')->willReturn($version);
		$this->flowBackend->expects($this->once())->method('live')->with('flow-1')->willReturn(['name' => 'aut-a']);

		$live = [
			'notifications' => [],
			'lifecycleActions' => [],
			'schedules' => [['id' => 'aut-a-1', 'cron' => '* * * * *']],
			'ruleSet' => ['slug' => 'aut-a', 'name' => 'A', 'version' => '1.0.0', 'status' => 'active', 'ruleType' => 'condition-action', 'ownerApp' => 'claims'],
			'conditionActionRule' => ['ruleSetId' => 'aut-a', 'name' => 'A', 'condition' => 'x', 'actions' => [['type' => 'webhook']], 'active' => false],
			'approvalChain' => null,
			'flow' => ['name' => 'aut-a'],
		];
		$compiler = $this->compiler();
		$expected = (new \ReflectionMethod($compiler, 'hashPlan'))->invoke($compiler, $live);

		$status = $compiler->status(
			['slug' => 'a', 'versionUuid' => 'v-1'],
			['compiledHash' => $expected, 'ruleSetSlug' => 'aut-a', 'scheduleIds' => ['aut-a-1'], 'flowUuid' => 'flow-1']
		);

		self::assertSame(['drift' => false, 'compiledHash' => $expected, 'liveHash' => $expected], $status);
	}//end testStatusComparesTheLiveRuleSetRuleAndSchedules()

	/**
	 * Missing rows and an unreadable version read as absent; a different live state shows drift.
	 *
	 * @return void
	 */
	public function testStatusReadsMissingLiveArtifactsAsAbsent(): void {
		$this->findAllBySchema([]);
		$this->objectService->method('find')->willReturnCallback(
			static fn (string $id): ?ObjectEntityInterface => $id === 'v-throw' ? throw new RuntimeException('nope') : null
		);
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('could not load ApplicationVersion "v-throw": nope'));
		$compiler = $this->compiler();
		$hashOfNothing = (new \ReflectionMethod($compiler, 'hashPlan'))->invoke($compiler, []);

		foreach (['v-null', 'v-throw'] as $versionUuid) {
			$status = $compiler->status(
				['slug' => 'a', 'versionUuid' => $versionUuid],
				['compiledHash' => 'sha256:compiled', 'ruleSetSlug' => 'aut-a', 'scheduleIds' => ['aut-a-1']]
			);
			self::assertTrue($status['drift']);
			self::assertSame($hashOfNothing, $status['liveHash']);
		}
	}//end testStatusReadsMissingLiveArtifactsAsAbsent()

	/**
	 * A failing live read reports drift without a live hash.
	 *
	 * @return void
	 */
	public function testStatusReportsDriftWhenTheLiveFetchFails(): void {
		$this->flowBackend->method('live')->willThrowException(new RuntimeException('engine down'));
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('live fetch failed: engine down'));

		$status = $this->compiler()->status(['slug' => 'a'], ['compiledHash' => 'sha256:c', 'flowUuid' => 'flow-1']);

		self::assertSame(['drift' => true, 'compiledHash' => 'sha256:c', 'liveHash' => null], $status);
	}//end testStatusReportsDriftWhenTheLiveFetchFails()

	/**
	 * Status reports a live approval chain in the row shape, with its non-field form and hold.
	 *
	 * @return void
	 */
	public function testStatusReportsTheLiveApprovalChainShape(): void {
		$schema = $this->schema(5, [
			'x-openregister-approval-chains' => [
				'aut-r' => [
					'approvers' => [['role' => 'reviewers', 'form' => ['kind' => 'link', 'url' => 'x']], ['role' => ' '], ['role' => 'board']],
					'enabled' => false,
					'gate' => ['change' => ['fields' => ['amount']]],
				],
			],
		]);
		$this->schemaMapper->method('find')->willReturn($schema);
		$compiler = $this->compiler();
		$live = [
			'approvalChain' => [
				'name' => 'aut-r',
				'steps' => [['order' => 1, 'role' => 'reviewers'], ['order' => 2, 'role' => 'board']],
				'enabled' => false,
				'form' => ['kind' => 'link', 'url' => 'x'],
				'hold' => ['change' => ['fields' => ['amount']]],
			],
		];
		$expected = (new \ReflectionMethod($compiler, 'hashPlan'))->invoke($compiler, $live);

		$status = $compiler->status(['trigger' => ['schema' => 'permit']], ['compiledHash' => $expected, 'approvalChainName' => 'aut-r']);

		self::assertFalse($status['drift']);
	}//end testStatusReportsTheLiveApprovalChainShape()

	/**
	 * Approval state is `none` when the named chain is not declared, or no sequence ran.
	 *
	 * @return void
	 */
	public function testApprovalStateIsNoneWithoutADeclaredChainOrASequence(): void {
		$schema = $this->schema(42, ['x-openregister-approval-chains' => ['aut-x' => ['approvers' => []]]]);
		$this->schemaMapper->method('find')->willReturn($schema);
		$this->annotationInstaller->method('templateIdFor')->with(42, 'aut-x')->willReturn('tpl-1');
		$this->sequenceMapper->expects($this->once())->method('findNewestForTemplate')->with('tpl-1')->willReturn(null);
		$automation = ['trigger' => ['schema' => 'permit']];
		$compiler = $this->compiler();

		self::assertSame('none', $compiler->approvalState($automation, ['approvalChainName' => 'aut-undeclared']));
		self::assertSame('none', $compiler->approvalState($automation, ['approvalChainName' => 'aut-x']));
	}//end testApprovalStateIsNoneWithoutADeclaredChainOrASequence()

	/**
	 * A completed or rejected sequence maps onto approved / rejected.
	 *
	 * @return void
	 */
	public function testApprovalStateMapsCompletedAndRejected(): void {
		$schema = $this->schema(42, ['x-openregister-approval-chains' => ['aut-x' => []]]);
		$this->schemaMapper->method('find')->willReturn($schema);
		$this->annotationInstaller->method('templateIdFor')->willReturn('tpl-1');
		$completed = new \OCA\OpenRegister\Db\TaskSequence();
		$completed->setStatus('completed');
		$rejected = new \OCA\OpenRegister\Db\TaskSequence();
		$rejected->setStatus('rejected');
		$this->sequenceMapper->method('findNewestForTemplate')->willReturnOnConsecutiveCalls($completed, $rejected);
		$compiler = $this->compiler();
		$args = [['trigger' => ['schema' => 'permit']], ['approvalChainName' => 'aut-x']];

		self::assertSame('approved', $compiler->approvalState(...$args));
		self::assertSame('rejected', $compiler->approvalState(...$args));
	}//end testApprovalStateMapsCompletedAndRejected()

	/**
	 * A failing task-engine read is logged and reads as `none`.
	 *
	 * @return void
	 */
	public function testApprovalStateIsNoneWhenTheTaskEngineFails(): void {
		$schema = $this->schema(42, ['x-openregister-approval-chains' => ['aut-x' => []]]);
		$this->schemaMapper->method('find')->willReturn($schema);
		$this->annotationInstaller->method('templateIdFor')->willThrowException(new RuntimeException('no template'));
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('could not read the approval state of "aut-x": no template'));

		self::assertSame('none', $this->compiler()->approvalState(['trigger' => ['schema' => 'permit']], ['approvalChainName' => 'aut-x']));
	}//end testApprovalStateIsNoneWhenTheTaskEngineFails()

	/**
	 * An unknown trigger type with no flow action is refused by name.
	 *
	 * @return void
	 */
	public function testCompileRefusesAnUnknownTrigger(): void {
		$this->expectException(UnsupportedAutomationCombinationException::class);
		$this->expectExceptionMessage('Unknown or unsupported trigger type "object-archived".');

		$this->compiler()->compile([
			'id' => 'a-1',
			'slug' => 'x',
			'trigger' => ['type' => 'object-archived', 'schema' => 'permit'],
			'actions' => [['type' => 'send-notification']],
		]);
	}//end testCompileRefusesAnUnknownTrigger()

	/**
	 * The dry-run rule carries a FEEL condition and maps every action.
	 *
	 * @return void
	 */
	public function testDryRunRuleCarriesAFeelConditionAndMapsActions(): void {
		$rule = $this->compiler()->compileDryRunRule([
			'slug' => 'dry',
			'condition' => ['type' => 'feel', 'expression' => 'amount > 5'],
			'actions' => [
				['type' => 'send-notification', 'subject' => 'Plain subject', 'recipientUid' => 'u1'],
				['type' => 'send-notification', 'subject' => ['nl' => 'Alleen NL']],
				['type' => 'generateDocument', 'templateId' => 't-1', 'output' => 'attach'],
				['type' => 'generateDocument', 'templateId' => 't-2', 'output' => ''],
			],
		]);

		self::assertSame('dry', $rule['name']);
		self::assertSame('amount > 5', $rule['condition']);
		self::assertSame(['subject' => 'Plain subject', 'recipientUid' => 'u1'], $rule['actions'][0]['parameters']);
		self::assertSame('', $rule['actions'][1]['parameters']['subject']);
		self::assertSame(['templateId' => 't-1', 'output' => ['attach']], $rule['actions'][2]['parameters']);
		self::assertSame([], $rule['actions'][3]['parameters']['output']);
		self::assertTrue($rule['active']);
	}//end testDryRunRuleCarriesAFeelConditionAndMapsActions()

	/**
	 * A rule-set condition dispatches the referenced rule set ahead of the actions.
	 *
	 * @return void
	 */
	public function testDryRunRuleCallsAReferencedRuleSetFirst(): void {
		$rule = $this->compiler()->compileDryRunRule([
			'name' => 'Dry',
			'condition' => ['type' => 'rule-set', 'ruleSetSlug' => 'eligibility'],
			'actions' => [['type' => 'webhook', 'url' => 'https://x']],
		]);

		self::assertSame('', $rule['condition']);
		self::assertSame(['type' => 'call-rule-set', 'parameters' => ['ruleSetSlug' => 'eligibility']], $rule['actions'][0]);
		self::assertSame('webhook', $rule['actions'][1]['type']);

		$noRef = $this->compiler()->compileDryRunRule(['condition' => ['type' => 'rule-set'], 'actions' => []]);
		self::assertSame([], $noRef['actions']);
	}//end testDryRunRuleCallsAReferencedRuleSetFirst()

	/**
	 * An approval chain without an approver role is not written; a replaced chain removes the prior one.
	 *
	 * @return void
	 */
	public function testApplyApprovalChainWithoutARoleWritesNothingButRemovesThePriorChain(): void {
		$captured = null;
		$schema = $this->schema(9, ['x-openregister-approval-chains' => ['aut-old' => ['approvers' => []]]], $captured);
		$this->schemaMapper->method('find')->willReturn($schema);
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('declared no approver role for approval chain "aut-new"'));

		$provenance = $this->compiler()->apply(
			['slug' => 'x', 'trigger' => ['type' => 'object-created', 'schema' => 'permit']],
			self::plan(['approvalChain' => ['name' => 'aut-new', 'schema' => 'permit', 'assigneeGroup' => '  ']]),
			['approvalChainName' => 'aut-old']
		);

		self::assertSame('aut-new', $provenance['approvalChainName']);
		self::assertSame([], $captured);
	}//end testApplyApprovalChainWithoutARoleWritesNothingButRemovesThePriorChain()

	/**
	 * An unloadable schema records no chain; a failing id lookup or save is logged.
	 *
	 * @return void
	 */
	public function testApplyApprovalChainLogsUnloadableSchemasAndFailedWrites(): void {
		$byId = $this->schema(9, []);
		$this->schemaMapper->method('find')->willReturnCallback(
			static function (int|string $id) use ($byId): Schema {
				if ($id === 'gone' || $id === 404) {
					throw new RuntimeException('not found');
				}

				return $id === 'lost-id' ? self::schemaWithId(404) : ($id === 'broken' ? self::schemaWithId(9) : $byId);
			}
		);
		$this->schemaMapper->method('update')->willThrowException(new RuntimeException('read-only'));
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $m) use (&$warnings): void {
			$warnings[] = $m;
		});
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains('failed to write approval chain "aut-c": read-only'));
		$compiler = $this->compiler();

		$missing = $compiler->apply(['slug' => 'x'], self::plan(['approvalChain' => ['name' => 'aut-a', 'schema' => 'gone', 'assigneeGroup' => 'r']]));
		$lostId = $compiler->apply(['slug' => 'x'], self::plan(['approvalChain' => ['name' => 'aut-b', 'schema' => 'lost-id', 'assigneeGroup' => 'r']]));
		$failedWrite = $compiler->apply(['slug' => 'x'], self::plan(['approvalChain' => ['name' => 'aut-c', 'schema' => 'broken', 'assigneeGroup' => 'r']]));

		self::assertArrayNotHasKey('approvalChainName', $missing);
		self::assertSame('aut-b', $lostId['approvalChainName']);
		self::assertSame('aut-c', $failedWrite['approvalChainName']);
		self::assertStringContainsString('could not load schema "gone" to apply approval chain "aut-a"', $warnings[1]);
		self::assertStringContainsString('could not load schema id 404: not found', $warnings[2]);
	}//end testApplyApprovalChainLogsUnloadableSchemasAndFailedWrites()

	/**
	 * A schema stub with only an id, for the by-id lookups.
	 *
	 * @param int $id The schema id.
	 *
	 * @return Schema
	 */
	private static function schemaWithId(int $id): Schema {
		$schema = new Schema();
		$schema->setId($id);
		return $schema;
	}//end schemaWithId()

	/**
	 * Lifecycle entries skip a schema without a lifecycle and a transition it does not declare.
	 *
	 * @return void
	 */
	public function testApplyLifecycleActionsSkipsMissingLifecycleAndTransitions(): void {
		$captured = null;
		$withLifecycle = $this->schema(1, [
			'x-openregister-lifecycle' => ['transitions' => ['approve' => ['actions' => [['marker' => 'aut-x', 'old' => true], 'raw']]]],
		], $captured);
		$plain = $this->schema(2, []);
		$this->schemaMapper->method('find')->willReturnCallback(
			static fn (string $slug): Schema => $slug === 'permit' ? $withLifecycle : $plain
		);
		$this->schemaMapper->expects($this->once())->method('update')->with($withLifecycle);

		$provenance = $this->compiler()->apply(['slug' => 'x'], self::plan([
			'lifecycleActions' => [
				['schema' => 'permit', 'transition' => 'approve', 'action' => ['type' => 'webhook-dispatch', 'marker' => 'aut-x']],
				['schema' => 'permit', 'transition' => 'reject', 'action' => ['type' => 'webhook-dispatch', 'marker' => 'aut-x']],
				['schema' => 'plain', 'transition' => 'approve', 'action' => ['type' => 'webhook-dispatch', 'marker' => 'aut-x']],
			],
		]));

		self::assertSame([['schema' => 'permit', 'transition' => 'approve', 'marker' => 'aut-x']], $provenance['lifecycleActions']);
		self::assertSame(
			['raw', ['type' => 'webhook-dispatch', 'marker' => 'aut-x']],
			$captured['x-openregister-lifecycle']['transitions']['approve']['actions']
		);
		self::assertArrayNotHasKey('reject', $captured['x-openregister-lifecycle']['transitions']);
	}//end testApplyLifecycleActionsSkipsMissingLifecycleAndTransitions()
	/**
	 * Updated and deleted events compile onto their dialect trigger names.
	 *
	 * @return void
	 */
	public function testUpdatedAndDeletedEventsCompileOntoTheirDialectTriggers(): void {
		$compiler = $this->compiler();
		foreach (['object-updated' => 'updated', 'object-deleted' => 'deleted'] as $trigger => $dialect) {
			$plan = $compiler->compile([
				'id' => 'a-1',
				'slug' => 'n',
				'trigger' => ['type' => $trigger, 'schema' => 'permit'],
				'actions' => [['type' => 'send-notification', 'subject' => ['en' => 'S']]],
			]);
			self::assertSame(['type' => $dialect], $plan['notifications'][0]['entry']['trigger']);
		}
	}//end testUpdatedAndDeletedEventsCompileOntoTheirDialectTriggers()

	/**
	 * A plan without a chain removes the prior one from the trigger schema.
	 *
	 * @return void
	 */
	public function testApplyWithoutAnApprovalChainRemovesThePriorChain(): void {
		$captured = null;
		$schema = $this->schema(9, ['x-openregister-approval-chains' => ['aut-old' => []], 'keep' => true], $captured);
		$this->schemaMapper->method('find')->with('permit')->willReturn($schema);

		$provenance = $this->compiler()->apply(
			['slug' => 'x', 'trigger' => ['schema' => 'permit']],
			self::plan(),
			['approvalChainName' => 'aut-old']
		);

		self::assertArrayNotHasKey('approvalChainName', $provenance);
		self::assertSame(['keep' => true], $captured);
	}//end testApplyWithoutAnApprovalChainRemovesThePriorChain()

	/**
	 * A malformed chains entry is replaced by a fresh map holding the new chain.
	 *
	 * @return void
	 */
	public function testApplyApprovalChainReplacesAMalformedChainsEntry(): void {
		$captured = null;
		$schema = $this->schema(9, ['x-openregister-approval-chains' => 'garbage'], $captured);
		$this->schemaMapper->method('find')->willReturn($schema);

		$this->compiler()->apply(
			['slug' => 'x'],
			self::plan(['approvalChain' => ['name' => 'aut-n', 'schema' => 'permit', 'assigneeGroup' => 'reviewers', 'enabled' => false]])
		);

		self::assertSame(
			['aut-n' => ['approvers' => [['role' => 'reviewers']], 'enabled' => false]],
			$captured['x-openregister-approval-chains']
		);
	}//end testApplyApprovalChainReplacesAMalformedChainsEntry()

	/**
	 * A chain on a schema with id 0 never asks the task engine.
	 *
	 * @return void
	 */
	public function testApprovalStateIsNoneForSchemaIdZero(): void {
		$this->schemaMapper->method('find')->willReturn($this->schema(0, ['x-openregister-approval-chains' => ['aut-x' => []]]));
		// The engine is never asked: a lookup would fail inside the guarded read and log.
		$this->annotationInstaller->method('templateIdFor')->willThrowException(new RuntimeException('asked'));
		$this->logger->expects($this->never())->method('warning');

		self::assertSame('none', $this->compiler()->approvalState(['trigger' => ['schema' => 'p']], ['approvalChainName' => 'aut-x']));
	}//end testApprovalStateIsNoneForSchemaIdZero()

	/**
	 * Without a version uuid, schedule ids read as no live schedules and no lookup happens.
	 *
	 * @return void
	 */
	public function testStatusWithoutAVersionUuidReadsNoSchedules(): void {
		$this->objectService->expects($this->never())->method('find');
		$compiler = $this->compiler();
		$hashOfNothing = (new \ReflectionMethod($compiler, 'hashPlan'))->invoke($compiler, []);

		$status = $compiler->status(['slug' => 'a'], ['compiledHash' => $hashOfNothing, 'scheduleIds' => ['aut-a-1']]);

		self::assertFalse($status['drift']);
	}//end testStatusWithoutAVersionUuidReadsNoSchedules()
}//end class
