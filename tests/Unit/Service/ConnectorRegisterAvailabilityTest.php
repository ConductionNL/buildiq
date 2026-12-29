<?php

/**
 * Tests for ConnectorRegisterAvailability: the connector register slug, or a recorded skip.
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

use OCA\Buildiq\Service\ChannelApplyReport;
use OCA\Buildiq\Service\ConnectorRegisterAvailability;
use OCA\Buildiq\Service\FleetAppId;
use OCA\OpenRegister\Contract\RegisterSlugResolution;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Pins that an absent app and an absent register are two different recorded skips,
 * and that a resolved register answers with the slug it is stored under.
 *
 * @spec openspec/specs/app-channel-application/spec.md
 */
#[CoversClass(ConnectorRegisterAvailability::class)]
#[UsesClass(ChannelApplyReport::class)]
#[UsesClass(FleetAppId::class)]
class ConnectorRegisterAvailabilityTest extends TestCase
{
    /**
     * Build the subject over an app manager and a register resolution.
     *
     * @param bool                   $appEnabled Whether the connector app is installed and enabled
     * @param RegisterSlugResolution $resolution What the slug resolver answers
     *
     * @return ConnectorRegisterAvailability
     */
    private function subject(bool $appEnabled, RegisterSlugResolution $resolution): ConnectorRegisterAvailability
    {
        $appManager = $this->createMock(originalClassName: IAppManager::class);
        $appManager->method('isInstalled')->willReturn($appEnabled);
        $appManager->method('isEnabledForUser')->willReturn($appEnabled);

        $resolver = $this->createMock(originalClassName: RegisterSlugResolverInterface::class);
        $resolver->method('resolve')->willReturn($resolution);

        return new ConnectorRegisterAvailability(
            slugResolver: $resolver,
            appManager: $appManager,
            logger: new NullLogger()
        );
    }

    /**
     * Declare a channel with items so a skip balances, then read its skip reason.
     *
     * @param ChannelApplyReport $report The report after the call
     *
     * @return array<string,mixed> The channel entry
     */
    private function channel(ChannelApplyReport $report): array
    {
        return $report->toArray()['channels']['connectors'];
    }

    /**
     * A resolved register answers with the slug it is stored under, and records nothing.
     *
     * @return void
     */
    public function testResolvedRegisterReturnsItsSlug(): void
    {
        $subject = $this->subject(
            appEnabled: true,
            resolution: new RegisterSlugResolution(
                'integriq',
                'openconnector',
                RegisterSlugResolution::RESOLVED,
                ['integriq', 'openconnector'],
                ['openconnector']
            )
        );
        $report = new ChannelApplyReport();
        $report->declareChannel(channel: 'connectors', declared: 0);

        $slug = $subject->slugOrSkip(channel: 'connectors', declared: 0, report: $report);

        $this->assertSame(expected: 'openconnector', actual: $slug);
        $this->assertSame(expected: 0, actual: $this->channelSkipped(report: $report));
    }

    /**
     * A disabled connector app skips the channel as unavailable.
     *
     * @return void
     */
    public function testAbsentAppSkipsTheChannelAsUnavailable(): void
    {
        $subject = $this->subject(
            appEnabled: false,
            resolution: new RegisterSlugResolution('integriq', 'integriq', RegisterSlugResolution::RESOLVED, ['integriq'], ['integriq'])
        );
        $report = new ChannelApplyReport();
        $report->declareChannel(channel: 'connectors', declared: 2);

        $slug = $subject->slugOrSkip(channel: 'connectors', declared: 2, report: $report);

        $this->assertNull(actual: $slug);
        $this->assertSame(
            expected: ConnectorRegisterAvailability::REASON_APP_UNAVAILABLE,
            actual: $this->channel(report: $report)['reason'] ?? null
        );
    }

    /**
     * An enabled app whose register is not on the instance skips with its own reason.
     *
     * @return void
     */
    public function testAbsentRegisterSkipsWithADifferentReason(): void
    {
        $subject = $this->subject(
            appEnabled: true,
            resolution: new RegisterSlugResolution('integriq', null, RegisterSlugResolution::ABSENT, ['integriq', 'openconnector'], [])
        );
        $report = new ChannelApplyReport();
        $report->declareChannel(channel: 'connectors', declared: 2);

        $slug = $subject->slugOrSkip(channel: 'connectors', declared: 2, report: $report);

        $this->assertNull(actual: $slug);
        $this->assertSame(
            expected: ConnectorRegisterAvailability::REASON_REGISTER_ABSENT,
            actual: $this->channel(report: $report)['reason'] ?? null
        );
    }

    /**
     * How many items the channel recorded as skipped.
     *
     * @param ChannelApplyReport $report The report
     *
     * @return int
     */
    private function channelSkipped(ChannelApplyReport $report): int
    {
        return (int) $this->channel(report: $report)['skipped'];
    }
}
