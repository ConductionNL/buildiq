<?php

/**
 * ErrorEnvelope: the uniform `{error, detail?}` JSON error answer.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Support
 * @package  OCA\Buildiq\Support
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Support;

use OCP\AppFramework\Http\JSONResponse;

/**
 * An error code, its HTTP status and an optional detail, answered as JSON.
 *
 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
 */
final class ErrorEnvelope {
	/**
	 * Constructor.
	 *
	 * @param string      $code   Error code.
	 * @param int         $status HTTP status.
	 * @param string|null $detail Optional detail, left out of the body when null.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function __construct(
		public readonly string $code,
		public readonly int $status,
		public readonly ?string $detail = null,
	) {
	}//end __construct()

	/**
	 * The envelope as a JSON response.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-008
	 */
	public function toResponse(): JSONResponse {
		$body = ['error' => $this->code];
		if ($this->detail !== null) {
			$body['detail'] = $this->detail;
		}

		return new JSONResponse(data: $body, statusCode: $this->status);
	}//end toResponse()
}//end class
