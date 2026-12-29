<?php

/**
 * Tests for PromotionFailureResponder: a failed promotion becomes its HTTP answer.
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

use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Service\PromotionFailureResponder;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Pins the status and body each kind of promotion failure is answered with.
 */
#[CoversClass(\OCA\Buildiq\Service\PromotionFailureResponder::class)]
#[UsesClass(\OCA\Buildiq\Exception\VersionPromotionException::class)]
#[UsesClass(\OCA\Buildiq\Exception\VersionLockedException::class)]
#[UsesClass(\OCA\Buildiq\Exception\PromotionFailedException::class)]
#[UsesClass(\OCA\Buildiq\Exception\ReleaseTestsFailedException::class)]
#[UsesClass(\OCA\Buildiq\Exception\NoPromoteTargetException::class)]
class PromotionFailureResponderTest extends TestCase {

	/**
	 * A version with no promote target is a 422 carrying the exception's code.
	 *
	 * @return void
	 */
	public function testNoPromoteTargetIsUnprocessable(): void {
		$response = (new PromotionFailureResponder(logger: new NullLogger()))->respond(error: new NoPromoteTargetException());

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertArrayHasKey('error', $response->getData());
	}//end testNoPromoteTargetIsUnprocessable()

	/**
	 * A locked version is a 409 that names the lock holder and expiry when known.
	 *
	 * @return void
	 */
	public function testLockedVersionIsAConflictWithLockContext(): void {
		$error = new VersionLockedException(lockedBy: 'alice', expiresAt: '2026-12-28T10:00:00Z');
		$response = (new PromotionFailureResponder(logger: new NullLogger()))->respond(error: $error);

		$this->assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		$this->assertSame('alice', $response->getData()['lockedBy']);
		$this->assertSame('2026-12-28T10:00:00Z', $response->getData()['expiresAt']);
	}//end testLockedVersionIsAConflictWithLockContext()

	/**
	 * A failed test run is a 422 that carries the run.
	 *
	 * @return void
	 */
	public function testFailedTestRunCarriesTheRun(): void {
		$response = (new PromotionFailureResponder(logger: new NullLogger()))->respond(error: new ReleaseTestsFailedException(run: ['failed' => 2]));

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['failed' => 2], $response->getData()['testRun']);
	}//end testFailedTestRunCarriesTheRun()

	/**
	 * A strategy that could not finish is a 500 that names the strategy.
	 *
	 * @return void
	 */
	public function testPromotionFailureNamesTheStrategy(): void {
		$response = (new PromotionFailureResponder(logger: new NullLogger()))->respond(error: new PromotionFailedException(strategy: 'merge'));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('merge', $response->getData()['strategy']);
	}//end testPromotionFailureNamesTheStrategy()

	/**
	 * Anything else is a logged 500 with the message as detail.
	 *
	 * @return void
	 */
	public function testUnexpectedFailureIsAnInternalError(): void {
		$response = (new PromotionFailureResponder(logger: new NullLogger()))->respond(error: new RuntimeException('boom'));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'internal_error', 'detail' => 'boom'], $response->getData());
	}//end testUnexpectedFailureIsAnInternalError()
}//end class
