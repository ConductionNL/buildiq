<?php

/**
 * GitHubShopSearch unit test.
 *
 * A failed search is logged with the token scrubbed out and reported as unreachable;
 * an answered search is reported with its own outcome and passes the catalogue's
 * answer through; without a reporter both still return their body.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\Connection\ConnectionReporter;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\GitHubShopSearch;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the body and the connection report of a failed and of an answered shop search.
 */
#[CoversClass(GitHubShopSearch::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\TokenScrubber::class)]
#[UsesClass(GitHubCatalogService::class)]
class GitHubShopSearchTest extends TestCase
{
    /**
     * The catalogue.
     *
     * @var GitHubCatalogService&MockObject
     */
    private GitHubCatalogService&MockObject $catalog;

    /**
     * The logger.
     *
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface&MockObject $logger;

    /**
     * The connection reporter.
     *
     * @var ConnectionReporter&MockObject
     */
    private ConnectionReporter&MockObject $reporter;

    /**
     * Build the mocks.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->catalog  = $this->createMock(type: GitHubCatalogService::class);
        $this->logger   = $this->createMock(type: LoggerInterface::class);
        $this->reporter = $this->createMock(type: ConnectionReporter::class);
    }//end setUp()

    /**
     * A failed search is logged without the token and reported as unreachable.
     *
     * @return void
     */
    public function testAFailedSearchIsLoggedScrubbedAndReportedUnreachable(): void
    {
        $this->catalog->method('isBrokerAvailable')->willReturn(true);
        $this->logger->expects($this->once())->method('error')->with(
            $this->callback(
                callback: static fn (string $message): bool => str_starts_with($message, 'Buildiq shop: GitHub search failed: ')
                    && str_contains($message, 'ghp_') === false
                    && str_contains($message, '[redacted-token]') === true
            )
        );
        $this->reporter->expects($this->once())->method('reportGitHubSearch')
            ->with(GitHubCatalogService::OUTCOME_UNREACHABLE, true);

        $body = (new GitHubShopSearch(catalogService: $this->catalog, logger: $this->logger, connectionReporter: $this->reporter))
            ->failed(error: new RuntimeException('bad credentials ghp_abcdefghijklmnopqrstuvwxyz0123456789'));

        $this->assertSame(
            expected: [
                'outcome'                   => GitHubCatalogService::OUTCOME_UNREACHABLE,
                'cards'                     => [],
                'brokerCredentialAvailable' => true,
                'rateLimited'               => false,
            ],
            actual: $body
        );
    }//end testAFailedSearchIsLoggedScrubbedAndReportedUnreachable()

    /**
     * An answered search is reported with its own outcome and returned as the catalogue gave it.
     *
     * @return void
     */
    public function testAnAnsweredSearchPassesTheAnswerThroughAndReportsItsOutcome(): void
    {
        $this->catalog->method('isBrokerAvailable')->willReturn(false);
        $this->reporter->expects($this->once())->method('reportGitHubSearch')
            ->with(GitHubCatalogService::OUTCOME_RATE_LIMITED, false);

        $body = (new GitHubShopSearch(catalogService: $this->catalog, logger: $this->logger, connectionReporter: $this->reporter))
            ->answered(
                result: [
                    'outcome'     => GitHubCatalogService::OUTCOME_RATE_LIMITED,
                    'cards'       => [['name' => 'crm']],
                    'brokerUsed'  => true,
                    'rateLimited' => true,
                ]
            );

        $this->assertSame(
            expected: [
                'outcome'                   => GitHubCatalogService::OUTCOME_RATE_LIMITED,
                'cards'                     => [['name' => 'crm']],
                'brokerCredentialAvailable' => false,
                'brokerUsed'                => true,
                'rateLimited'               => true,
            ],
            actual: $body
        );
    }//end testAnAnsweredSearchPassesTheAnswerThroughAndReportsItsOutcome()

    /**
     * Without a reporter both bodies are still returned.
     *
     * @return void
     */
    public function testWithoutAReporterTheBodiesAreStillReturned(): void
    {
        $this->catalog->method('isBrokerAvailable')->willReturn(true);
        $subject = new GitHubShopSearch(catalogService: $this->catalog, logger: $this->logger);

        $failed = $subject->failed(error: new RuntimeException('down'));
        $this->assertSame(expected: [], actual: $failed['cards']);
        $this->assertSame(expected: GitHubCatalogService::OUTCOME_UNREACHABLE, actual: $failed['outcome']);

        $answered = $subject->answered(
            result: ['outcome' => GitHubCatalogService::OUTCOME_OK, 'cards' => [], 'brokerUsed' => false, 'rateLimited' => false]
        );
        $this->assertSame(expected: GitHubCatalogService::OUTCOME_OK, actual: $answered['outcome']);
        $this->assertTrue(condition: $answered['brokerCredentialAvailable']);
    }//end testWithoutAReporterTheBodiesAreStillReturned()
}//end class
