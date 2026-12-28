<?php

/**
 * Buildiq Promotion Failure Responder
 *
 * Maps what a failed version promotion threw to the HTTP answer the endpoint gives: the
 * spec-defined code and status for each rejection, a 409 for a locked version, and a logged 500
 * for anything unexpected.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\InsufficientPermissionException;
use OCA\Buildiq\Exception\InvalidStrategyException;
use OCA\Buildiq\Exception\NoPromoteTargetException;
use OCA\Buildiq\Exception\PromotionFailedException;
use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Exception\VersionLockedException;
use OCA\Buildiq\Exception\VersionPromotionException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Turns a promotion failure into its HTTP response.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
 */
final class PromotionFailureResponder {
	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Map a thrown exception to its HTTP response.
	 *
	 * Kept in one auditable surface, apart from the controller (spec REQ-OBVP-001..-009).
	 *
	 * @param Throwable $error The thrown exception
	 *
	 * @return JSONResponse Error envelope with the spec-defined code + status
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-67
	 */
	public function respond(Throwable $error): JSONResponse {
		$rejection = $this->rejectionResponse(error: $error);
		if ($rejection !== null) {
			return $rejection;
		}

		if ($error instanceof VersionLockedException) {
			return $this->buildLockedResponse(error: $error);
		}

		if ($error instanceof PromotionFailedException) {
			return $this->promotionFailedResponse(error: $error);
		}

		return $this->unexpectedFailureResponse(error: $error);
	}//end respond()

	/**
	 * The 500 answer for a promotion the strategy itself could not finish.
	 *
	 * @param PromotionFailedException $error The failure.
	 *
	 * @return JSONResponse
	 */
	private function promotionFailedResponse(PromotionFailedException $error): JSONResponse {
		$this->logger->error('Buildiq: promotion failed (500): ' . $error->getMessage(), ['exception' => $error]);
		return new JSONResponse(
			data: [
				'error' => $error->getErrorCode(),
				'strategy' => $error->getStrategy(),
				'message' => $error->getMessage(),
			],
			statusCode: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end promotionFailedResponse()

	/**
	 * The 500 answer for a failure nothing above recognises.
	 *
	 * @param Throwable $error The failure.
	 *
	 * @return JSONResponse
	 */
	private function unexpectedFailureResponse(Throwable $error): JSONResponse {
		$this->logger->error(
			'Buildiq: VersionPromotionController::promote unexpected failure: ' . $error->getMessage(),
			['exception' => $error]
		);
		return $this->errorResponse(
			code: 'internal_error',
			detail: $error->getMessage(),
			status: Http::STATUS_INTERNAL_SERVER_ERROR
		);
	}//end unexpectedFailureResponse()

	/**
	 * The response to a rejected promotion (no target, invalid strategy,
	 * missing role), or null for any other error.
	 *
	 * @param Throwable $error The caught error.
	 *
	 * @return JSONResponse|null
	 */
	private function rejectionResponse(Throwable $error): JSONResponse|null {
		if ($error instanceof VersionPromotionException) {
			return $this->promotionRejection(error: $error);
		}

		if ($error instanceof ReleaseTestsFailedException) {
			$this->logger->info('Buildiq: promote rejected (tests failed): ' . $error->getMessage());
			return new JSONResponse(
				data: ['error' => $error->getErrorCode(), 'detail' => $error->getMessage(), 'testRun' => $error->getRun()],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		if ($error instanceof ReleaseOverrideRefusedException) {
			$this->logger->info('Buildiq: promote rejected (override refused): ' . $error->getMessage());
			return $this->errorResponse(
				code: $error->getErrorCode(),
				detail: $error->getMessage(),
				status: $error->getStatus()
			);
		}

		return null;
	}//end rejectionResponse()

	/**
	 * Map a promotion rejection (no target, invalid strategy, missing role) to its
	 * response, or null for a promotion error this endpoint does not reject on.
	 *
	 * @param VersionPromotionException $error The caught promotion error.
	 *
	 * @return JSONResponse|null
	 */
	private function promotionRejection(VersionPromotionException $error): JSONResponse|null {
		$rejection = match (true) {
			$error instanceof NoPromoteTargetException => ['no target', Http::STATUS_UNPROCESSABLE_ENTITY],
			$error instanceof InvalidStrategyException => ['invalid strategy', Http::STATUS_BAD_REQUEST],
			$error instanceof InsufficientPermissionException => ['rbac', Http::STATUS_FORBIDDEN],
			default => null,
		};
		if ($rejection === null) {
			return null;
		}

		$this->logger->info('Buildiq: promote rejected (' . $rejection[0] . '): ' . $error->getMessage());
		return $this->errorResponse(code: $error->getErrorCode(), detail: $error->getMessage(), status: $rejection[1]);
	}//end promotionRejection()

	/**
	 * Build the 409 response for a VersionLockedException with optional lock context.
	 *
	 * @param VersionLockedException $error The contention exception
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 */
	private function buildLockedResponse(VersionLockedException $error): JSONResponse {
		$this->logger->info('Buildiq: promote rejected (locked): ' . $error->getMessage());
		$body = [
			'error' => $error->getErrorCode(),
			'detail' => $error->getMessage(),
		];

		if ($error->getLockedBy() !== null) {
			$body['lockedBy'] = $error->getLockedBy();
		}

		if ($error->getExpiresAt() !== null) {
			$body['expiresAt'] = $error->getExpiresAt();
		}

		return new JSONResponse(data: $body, statusCode: Http::STATUS_CONFLICT);
	}//end buildLockedResponse()

	/**
	 * Build a uniform error envelope.
	 *
	 * @param string $code Error code
	 * @param string|null $detail Optional detail message
	 * @param int $status HTTP status code
	 *
	 * @return JSONResponse
	 */
	private function errorResponse(string $code, ?string $detail = null, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end errorResponse()
}//end class
