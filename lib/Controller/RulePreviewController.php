<?php

/**
 * Buildiq RulePreviewController
 *
 * POST /api/rules/preview: the decision-table editor's live preview. It
 * evaluates the table the analyst is editing, before it is saved, against a
 * sample payload, and returns which rule matched plus the overlap and
 * unreachable-rule findings (spec business-rules-engine REQ-BRE-012).
 *
 * Nothing is read from or written to OpenRegister: the table travels in the
 * request body, so there is no object to authorise against, no execution log
 * entry and no action run. Any signed-in user may call it (`#[NoAdminRequired]`,
 * ADR-005); the body is size-capped and the call is rate limited like evaluate.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\Buildiq\Service\CallerContext;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller serving the decision-table preview.
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */
class RulePreviewController extends Controller {

	/**
	 * Maximum size of the table plus payload, JSON-encoded, in bytes.
	 */
	private const MAX_BODY_BYTES = 65536;

	/**
	 * Constructor.
	 *
	 * @param IRequest                   $request    The current HTTP request.
	 * @param LoggerInterface            $logger     PSR logger.
	 * @param RuleEngineServiceInterface $ruleEngine The rule-evaluation orchestrator.
	 * @param CallerContext              $caller     The caller's session.
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly RuleEngineServiceInterface $ruleEngine,
		private readonly CallerContext $caller,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);

	}//end __construct()

	/**
	 * Evaluate the editor's unsaved decision table against a sample payload.
	 *
	 * @return JSONResponse 200 with {outcome, issues}, 401 when signed out, 413 when too large, 422 on bad input.
	 *
	 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
	 *
	 * @no-admin-idor-exempt No stored object is read or written: the table and the
	 *   payload both come from the request body, and the answer is computed from
	 *   them alone, so there is no other user's or organisation's object to reach.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	public function preview(): JSONResponse {
		if ($this->caller->userSession->getUser() === null) {
			return $this->error(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$params = $this->request->getParams();
		$refusal = $this->inputRefusal(table: ($params['table'] ?? null), payload: ($params['payload'] ?? []));
		if ($refusal !== null) {
			return $refusal;
		}

		return $this->evaluated(table: (array)$params['table'], payload: (array)($params['payload'] ?? []));

	}//end preview()

	/**
	 * Refuse a table without a rules list, a payload that is not an object, or
	 * a table plus payload over the size cap.
	 *
	 * @param mixed $table   The request's `table` parameter.
	 * @param mixed $payload The request's `payload` parameter.
	 *
	 * @return JSONResponse|null The 422/413 refusal, or null when the input is acceptable.
	 */
	private function inputRefusal(mixed $table, mixed $payload): ?JSONResponse {
		if (self::wellFormed(table: $table, payload: $payload) === false) {
			return $this->error(code: 'invalid_input', status: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

		$encoded = json_encode(['table' => $table, 'payload' => $payload]);
		if ($encoded === false || strlen($encoded) > self::MAX_BODY_BYTES) {
			return $this->error(code: 'payload_too_large', status: Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
		}

		return null;

	}//end inputRefusal()

	/**
	 * Whether the table carries a rules list and the payload is an object.
	 *
	 * @param mixed $table   The request's `table` parameter.
	 * @param mixed $payload The request's `payload` parameter.
	 *
	 * @return bool
	 */
	private static function wellFormed(mixed $table, mixed $payload): bool {
		return is_array($table) === true && is_array(($table['rules'] ?? null)) === true && is_array($payload) === true;

	}//end wellFormed()

	/**
	 * Run the engine's preview; a failure answers a bare 422.
	 *
	 * @param array<string,mixed> $table   The unsaved decision table.
	 * @param array<string,mixed> $payload The sample inputs.
	 *
	 * @return JSONResponse
	 */
	private function evaluated(array $table, array $payload): JSONResponse {
		try {
			return new JSONResponse(data: $this->ruleEngine->previewTable(table: $table, payload: $payload));
		} catch (Throwable $e) {
			$this->logger->warning('[RulePreviewController] Preview of an unsaved decision table failed: '.$e->getMessage());
			return $this->error(code: 'evaluation_failed', status: Http::STATUS_UNPROCESSABLE_ENTITY);
		}

	}//end evaluated()

	/**
	 * A uniform error envelope, with no detail that could leak internals.
	 *
	 * @param string $code   The machine-readable error code.
	 * @param int    $status The HTTP status.
	 *
	 * @return JSONResponse
	 */
	private function error(string $code, int $status): JSONResponse {
		return new JSONResponse(data: ['error' => $code], statusCode: $status);

	}//end error()
}//end class
