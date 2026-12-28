<?php

/**
 * Promotion Error Responder
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * Maps what a failed promotion threw to the HTTP answer the endpoint gives:
 * the status, the error envelope and the log line for each failure.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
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

namespace OCA\Buildiq\Controller;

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
 * The answers to a promotion that did not go through.
 *
 * @spec openspec/specs/version-promotion/spec.md
 */
class PromotionErrorResponder {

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
	 * Split out from {@see promote()} to keep the controller method below
	 * PHPMD's cyclomatic-complexity threshold and to keep the response
	 * mapping in one auditable surface (spec REQ-OBVP-001..-009).
	 *
	 * @param Throwable $error The thrown exception
	 *
	 * @return JSONResponse Error envelope with the spec-defined code + status
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-64
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-67
	 */
	public function mapExceptionToResponse(Throwable $error): JSONResponse {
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
	}//end mapExceptionToResponse()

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
	 * The 401 for a request nobody is signed in to.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function unauthenticated(): JSONResponse {
		return $this->errorResponse(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);

	}//end unauthenticated()

	/**
	 * The 404 envelope of a promotion whose app or version cannot be found.
	 *
	 * @param string $detail What was not found.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function notFound(string $detail): JSONResponse {
		return $this->errorResponse(code: 'not_found', detail: $detail, status: Http::STATUS_NOT_FOUND);

	}//end notFound()

	/**
	 * The 403 for a non-owner promoting onto production.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function ownerRequired(): JSONResponse {
		return $this->errorResponse(
			code: 'buildiq.rbac.owner_required',
			detail: 'Only an owner of the app releases a version to production.',
			status: Http::STATUS_FORBIDDEN
		);

	}//end ownerRequired()

	/**
	 * The 200 answer carrying the promoted version.
	 *
	 * @param array<string, mixed> $version The updated target.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function promoted(array $version): JSONResponse {
		return new JSONResponse(data: $version, statusCode: Http::STATUS_OK);

	}//end promoted()

	/**
	 * Build a uniform error envelope.
	 *
	 * @param string $code Error code
	 * @param string|null $detail Optional detail message
	 * @param int $status HTTP status code
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/version-promotion/spec.md
	 */
	public function errorResponse(string $code, ?string $detail = null, int $status = Http::STATUS_BAD_REQUEST): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end errorResponse()
}//end class
