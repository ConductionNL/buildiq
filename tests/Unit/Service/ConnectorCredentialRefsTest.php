<?php

/**
 * Tests for ConnectorCredentialRefs: unresolvable credential references are reported.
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
use OCA\Buildiq\Service\ConnectorCredentialRefs;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Pins that a credentialRef the instance cannot resolve is reported against its
 * connector, a present one is not, and an inconclusive lookup reports nothing.
 *
 * @spec openspec/specs/app-channel-application/spec.md#requirement-unresolvable-credential-references-are-reported
 */
#[CoversClass(ConnectorCredentialRefs::class)]
#[UsesClass(ChannelApplyReport::class)]
class ConnectorCredentialRefsTest extends TestCase
{
    /**
     * Run collect() against a lookup that answers by credential name.
     *
     * @param array<string,array> $store Lookup answer per credential name
     * @param array<string,mixed> $blob  Connector body
     * @param bool                $throws Whether every lookup throws
     *
     * @return array<string,array<int,string>> The needsCredentials report
     */
    private function collect(array $store, array $blob, bool $throws=false): array
    {
        $objects = $this->createMock(originalClassName: ObjectServiceInterface::class);
        $objects->method('findAll')->willReturnCallback(
            function (array $config) use ($store, $throws): array {
                if ($throws === true) {
                    throw new RuntimeException('broker down');
                }

                return ($store[$config['filters']['name']] ?? []);
            }
        );

        $report = new ChannelApplyReport();
        (new ConnectorCredentialRefs(objectService: $objects, logger: new NullLogger()))->collect(
            connector: ['item' => 'weather', 'blob' => $blob],
            report: $report
        );

        return $report->toArray()['needsCredentials'];
    }

    /**
     * A reference nobody on this instance can resolve is reported with its connector.
     *
     * @return void
     */
    public function testMissingCredentialIsReportedAgainstItsConnector(): void
    {
        $blob = ['auth' => ['credentialRef' => ['credentialName' => 'weather-key']]];

        $this->assertSame(
            expected: ['weather-key' => ['weather']],
            actual: $this->collect(store: [], blob: $blob)
        );
    }

    /**
     * A reference that resolves is not reported.
     *
     * @return void
     */
    public function testResolvableCredentialIsNotReported(): void
    {
        $blob = ['auth' => ['credentialRef' => ['credentialName' => 'weather-key']]];

        $this->assertSame(
            expected: [],
            actual: $this->collect(store: ['weather-key' => [['id' => 1]]], blob: $blob)
        );
    }

    /**
     * References nested deeper in the body are found, a blank name is ignored and
     * a name used twice is reported once.
     *
     * @return void
     */
    public function testNestedReferencesAreFoundBlankIgnoredAndDeduplicated(): void
    {
        $blob = [
            'source' => ['headers' => ['credentialRef' => ['credentialName' => 'a']]],
            'other'  => ['deep' => [['credentialRef' => ['credentialName' => 'a']], ['credentialRef' => ['credentialName' => 'b']]]],
            'blank'  => ['credentialRef' => ['credentialName' => '']],
        ];

        $this->assertSame(
            expected: ['a' => ['weather'], 'b' => ['weather']],
            actual: $this->collect(store: [], blob: $blob)
        );
    }

    /**
     * A failing lookup says nothing: a broker outage must not invent missing credentials.
     *
     * @return void
     */
    public function testInconclusiveLookupReportsNothing(): void
    {
        $blob = ['auth' => ['credentialRef' => ['credentialName' => 'weather-key']]];

        $this->assertSame(
            expected: [],
            actual: $this->collect(store: [], blob: $blob, throws: true)
        );
    }
}
