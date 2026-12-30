<?php

/**
 * Buildiq DeltaRequestReader
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\AppOverride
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

namespace OCA\Buildiq\Service\AppOverride;

use OCA\Buildiq\Kernel\Contracts\AppOverrideServiceInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Reads the manifest delta and its base reference from an app override write
 * request, and answers 422 when the delta is not a keyed object, breaks the
 * delta shape, or would leave the app without pages or menu.
 *
 * @spec openspec/specs/app-override-persistence/spec.md
 */
class DeltaRequestReader {

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The request being handled.
	 * @param AppOverrideServiceInterface $overrides Validates a delta's shape and effect.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
		private readonly AppOverrideServiceInterface $overrides,
	) {
	}//end __construct()
	/**
	 * Run the delta-shape + non-blank guards (design D4).
	 *
	 * Returns null when the delta passes both guards, or a 422 JSONResponse
	 * (malformed shape or app-blanking) when it does not.
	 *
	 * @param array<string, mixed> $delta The candidate delta body.
	 *
	 * @return JSONResponse|null Null on pass; 422 JSONResponse on rejection.
	 *
	 * @spec openspec/specs/app-override-persistence/spec.md
	 */
	private function validateDelta(array $delta): ?JSONResponse {
		$violations = $this->overrides->validateDeltaShape(delta: $delta);
		if ($violations !== []) {
			return new JSONResponse(
				data: ['error' => 'invalid_delta', 'violations' => $violations],
				statusCode: Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		// An empty delta is the valid "no customization yet" state — it leaves
		// the fleet app's bundled manifest untouched (the merge is a no-op) and
		// is how the wizard creates a fresh hybrid app shell. Only a non-empty
		// delta can app-blank, so skip the blank guard for an empty delta.
		if ($delta === []) {
			return null;
		}

		if ($this->overrides->wouldBlankApp(delta: $delta) === true) {
			return $this->error(
				code: 'app_blanking_delta',
				status: Http::STATUS_UNPROCESSABLE_ENTITY,
				detail: 'delta resolves to a manifest with no renderable pages or menu'
			);
		}

		return null;
	}//end validateDelta()
	/**
	 * Read the optional `baseRef` provenance note from the request, JSON-encoded.
	 *
	 * Returns a JSON string (whether the client sent a JSON string or a decoded
	 * object), or null when absent. The value is non-load-bearing (design D5).
	 *
	 * @return string|null The JSON-encoded baseRef, or null when absent.
	 */
	public function readBaseRef(): ?string {
		$raw = $this->request->getParam('baseRef');
		if (is_string($raw) === true && $raw !== '') {
			return $raw;
		}

		if (is_array($raw) === true) {
			$encoded = json_encode($raw);
			if (is_string($encoded) === true) {
				return $encoded;
			}
		}

		return null;
	}//end readBaseRef()
	/**
	 * Read and validate the PUT body as a keyed delta object.
	 *
	 * Returns the delta array, or null when the body is not a plain object
	 * (e.g. a JSON list, a scalar, or `null`). The framework merges JSON body
	 * params into the request param bag; the `appId` route param is excluded so
	 * it does not leak into the delta.
	 *
	 * @return array<string, mixed>|null The delta object, or null when the body is not a keyed delta.
	 */
	private function readDeltaBody(): ?array {
		$params = $this->request->getParams();

		// Strip routing / framework keys so they do not pollute the delta.
		unset($params['appId'], $params['baseRef'], $params['_route']);

		// A keyed delta is an associative object (or empty). A list-shaped body
		// (a whole-manifest POST mistake) is rejected.
		if ($params !== [] && array_is_list($params) === true) {
			return null;
		}

		return $params;
	}//end readDeltaBody()
	/**
	 * Read the PUT body and run the delta guards on it.
	 *
	 * @return array<string, mixed>|JSONResponse The delta, or the 422 rejection.
	 */
	public function readValidDelta(): array|JSONResponse {
		$delta = $this->readDeltaBody();
		if ($delta === null) {
			return $this->error(
				code: 'invalid_delta',
				status: Http::STATUS_UNPROCESSABLE_ENTITY,
				detail: 'request body must be a keyed delta object'
			);
		}

		return ($this->validateDelta(delta: $delta) ?? $delta);
	}//end readValidDelta()

	/**
	 * An error answer in the controller's shape.
	 *
	 * @param string $code The error code.
	 * @param int $status The HTTP status.
	 * @param string|null $detail An optional detail.
	 *
	 * @return JSONResponse
	 */
	private static function error(string $code, int $status, ?string $detail = null): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end error()
}//end class
