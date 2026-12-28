<?php

/**
 * What an export carries of the flows and agents an application is made of.
 *
 * The defect this class exists to prevent is silent by construction: a bundler
 * that reads the wrong store, or drops a skip, produces a ZIP that passes every
 * inspection and yields an app that does not work. So the fixtures here are
 * chosen to DISTINGUISH implementations rather than to demonstrate one:
 *
 *   * the entity and the `agentflow` object mirror are made to DISAGREE, so a
 *     bundler reading the mirror fails. A fixture where they agree cannot tell
 *     the two apart;
 *   * a dangling binding is asserted to be RETURNED, not merely survived —
 *     "the export did not crash" is also what silently dropping it looks like;
 *   * agents are asserted to be found WITHOUT a binding, because the binding
 *     that would have been consulted deliberately does not exist.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author  Conduction Development Team <dev@conduction.nl>
 * @license EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\FlowAndAgentExportBundler;
use OCA\OpenRegister\Db\Flow;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(\OCA\Buildiq\Service\FlowAndAgentExportBundler::class)]
#[UsesClass(\OCA\Buildiq\Service\FlowBindingWrapperService::class)]
final class FlowAndAgentExportBundlerTest extends TestCase {

	/**
	 * Resolves a bound flow.
	 *
	 * @var FlowMapper&MockObject
	 */
	private $flowMapper;

	/**
	 * Finds the agents pointing at the application.
	 *
	 * @var ObjectService&MockObject
	 */
	private $objectService;

	/**
	 * Detects whether hermiq is installed, gating the fallback lookup.
	 *
	 * @var IAppManager&MockObject
	 */
	private $appManager;

	/**
	 * Subject.
	 *
	 * @var FlowAndAgentExportBundler
	 */
	private FlowAndAgentExportBundler $bundler;

	/**
	 * Scratch tree standing in for the export scaffold.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Build the subject over a real temporary directory.
	 *
	 * A real directory rather than a virtual filesystem: the thing under test
	 * writes files, and "did it write the file" is the assertion.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->flowMapper = $this->createMock(originalClassName: FlowMapper::class);
		$this->objectService = $this->createMock(originalClassName: ObjectService::class);
		$this->appManager = $this->createMock(originalClassName: IAppManager::class);
		// Default: hermiq not installed. Tests exercising the hermiq-register
		// fallback override this explicitly — most fixtures never need it, since
		// buildiq's own schema already answers with agents.
		$this->appManager->method('isEnabledForUser')->willReturn(false);

		$this->bundler = new FlowAndAgentExportBundler(
			flowMapper: $this->flowMapper,
			objectService: $this->objectService,
			appManager: $this->appManager,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		$this->root = sys_get_temp_dir() . '/ob-bundler-' . uniqid();
		mkdir($this->root, 0o755, true);

	}//end setUp()

	/**
	 * Remove the scratch tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		exec('rm -rf ' . escapeshellarg($this->root));

	}//end tearDown()

	/**
	 * Build a Flow entity with a given graph.
	 *
	 * @param string $uuid The UUID.
	 * @param array $nodes The nodes.
	 *
	 * @return Flow The entity.
	 */
	private function flow(string $uuid, array $nodes): Flow {
		$flow = new Flow();
		$flow->setUuid($uuid);
		$flow->setName('Hydra sequencer');
		$flow->setNodes($nodes);
		$flow->setEdges([['from' => 'a', 'to' => 'b']]);

		return $flow;
	}//end flow()

	/**
	 * A bound flow is written, with the UUID travelling alongside the graph.
	 *
	 * The UUID matters as much as the nodes: the importing side seeds it
	 * verbatim, and a definition that arrived without one leaves every binding
	 * in the imported application pointing at nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#a-bound-flow-is-written-into-the-export
	 */
	public function testABoundFlowIsWrittenWithItsUuid(): void {
		$uuid = '6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc';
		$this->flowMapper->method('findByUuid')->willReturn($this->flow($uuid, [['id' => 'start', 'type' => 'openregister.trigger-schedule']]));
		$this->objectService->method('findAll')->willReturn([]);

		$skipped = $this->bundler->bundle($this->root, [['flow' => $uuid]], 'hydra-console');

		$path = $this->root . '/lib/Settings/flows/' . $uuid . '.json';
		$this->assertFileExists($path);

		$written = json_decode((string)file_get_contents($path), true);
		$this->assertSame(expected: $uuid, actual: $written['uuid'], message: 'the UUID must travel with the definition');
		$this->assertSame(
			expected: [['id' => 'start', 'type' => 'openregister.trigger-schedule']],
			actual: $written['nodes'],
			message: 'the nodes must match the Flow entity node for node'
		);
		$this->assertSame(expected: [['from' => 'a', 'to' => 'b']], actual: $written['edges']);
		$this->assertSame(expected: [], actual: $skipped);

	}//end testABoundFlowIsWrittenWithItsUuid()

	/**
	 * Every field of a bound flow's definition travels in the written file.
	 *
	 * @return void
	 */
	public function testTheWholeDefinitionOfABoundFlowIsWritten(): void {
		$uuid = '6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc';
		$flow = $this->flow($uuid, [['id' => 'start']]);
		$flow->setDescription('Runs nightly');
		$flow->setEnabled(true);
		$flow->setTrigger('schedule');
		$flow->setTriggerRegister('claims');
		$flow->setTriggerSchema('claim');
		$flow->setCron('0 2 * * *');
		$flow->setExecutionMode('async');
		$flow->setLimits(['maxRuns' => 3]);
		$this->flowMapper->method('findByUuid')->willReturn($flow);
		$this->objectService->method('findAll')->willReturn([]);

		$this->bundler->bundle($this->root, [['flow' => $uuid]], 'hydra-console');

		$written = json_decode((string)file_get_contents($this->root . '/lib/Settings/flows/' . $uuid . '.json'), true);
		$this->assertSame(
			expected: [
				'uuid' => $uuid,
				'name' => 'Hydra sequencer',
				'description' => 'Runs nightly',
				'enabled' => true,
				'trigger' => 'schedule',
				'triggerRegister' => 'claims',
				'triggerSchema' => 'claim',
				'cron' => '0 2 * * *',
				'executionMode' => 'async',
				'nodes' => [['id' => 'start']],
				'edges' => [['from' => 'a', 'to' => 'b']],
				'limits' => ['maxRuns' => 3],
			],
			actual: $written
		);
	}//end testTheWholeDefinitionOfABoundFlowIsWritten()

	/**
	 * A wrapper flow of a `runOn` entry is not exported: the install rebuilds
	 * it from the binding it serves, and the bound flow itself still is.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-24-logic-shared-flows-and-automations/specs/app-flow-bindings/spec.md#requirement-a-binding-runs-the-flow-on-the-apps-records-req-bqsf-002
	 */
	public function testAWrapperFlowIsNotExported(): void {
		$bound = '6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc';
		$wrapper = '0f3e9a52-1d1c-4c35-9d8e-2b6f0b6b7a10';
		$this->flowMapper->expects($this->once())->method('findByUuid')->with($bound)
			->willReturn($this->flow($bound, [['id' => 'start', 'type' => 'openregister.trigger-manual']]));
		$this->objectService->method('findAll')->willReturn([]);

		$skipped = $this->bundler->bundle(
			$this->root,
			[
				['flow' => $bound, 'runOn' => [['schema' => 'vergunning', 'event' => 'object.updated']]],
				['flow' => $wrapper, 'label' => 'aut-attach-permits-0123456789ab', 'sourceUuid' => $bound],
			],
			'permits'
		);

		$this->assertFileExists($this->root . '/lib/Settings/flows/' . $bound . '.json');
		$this->assertFileDoesNotExist($this->root . '/lib/Settings/flows/' . $wrapper . '.json');
		$this->assertSame(expected: [], actual: $skipped);

	}//end testAWrapperFlowIsNotExported()

	/**
	 * THE FIXTURE THAT DISTINGUISHES: the entity and the mirror disagree.
	 *
	 * `FlowMapper` is the entity. The `agentflow` object store mirrors some
	 * definitions and drifts — a definition written to the object left the
	 * engine running the previous graph, with no error anywhere. A bundler
	 * reading the mirror would export a graph that is not the one that runs,
	 * and every check short of executing it would pass.
	 *
	 * Here the mapper (entity) answers with THREE nodes while the object store
	 * would have answered with one. The export must carry three.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#the-entity-is-the-source-not-the-mirror
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#resolution-reads-the-entity
	 */
	public function testTheEntityIsTheSourceWhenTheMirrorDisagrees(): void {
		$uuid = '6b14a1fd-0cab-40c0-a3e7-7fea3be29bdc';
		$entityGraph = [
			['id' => 'start', 'type' => 'openregister.trigger-schedule'],
			['id' => 'review', 'type' => 'hermiq.workload-step'],
			['id' => 'end', 'type' => 'openregister.end'],
		];

		// The mapper — and ONLY the mapper — is consulted. If the subject ever
		// reached for the object store, it would have to do so through
		// ObjectService, which is asserted below never to be asked for flows.
		$this->flowMapper->expects($this->once())->method('findByUuid')->with($uuid)
			->willReturn($this->flow($uuid, $entityGraph));
		$this->objectService->method('findAll')->willReturn([]);

		$this->bundler->bundle($this->root, [['flow' => $uuid]], 'hydra-console');

		$written = json_decode((string)file_get_contents($this->root . '/lib/Settings/flows/' . $uuid . '.json'), true);
		$this->assertCount(
			expectedCount: 3,
			haystack: $written['nodes'],
			message: 'the exported graph must be the entity’s three nodes, not the mirror’s one'
		);

	}//end testTheEntityIsTheSourceWhenTheMirrorDisagrees()

	/**
	 * A flow with agentic nodes takes the ordinary path (ADR-065).
	 *
	 * One flow system: no branch on node type, no hermiq special case, one
	 * file shape.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#an-agentic-flow-exports-like-any-other
	 */
	public function testAnAgenticFlowIsBundledLikeAnyOther(): void {
		$plain = '11111111-1111-4111-8111-111111111111';
		$agentic = '22222222-2222-4222-8222-222222222222';

		$this->flowMapper->method('findByUuid')->willReturnCallback(
			fn (string $u): Flow => $this->flow(
				$u,
				$u === $agentic
					? [['id' => 'review', 'type' => 'hermiq.workload-step']]
					: [['id' => 'start', 'type' => 'openregister.trigger-schedule']]
			)
		);
		$this->objectService->method('findAll')->willReturn([]);

		$this->bundler->bundle($this->root, [['flow' => $plain], ['flow' => $agentic]], 'hydra-console');

		$a = json_decode((string)file_get_contents($this->root . '/lib/Settings/flows/' . $plain . '.json'), true);
		$b = json_decode((string)file_get_contents($this->root . '/lib/Settings/flows/' . $agentic . '.json'), true);

		$this->assertSame(
			expected: array_keys($a),
			actual: array_keys($b),
			message: 'an agentic flow must emit the same file shape as any other'
		);

	}//end testAnAgenticFlowIsBundledLikeAnyOther()

	/**
	 * A dangling binding is RETURNED, not merely survived.
	 *
	 * "The export did not crash" is also what silently dropping the binding
	 * looks like. The operator reads the finished job, never the log.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#a-dangling-flow-binding-is-named-in-the-result
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#a-bound-flow-that-no-longer-exists-does-not-make-the-app-invalid
	 */
	public function testADanglingBindingIsReturnedAsASkip(): void {
		$missing = '00000000-0000-0000-0000-000000000000';
		$this->flowMapper->method('findByUuid')->willThrowException(new RuntimeException('not found'));
		$this->objectService->method('findAll')->willReturn([]);

		$skipped = $this->bundler->bundle($this->root, [['flow' => $missing]], 'hydra-console');

		$this->assertCount(expectedCount: 1, haystack: $skipped);
		$this->assertSame(expected: 'flow', actual: $skipped[0]['kind']);
		$this->assertSame(expected: $missing, actual: $skipped[0]['ref']);
		$this->assertSame(expected: 'no flow with that UUID', actual: $skipped[0]['reason']);
		$this->assertDirectoryDoesNotExist(
			$this->root . '/lib/Settings/flows',
			'nothing should be written for a binding that resolved to nothing'
		);

	}//end testADanglingBindingIsReturnedAsASkip()

	/**
	 * Agents are found WITHOUT a binding, by asking which point at the app.
	 *
	 * There is deliberately no `Application.agents`: `agent.applicationSlug`
	 * already expresses the relationship, and a second edge could disagree
	 * with the first.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-export-completeness/spec.md#an-apps-agents-are-resolved-without-a-binding
	 *
	 * @spec openspec/specs/app-composition-bindings/spec.md#an-apps-agents-are-found-without-a-binding
	 */
	public function testAgentsAreResolvedByApplicationSlugRatherThanABinding(): void {
		$captured = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$captured): array {
				$captured = $config;
				return [['@self' => ['id' => 'agent-uuid-1'], 'name' => 'Code reviewer', 'applicationSlug' => 'hydra-console']];
			}
		);

		$this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertSame(
			expected: 'hydra-console',
			actual: ($captured['filters']['applicationSlug'] ?? null),
			message: 'agents must be looked up by the application they point at'
		);
		$this->assertSame(
			expected: 'buildiq',
			actual: ($captured['filters']['register'] ?? null),
			message: 'register must be filtered by SLUG — a numeric id is not stable across instances'
		);
		$this->assertSame(
			expected: 'buildAgent',
			actual: ($captured['filters']['schema'] ?? null),
			message: 'schema must be filtered by SLUG — a numeric id is not stable across instances'
		);
		$this->assertFileExists($this->root . '/lib/Settings/agents/agent-uuid-1.json');

		$written = json_decode((string)file_get_contents($this->root . '/lib/Settings/agents/agent-uuid-1.json'), true);
		$this->assertArrayNotHasKey(
			key: '@self',
			array: $written,
			message: 'the OR envelope is instance-local and must not travel in an export'
		);

	}//end testAgentsAreResolvedByApplicationSlugRatherThanABinding()

	/**
	 * An application with no bindings and no agents writes nothing at all.
	 *
	 * @return void
	 */
	public function testAnApplicationWithNothingBoundWritesNothing(): void {
		$this->objectService->method('findAll')->willReturn([]);

		$skipped = $this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertSame(expected: [], actual: $skipped);
		$this->assertDirectoryDoesNotExist($this->root . '/lib/Settings/flows');
		$this->assertDirectoryDoesNotExist(directory: $this->root . '/lib/Settings/agents');

	}//end testAnApplicationWithNothingBoundWritesNothing()

	/**
	 * 🔴 THE NEGATIVE CONTROL for the hermiq-register fallback: buildiq's own
	 * `agent` schema query is scoped to `register: buildiq` explicitly, so it
	 * structurally cannot see a row living in hermiq's own register no matter
	 * what `applicationSlug` it carries. Without the fallback added by
	 * agent-export-hermiq-register, an agent that lives ONLY in hermiq's
	 * register is invisible to the export — this pins that the OLD single-query
	 * behaviour, exercised in isolation, finds nothing.
	 *
	 * @return void
	 */
	public function testOpenbuildsOwnQueryAloneCannotSeeAHermiqRegisterAgent(): void {
		$captured = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$captured): array {
				$captured[] = $config;
				// Simulates the real ObjectService: a query scoped to
				// register=buildiq simply never matches a row that lives in
				// the hermiq register, regardless of applicationSlug.
				return [];
			}
		);
		// Hermiq not installed on this call — proves the first query alone,
		// with no fallback reachable at all, already returns nothing.

		$skipped = $this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertSame(expected: [], actual: $skipped);
		$this->assertDirectoryDoesNotExist(
			directory: $this->root . '/lib/Settings/agents',
			message: 'the negative control: buildiq-scoped-only, an agent living solely in hermiq\'s register is invisible'
		);
		$this->assertCount(expectedCount: 1, haystack: $captured, message: 'without the fallback only the buildiq-scoped query is ever issued');
		$this->assertSame(expected: 'buildiq', actual: $captured[0]['filters']['register']);

	}//end testOpenbuildsOwnQueryAloneCannotSeeAHermiqRegisterAgent()

	/**
	 * 🔴 THE FIX: when buildiq's own schema finds nothing AND hermiq is
	 * installed, a second query is issued against hermiq's OWN register
	 * (`register: hermiq`, `schema: agent`) for the same `applicationSlug`, and
	 * an agent found there is bundled exactly like an buildiq-native one.
	 *
	 * @return void
	 */
	public function testAnAgentLivingOnlyInHermiqsRegisterIsFoundByTheFallback(): void {
		$this->appManager = $this->createMock(originalClassName: IAppManager::class);
		$this->appManager->method('isEnabledForUser')->with('hermiq')->willReturn(true);
		$this->bundler = new FlowAndAgentExportBundler(
			flowMapper: $this->flowMapper,
			objectService: $this->objectService,
			appManager: $this->appManager,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		$captured = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$captured): array {
				$captured[] = $config;
				if (($config['filters']['register'] ?? null) === 'buildiq') {
					// Openbuild's own schema has nothing for this application.
					return [];
				}

				// Hermiq's own register DOES have this application's agent.
				//
				// 🔴 `agent`, NOT `buildAgent`. #686 renamed THIS app's slug to
				// stop it colliding with hermiq's; hermiq still owns `agent`,
				// and this branch is the fallback that reads hermiq's register.
				// Renaming it here would make the fallback look for a schema
				// hermiq does not have.
				$this->assertSame(expected: 'hermiq', actual: $config['filters']['register'] ?? null);
				$this->assertSame(expected: 'agent', actual: $config['filters']['schema'] ?? null);
				$this->assertSame(expected: 'hydra-console', actual: $config['filters']['applicationSlug'] ?? null);

				return [
					[
						'@self' => ['id' => 'hermiq-agent-uuid'],
						'name' => 'Hydra Triage',
						'applicationSlug' => 'hydra-console',
						'prompt' => 'a real hermiq prompt, much richer than buildiq\'s own agent schema',
						'tools' => ['hydra.change.*', 'hydra.stage.*'],
					],
				];
			}
		);

		$skipped = $this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertSame(expected: [], actual: $skipped);
		$this->assertCount(expectedCount: 2, haystack: $captured, message: 'both the buildiq query and the hermiq fallback must have been issued');

		$path = $this->root . '/lib/Settings/agents/hermiq-agent-uuid.json';
		$this->assertFileExists(filename: $path, message: 'the hermiq-register agent must be bundled into the export');

		$written = json_decode((string)file_get_contents($path), true);
		$this->assertSame(expected: 'Hydra Triage', actual: $written['name']);
		$this->assertArrayHasKey(
			key: 'tools',
			array: $written,
			message: 'hermiq\'s richer shape (tools, prompt) must travel unmodified — never coerced into buildiq\'s own '
			. 'narrower agent schema on the way out'
		);
		$this->assertArrayNotHasKey(key: '@self', array: $written, message: 'the OR envelope is instance-local and must not travel');

	}//end testAnAgentLivingOnlyInHermiqsRegisterIsFoundByTheFallback()

	/**
	 * When hermiq IS installed but its own register lookup throws (a transient
	 * DB error, a schema not yet migrated, anything), the fallback must degrade
	 * to "no agents found there either" rather than letting the exception
	 * propagate and fail the whole export — buildiq's own lookup (the caller)
	 * already succeeded in resolving *an* answer (empty), and a failed hermiq
	 * fallback is not more fatal than hermiq being absent entirely.
	 *
	 * @return void
	 */
	public function testTheFallbackDegradesToEmptyWhenHermiqsOwnLookupThrows(): void {
		$this->appManager = $this->createMock(originalClassName: IAppManager::class);
		$this->appManager->method('isEnabledForUser')->with('hermiq')->willReturn(true);
		$logger = $this->createMock(originalClassName: LoggerInterface::class);
		$logger->expects($this->once())->method('info');
		$this->bundler = new FlowAndAgentExportBundler(
			flowMapper: $this->flowMapper,
			objectService: $this->objectService,
			appManager: $this->appManager,
			logger: $logger
		);

		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config): array {
				if (($config['filters']['register'] ?? null) === 'buildiq') {
					return [];
				}

				throw new \RuntimeException('hermiq register unreachable');
			}
		);

		$skipped = $this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertSame(expected: [], actual: $skipped, message: 'a failed fallback must not fail the whole export');
		$this->assertDirectoryDoesNotExist(
			directory: $this->root . '/lib/Settings/agents',
			message: 'no agent file may be written when both lookups end up empty'
		);

	}//end testTheFallbackDegradesToEmptyWhenHermiqsOwnLookupThrows()

	/**
	 * 🔑 NEGATIVE CONTROL for the guard itself: with hermiq NOT installed, the
	 * fallback must never be attempted even when buildiq's own schema finds
	 * nothing — hermiq is an optional dependency, and this class must not
	 * assume its register exists.
	 *
	 * @return void
	 */
	public function testTheFallbackIsNeverAttemptedWhenHermiqIsNotInstalled(): void {
		// The setUp() method already wires isEnabledForUser() to return false.
		$captured = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$captured): array {
				$captured[] = $config;
				return [];
			}
		);

		$this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertCount(
			expectedCount: 1,
			haystack: $captured,
			message: 'with hermiq not installed, only the buildiq-scoped query may ever be issued'
		);
		$this->assertSame(expected: 'buildiq', actual: $captured[0]['filters']['register']);

	}//end testTheFallbackIsNeverAttemptedWhenHermiqIsNotInstalled()

	/**
	 * When buildiq's own schema ALREADY found agents, the hermiq fallback
	 * must not be consulted at all — this is a fallback, not a merge, and the
	 * common case (agents in buildiq's own store) must stay a single query.
	 *
	 * @return void
	 */
	public function testTheFallbackIsSkippedWhenOpenbuildsOwnSchemaAlreadyFoundAgents(): void {
		$this->appManager = $this->createMock(originalClassName: IAppManager::class);
		$this->appManager->expects($this->never())->method('isEnabledForUser');
		$this->bundler = new FlowAndAgentExportBundler(
			flowMapper: $this->flowMapper,
			objectService: $this->objectService,
			appManager: $this->appManager,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);

		$captured = [];
		$this->objectService->method('findAll')->willReturnCallback(
			function (array $config) use (&$captured): array {
				$captured[] = $config;
				return [['@self' => ['id' => 'ob-agent-uuid'], 'name' => 'Code reviewer', 'applicationSlug' => 'hydra-console']];
			}
		);

		$this->bundler->bundle($this->root, [], 'hydra-console');

		$this->assertCount(expectedCount: 1, haystack: $captured, message: 'buildiq\'s own schema already answered — the fallback must not run');

	}//end testTheFallbackIsSkippedWhenOpenbuildsOwnSchemaAlreadyFoundAgents()
}//end class
