<?php

/**
 * Tests for FlowAndAgentExportBundler's malformed-binding and agent-failure paths.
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

use OCA\Buildiq\Service\FlowAndAgentExportBundler;
use OCA\Buildiq\Service\FlowBindingWrapperService;
use OCA\OpenRegister\Db\FlowMapper;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins that malformed bindings are ignored, a failed agent lookup is a skip,
 * and agents are read from entities and without an id are left out.
 */
#[CoversClass(FlowAndAgentExportBundler::class)]
#[UsesClass(FlowBindingWrapperService::class)]
final class FlowAndAgentExportBundlerEdgesCoverageTest extends TestCase
{
    private FlowMapper&MockObject $flows;
    private ObjectService&MockObject $objects;
    private LoggerInterface&MockObject $logger;
    private string $root;

    /**
     * Wire doubles and a scratch root.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->flows   = $this->createMock(FlowMapper::class);
        $this->objects = $this->createMock(ObjectService::class);
        $this->logger  = $this->createMock(LoggerInterface::class);
        $this->root    = sys_get_temp_dir() . '/ob-bundler-edges-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o755, true);
    }

    /**
     * Remove the scratch root.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /**
     * The bundler under test.
     *
     * @return FlowAndAgentExportBundler
     */
    private function bundler(): FlowAndAgentExportBundler
    {
        $apps = $this->createMock(IAppManager::class);
        $apps->method('isEnabledForUser')->willReturn(false);
        return new FlowAndAgentExportBundler(flowMapper: $this->flows, objectService: $this->objects, appManager: $apps, logger: $this->logger);
    }

    /**
     * Non-array bindings and bindings without a flow uuid never reach the flow mapper.
     *
     * @return void
     */
    public function testMalformedBindingsAreIgnored(): void
    {
        $this->flows->expects($this->never())->method('findByUuid');
        $this->objects->method('findAll')->willReturn([]);

        $skipped = $this->bundler()->bundle(rootDir: $this->root, flows: ['not-a-binding', ['flow' => '   '], ['label' => 'x']], applicationSlug: 'app');

        self::assertSame([], $skipped);
        self::assertDirectoryDoesNotExist($this->root . '/lib/Settings/flows');
    }

    /**
     * A failing agent lookup is logged and reported as a skip.
     *
     * @return void
     */
    public function testAgentLookupFailureIsASkip(): void
    {
        $this->objects->method('findAll')->willThrowException(new RuntimeException('index down'));
        $this->logger->expects($this->once())->method('info')->with('Buildiq export: could not read agents for "app": index down');

        $skipped = $this->bundler()->bundle(rootDir: $this->root, flows: [], applicationSlug: ' app ');

        self::assertSame([['kind' => 'agents', 'ref' => 'app', 'reason' => 'agent lookup failed']], $skipped);
    }

    /**
     * An entity agent is serialised; an agent without an id is left out.
     *
     * @return void
     */
    public function testEntityAgentsAreSerialisedAndIdlessOnesSkipped(): void
    {
        $entity = $this->createMock(ObjectEntity::class);
        $entity->method('jsonSerialize')->willReturn(['@self' => ['id' => 'agent-e'], 'name' => 'From entity']);
        $this->objects->method('findAll')->willReturn([$entity, ['name' => 'No id'], ['@self' => ['id' => ''], 'name' => 'Empty id']]);

        $skipped = $this->bundler()->bundle(rootDir: $this->root, flows: [], applicationSlug: 'app');

        self::assertSame([], $skipped);
        $dir = $this->root . '/lib/Settings/agents';
        self::assertSame(['agent-e.json'], array_values(array_diff(scandir($dir), ['.', '..'])));
        self::assertSame(['name' => 'From entity'], json_decode((string)file_get_contents($dir . '/agent-e.json'), true));
    }
}
