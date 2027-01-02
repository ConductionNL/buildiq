<?php

/**
 * Tests for PromotionFailureRecorder: the on-failure flow of a promotion.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Promotion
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

namespace OCA\Buildiq\Tests\Unit\Service\Promotion;

use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Service\Promotion\PromotionFailureRecorder;
use OCA\Buildiq\Service\Promotion\VersionRecordStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * A failed promotion is logged, the target is archived and the failure is raised.
 */
#[CoversClass(PromotionFailureRecorder::class)]
final class PromotionFailureRecorderTest extends TestCase {
	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * The store double.
	 *
	 * @var VersionRecordStore&MockObject
	 */
	private VersionRecordStore $store;

	/**
	 * The recorder under test.
	 *
	 * @var PromotionFailureRecorder
	 */
	private PromotionFailureRecorder $recorder;

	/**
	 * Build the recorder over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->store = $this->createMock(VersionRecordStore::class);
		$this->recorder = new PromotionFailureRecorder(logger: $this->logger, store: $this->store);
	}//end setUp()

	/**
	 * The target is saved as archived with the failure time, and the failure is raised.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-on-failure-target-flips-to-archived-and-endpoint-returns-500
	 */
	public function testFailArchivesTheTargetAndRaisesThePromotionFailure(): void {
		$cause = new RuntimeException('schema import broke');
		$this->store->method('loadVersion')->with('u-1')->willReturn(['status' => 'published', '_self' => 'not-an-array']);
		$this->store->expects(self::once())->method('saveVersion')->with(
			self::callback(static fn (array $saved): bool => $saved['status'] === 'archived' && is_string($saved['_self']['promotionFailedAt'] ?? null)),
			'u-1'
		)->willReturn([]);
		$this->logger->expects(self::once())->method('error');

		try {
			$this->recorder->fail(targetUuid: 'u-1', strategy: 'empty-start', error: $cause);
			self::fail('The failure must be raised.');
		} catch (PromotionFailedException $raised) {
			self::assertSame($cause, $raised->getPrevious());
			self::assertStringContainsString('schema import broke', $raised->getMessage());
		}
	}//end testFailArchivesTheTargetAndRaisesThePromotionFailure()

	/**
	 * A failure that cannot be persisted is logged, and the original failure still reaches the caller.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-on-failure-target-flips-to-archived-and-endpoint-returns-500
	 */
	public function testFailStillRaisesWhenTheArchiveCannotBeSaved(): void {
		$this->store->method('loadVersion')->willThrowException(new RuntimeException('store is down'));
		$this->logger->expects(self::exactly(2))->method('error');

		$this->expectException(PromotionFailedException::class);
		$this->expectExceptionMessage('original failure');
		$this->recorder->fail(targetUuid: 'u-1', strategy: 'start-with-source-data', error: new RuntimeException('original failure'));
	}//end testFailStillRaisesWhenTheArchiveCannotBeSaved()

	/**
	 * A failure already raised as a promotion failure passes through without a second archive.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/version-promotion/spec.md#requirement-on-failure-target-flips-to-archived-and-endpoint-returns-500
	 */
	public function testAPromotionFailureAlreadyRaisedPassesThrough(): void {
		$raised = new PromotionFailedException(strategy: 'empty-start', message: 'already recorded');
		$this->store->expects(self::never())->method('saveVersion');
		$this->logger->expects(self::never())->method('error');

		try {
			$this->recorder->fail(targetUuid: 'u-1', strategy: 'empty-start', error: $raised);
			self::fail('The failure must be raised.');
		} catch (PromotionFailedException $caught) {
			self::assertSame($raised, $caught);
		}
	}//end testAPromotionFailureAlreadyRaisedPassesThrough()
}//end class
