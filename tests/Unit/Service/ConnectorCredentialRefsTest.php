<?php

/**
 * Unit tests for ConnectorCredentialRefs: which credential references of an applied connector do not resolve.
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

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit positional assertions.

use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\ChannelApplyReport;
use OCA\Buildiq\Service\ConnectorCredentialRefs;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for ConnectorCredentialRefs.
 *
 * @spec openspec/specs/app-channel-application/spec.md#requirement-unresolvable-credential-references-are-reported
 */
#[CoversClass(\OCA\Buildiq\Service\ConnectorCredentialRefs::class)]
final class ConnectorCredentialRefsTest extends TestCase {

	/**
	 * OpenRegister object reads.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * PSR logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The class under test.
	 *
	 * @var ConnectorCredentialRefs
	 */
	private ConnectorCredentialRefs $refs;

	/**
	 * Build the class over mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
		$this->refs    = new ConnectorCredentialRefs(objectService: $this->objects, logger: $this->logger);

	}//end setUp()

	/**
	 * A reference that resolves nowhere is reported against its connector; one that resolves is not.
	 *
	 * @return void
	 */
	public function testOnlyTheReferencesThatDoNotResolveAreReported(): void {
		$found = ['present' => [['id' => 1]]];
		$this->objects->method('findAll')->willReturnCallback(
			static fn (array $config): array => ($found[$config['filters']['name']] ?? [])
		);

		$report = new ChannelApplyReport();
		$this->refs->collect(
			connector: [
				'item' => 'crm',
				'blob' => [
					'auth'      => ['credentialRef' => ['credentialName' => 'missing']],
					'endpoints' => [['credentialRef' => ['credentialName' => 'present']]],
				],
			],
			report: $report
		);

		$this->assertSame(['missing' => ['crm']], $report->toArray()['needsCredentials']);

	}//end testOnlyTheReferencesThatDoNotResolveAreReported()

	/**
	 * The lookup asks the credential broker's register and schema by name, outside RBAC and multitenancy.
	 *
	 * @return void
	 */
	public function testTheLookupAsksTheBrokerTableByNameUnscoped(): void {
		$this->objects->expects($this->once())
			->method('findAll')
			->with(
				[
					'filters' => [
						'register' => AppChannelApplier::CREDENTIAL_REGISTER,
						'schema'   => AppChannelApplier::CREDENTIAL_SCHEMA,
						'name'     => 'smtp',
					],
				],
				false,
				false
			)
			->willReturn([['id' => 9]]);

		$report = new ChannelApplyReport();
		$this->refs->collect(
			connector: ['item' => 'mail', 'blob' => ['credentialRef' => ['credentialName' => 'smtp']]],
			report: $report
		);

		$this->assertSame([], $report->toArray()['needsCredentials']);

	}//end testTheLookupAsksTheBrokerTableByNameUnscoped()

	/**
	 * A name referenced twice in one body is looked up once, and a blank or malformed reference is ignored.
	 *
	 * @return void
	 */
	public function testANameIsLookedUpOnceAndBlankReferencesAreIgnored(): void {
		$this->objects->expects($this->once())->method('findAll')->willReturn([]);

		$report = new ChannelApplyReport();
		$this->refs->collect(
			connector: [
				'item' => 'erp',
				'blob' => [
					'read'  => ['credentialRef' => ['credentialName' => 'erp-key']],
					'write' => ['credentialRef' => ['credentialName' => 'erp-key']],
					'blank' => ['credentialRef' => ['credentialName' => '']],
					'odd'   => ['credentialRef' => 'not-a-map'],
					'none'  => 'text',
				],
			],
			report: $report
		);

		$this->assertSame(['erp-key' => ['erp']], $report->toArray()['needsCredentials']);

	}//end testANameIsLookedUpOnceAndBlankReferencesAreIgnored()

	/**
	 * A lookup that fails is inconclusive: the credential is not reported missing, and the failure is logged.
	 *
	 * @return void
	 */
	public function testAFailingLookupDoesNotReportTheCredentialMissing(): void {
		$this->objects->method('findAll')->willThrowException(new RuntimeException('broker down'));
		$this->logger->expects($this->once())
			->method('debug')
			->with($this->stringContains('"vault" was inconclusive: broker down'));

		$report = new ChannelApplyReport();
		$this->refs->collect(
			connector: ['item' => 'crm', 'blob' => ['credentialRef' => ['credentialName' => 'vault']]],
			report: $report
		);

		$this->assertSame([], $report->toArray()['needsCredentials']);

	}//end testAFailingLookupDoesNotReportTheCredentialMissing()

	/**
	 * A body without references asks nothing.
	 *
	 * @return void
	 */
	public function testABodyWithoutReferencesAsksNothing(): void {
		$this->objects->expects($this->never())->method('findAll');

		$report = new ChannelApplyReport();
		$this->refs->collect(connector: ['item' => 'plain', 'blob' => ['url' => 'https://example.test']], report: $report);

		$this->assertSame([], $report->toArray()['needsCredentials']);

	}//end testABodyWithoutReferencesAsksNothing()
}//end class
