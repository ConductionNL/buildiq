<?php

/**
 * Promotion Error Responder Test
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\PromotionErrorResponder;
use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Exception\InvalidStrategyException;
use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCP\AppFramework\Http;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The status and envelope each failed promotion is answered with.
 */
class PromotionErrorResponderTest extends TestCase {

	/**
	 * The responder under test, over a logger that records nothing.
	 *
	 * @return PromotionErrorResponder
	 */
	private function responder(): PromotionErrorResponder {
		return new PromotionErrorResponder(logger: $this->createMock(LoggerInterface::class));

	}//end responder()

	/**
	 * A rejected promotion answers with the status its kind carries.
	 *
	 * @return void
	 */
	public function testRejectionsKeepTheirStatusAndCode(): void {
		$cases = [
			[new NoPromoteTargetException(), Http::STATUS_UNPROCESSABLE_ENTITY, 'no_promote_target'],
			[new InvalidStrategyException(), Http::STATUS_BAD_REQUEST, 'invalid_strategy'],
			[new InsufficientPermissionException(), Http::STATUS_FORBIDDEN, 'insufficient_permission'],
		];

		foreach ($cases as [$error, $status, $code]) {
			$response = $this->responder()->mapExceptionToResponse(error: $error);

			$this->assertSame($status, $response->getStatus());
			$this->assertSame($code, $response->getData()['error']);
			$this->assertSame($error->getMessage(), $response->getData()['detail']);
		}

	}//end testRejectionsKeepTheirStatusAndCode()

	/**
	 * A failed test run answers 422 with the run attached.
	 *
	 * @return void
	 */
	public function testAFailedTestRunCarriesTheRun(): void {
		$error    = new ReleaseTestsFailedException(['passed' => 1, 'failed' => 2]);
		$response = $this->responder()->mapExceptionToResponse(error: $error);

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['passed' => 1, 'failed' => 2], $response->getData()['testRun']);

	}//end testAFailedTestRunCarriesTheRun()

	/**
	 * A refused override answers with the status of its refusal.
	 *
	 * @return void
	 */
	public function testARefusedOverrideAnswersWithItsOwnStatus(): void {
		$error    = new ReleaseOverrideRefusedException(errorCode: ReleaseOverrideRefusedException::NOT_OWNER, message: 'Only an owner may do this.');
		$response = $this->responder()->mapExceptionToResponse(error: $error);

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['error' => ReleaseOverrideRefusedException::NOT_OWNER, 'detail' => 'Only an owner may do this.'], $response->getData());

	}//end testARefusedOverrideAnswersWithItsOwnStatus()

	/**
	 * A locked version answers 409 and names who holds it only when known.
	 *
	 * @return void
	 */
	public function testALockedVersionNamesTheLockOnlyWhenKnown(): void {
		$bare   = $this->responder()->mapExceptionToResponse(error: new VersionLockedException());
		$locked = $this->responder()->mapExceptionToResponse(error: new VersionLockedException(lockedBy: 'alice', expiresAt: '2026-12-28T10:00:00Z'));

		$this->assertSame(Http::STATUS_CONFLICT, $bare->getStatus());
		$this->assertArrayNotHasKey('lockedBy', $bare->getData());
		$this->assertArrayNotHasKey('expiresAt', $bare->getData());
		$this->assertSame('alice', $locked->getData()['lockedBy']);
		$this->assertSame('2026-12-28T10:00:00Z', $locked->getData()['expiresAt']);

	}//end testALockedVersionNamesTheLockOnlyWhenKnown()

	/**
	 * A promotion the strategy could not finish answers 500 with the strategy.
	 *
	 * @return void
	 */
	public function testAFailedPromotionNamesItsStrategy(): void {
		$response = $this->responder()->mapExceptionToResponse(error: new PromotionFailedException(strategy: 'empty-start'));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame('empty-start', $response->getData()['strategy']);
		$this->assertSame('promotion_failed', $response->getData()['error']);

	}//end testAFailedPromotionNamesItsStrategy()

	/**
	 * Anything else is an internal error carrying its message.
	 *
	 * @return void
	 */
	public function testAnUnknownFailureIsAnInternalError(): void {
		$response = $this->responder()->mapExceptionToResponse(error: new RuntimeException('boom'));

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		$this->assertSame(['error' => 'internal_error', 'detail' => 'boom'], $response->getData());

	}//end testAnUnknownFailureIsAnInternalError()

	/**
	 * The error envelope leaves out an absent detail.
	 *
	 * @return void
	 */
	public function testTheEnvelopeOmitsAnAbsentDetail(): void {
		$response = $this->responder()->errorResponse(code: 'not_found');

		$this->assertSame(['error' => 'not_found'], $response->getData());
		$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());

	}//end testTheEnvelopeOmitsAnAbsentDetail()

	/**
	 * The fixed answers: signed out, not found, owner required, promoted.
	 *
	 * @return void
	 */
	public function testTheFixedAnswers(): void {
		$responder = $this->responder();

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $responder->unauthenticated()->getStatus());
		$this->assertSame(['error' => 'not_found', 'detail' => 'gone'], $responder->notFound(detail: 'gone')->getData());
		$this->assertSame(Http::STATUS_NOT_FOUND, $responder->notFound(detail: 'gone')->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $responder->ownerRequired()->getStatus());
		$this->assertSame('buildiq.rbac.owner_required', $responder->ownerRequired()->getData()['error']);
		$this->assertSame(['id' => 'v2'], $responder->promoted(version: ['id' => 'v2'])->getData());
		$this->assertSame(Http::STATUS_OK, $responder->promoted(version: [])->getStatus());

	}//end testTheFixedAnswers()
}//end class
