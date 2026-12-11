<?php

/**
 * Tests for FlowAgentChannelCollector: degraded and defensive paths.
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

use OCA\Buildiq\Service\FlowAgentChannelCollector;
use OCA\Buildiq\Service\FlowAndAgentExportBundler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Buildiq\Tests\Support\FunctionShadow;

/**
 * Pins the empty channel without a bundler, the bound on bindings, the
 * filtering of what the bundler wrote, and the fallback when bundling fails.
 */
#[CoversClass(FlowAgentChannelCollector::class)]
final class FlowAgentChannelCollectorCoverageTest extends TestCase
{
    private const UUID_A = '11111111-2222-3333-4444-555555555555';
    private const UUID_B = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';

    /**
     * Without a bundler the channel is empty.
     *
     * @return void
     */
    public function testNoBundlerIsEmpty(): void
    {
        $collector = new FlowAgentChannelCollector(bundler: null, logger: $this->createMock(LoggerInterface::class));

        self::assertSame(
            ['flows' => [], 'agents' => [], 'declaredFlows' => 0, 'skipped' => []],
            $collector->collect(application: ['flows' => [['x' => 1]]])
        );
    }

    /**
     * A non-array flows value bundles nothing; only valid `<uuid>.json` objects are read back; scratch is removed.
     *
     * @return void
     */
    public function testReadsOnlyValidChannelFiles(): void
    {
        $scratch = null;
        $bundler = $this->createMock(FlowAndAgentExportBundler::class);
        $bundler->expects($this->once())->method('bundle')->willReturnCallback(
            static function (string $rootDir, array $flows, string $applicationSlug) use (&$scratch): array {
                $scratch = $rootDir;
                self::assertSame([], $flows);
                self::assertSame('permits', $applicationSlug);
                mkdir($rootDir . '/lib/Settings/flows', 0o700, true);
                file_put_contents($rootDir . '/lib/Settings/flows/' . self::UUID_A . '.json', '{"name":"a"}');
                file_put_contents($rootDir . '/lib/Settings/flows/' . self::UUID_B . '.json', 'not json');
                file_put_contents($rootDir . '/lib/Settings/flows/not-a-uuid.json', '{"name":"evil"}');
                file_put_contents($rootDir . '/lib/Settings/flows/readme.txt', 'x');
                return [['reason' => 'skip']];
            }
        );

        $collector = new FlowAgentChannelCollector(bundler: $bundler, logger: $this->createMock(LoggerInterface::class));
        $result = $collector->collect(application: ['slug' => 'permits', 'flows' => 'not-a-list']);

        self::assertSame(
            ['flows' => [self::UUID_A => ['name' => 'a']], 'agents' => [], 'declaredFlows' => 0, 'skipped' => [['reason' => 'skip']]],
            $result
        );
        self::assertIsString($scratch);
        self::assertDirectoryDoesNotExist($scratch);
    }

    /**
     * A `<uuid>.json` entry that cannot be read is skipped; the readable one is kept and scratch is removed.
     *
     * @return void
     */
    public function testUnreadableChannelFileIsSkipped(): void
    {
        $scratch = null;
        $bundler = $this->createMock(FlowAndAgentExportBundler::class);
        $bundler->expects($this->once())->method('bundle')->willReturnCallback(
            static function (string $rootDir) use (&$scratch): array {
                $scratch = $rootDir;
                mkdir($rootDir . '/lib/Settings/agents', 0o700, true);
                file_put_contents($rootDir . '/lib/Settings/agents/' . self::UUID_A . '.json', '{"name":"kept"}');
                // A dangling symlink: listed by scandir, unreadable by file_get_contents.
                symlink($rootDir . '/nowhere', $rootDir . '/lib/Settings/agents/' . self::UUID_B . '.json');
                return [];
            }
        );

        $collector = new FlowAgentChannelCollector(bundler: $bundler, logger: $this->createMock(LoggerInterface::class));

        $warnings = [];
        set_error_handler(
            static function (int $errno, string $errstr) use (&$warnings): bool {
                $warnings[] = $errstr;
                return true;
            }
        );
        try {
            $result = $collector->collect(application: ['flows' => []]);
        } finally {
            restore_error_handler();
        }

        self::assertSame(
            ['flows' => [], 'agents' => [self::UUID_A => ['name' => 'kept']], 'declaredFlows' => 0, 'skipped' => []],
            $result
        );
        self::assertCount(1, $warnings);
        self::assertStringContainsString(self::UUID_B, $warnings[0]);
        self::assertIsString($scratch);
        self::assertDirectoryDoesNotExist($scratch);
    }

    /**
     * At most 256 bindings reach the bundler.
     *
     * @return void
     */
    public function testBindingsAreBounded(): void
    {
        $bundler = $this->createMock(FlowAndAgentExportBundler::class);
        $bundler->expects($this->once())->method('bundle')->with(
            $this->anything(),
            $this->callback(static fn (array $flows): bool => count($flows) === 256 && $flows[0] === ['n' => 0]),
            ''
        )->willReturn([]);

        $flows = [];
        for ($i = 0; $i < 300; $i++) {
            $flows[] = ['n' => $i];
        }

        $collector = new FlowAgentChannelCollector(bundler: $bundler, logger: $this->createMock(LoggerInterface::class));
        $result = $collector->collect(application: ['flows' => $flows]);

        self::assertSame(256, $result['declaredFlows']);
        self::assertSame([], $result['flows']);
    }

    /**
     * A failing bundler is logged and answers the empty channel with the declared count; a vanished scratch dir is tolerated.
     *
     * @return void
     */
    public function testBundlerFailureFallsBackToEmpty(): void
    {
        $bundler = $this->createMock(FlowAndAgentExportBundler::class);
        $bundler->method('bundle')->willReturnCallback(
            static function (string $rootDir): array {
                rmdir($rootDir);
                throw new RuntimeException('disk full');
            }
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Buildiq FlowAgentChannelCollector: flows/agents bundling failed: disk full'
        );

        $collector = new FlowAgentChannelCollector(bundler: $bundler, logger: $logger);

        self::assertSame(
            ['flows' => [], 'agents' => [], 'declaredFlows' => 2, 'skipped' => []],
            $collector->collect(application: ['flows' => [['a'], ['b']]])
        );
    }

    protected function tearDown(): void
    {
        FunctionShadow::reset();
        parent::tearDown();
    }

    /**
     * Without a scratch directory nothing is bundled; the empty channel is returned and the reason logged.
     *
     * @return void
     */
    public function testNoScratchDirectoryBundlesNothing(): void
    {
        FunctionShadow::override(
            'mkdir',
            static fn (array $args, callable $real): bool => str_contains((string)$args[0], '/buildiq-repo-flows-') ? false : $real(...$args)
        );
        $bundler = $this->createMock(FlowAndAgentExportBundler::class);
        $bundler->expects($this->never())->method('bundle');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')
            ->with('Buildiq FlowAgentChannelCollector: could not create a scratch directory for the flows/agents channel.');

        self::assertSame(
            ['flows' => [], 'agents' => [], 'declaredFlows' => 2, 'skipped' => []],
            (new FlowAgentChannelCollector(bundler: $bundler, logger: $logger))->collect(application: ['flows' => [['a'], ['b']]])
        );
    }

    /**
     * A channel folder scandir() cannot list reads as empty; the other channel is still read.
     *
     * @return void
     */
    public function testAnUnlistableChannelFolderReadsAsEmpty(): void
    {
        $bundler = $this->createMock(FlowAndAgentExportBundler::class);
        $bundler->method('bundle')->willReturnCallback(
            static function (string $rootDir): array {
                foreach (['flows', 'agents'] as $channel) {
                    mkdir($rootDir . '/lib/Settings/' . $channel, 0o700, true);
                    file_put_contents($rootDir . '/lib/Settings/' . $channel . '/' . self::UUID_A . '.json', '{"name":"' . $channel . '"}');
                }

                return [];
            }
        );
        FunctionShadow::override(
            'scandir',
            static fn (array $args, callable $real): array|false => str_ends_with((string)$args[0], '/lib/Settings/flows') ? false : $real(...$args)
        );

        $result = (new FlowAgentChannelCollector(bundler: $bundler, logger: $this->createMock(LoggerInterface::class)))
            ->collect(application: ['flows' => []]);

        self::assertSame([], $result['flows']);
        self::assertSame([self::UUID_A => ['name' => 'agents']], $result['agents']);
    }
}
