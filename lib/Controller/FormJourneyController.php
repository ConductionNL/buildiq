<?php

/**
 * Buildiq FormJourneyController
 *
 * POST /api/registration-forms/{id}/journey: author, or author again, the
 * one-step journey of a registration form, so a portal form binding can name
 * it as its `journeyRef` and OpenRegister's journey run service can save and
 * resume a filer's answers (form-journey-for-a-bound-form).
 *
 * A journey writes into whatever register its destination names, so only an
 * administrator may author one, as in the Journey Designer.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\Contracts\FormJourneyAuthorInterface;
use OCA\Buildiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OutOfBoundsException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Authors a registration form's journey for an administrator, and only for one.
 *
 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
 */
class FormJourneyController extends Controller {

	/**
	 * Constructor.
	 *
	 * @param IRequest                   $request The request.
	 * @param FormJourneyAuthorInterface $author  Authors and stores the journey.
	 * @param AdminAuthoringGuard        $guard   Lets only an administrator through.
	 * @param LoggerInterface            $logger  Logs a failure that is not a refusal.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 */
	public function __construct(
		IRequest $request,
		private readonly FormJourneyAuthorInterface $author,
		private readonly AdminAuthoringGuard $guard,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: 'buildiq', request: $request);
	}//end __construct()

	/**
	 * Author the form's journey, optionally for a destination of the caller's own.
	 *
	 * The body may carry `destination: {register, schema, fields: {field: property}, fixed: {property: value}}`.
	 *
	 * @param string $id The registration form's uuid.
	 *
	 * @return JSONResponse `{journeyRef, journey}`; 400 for a destination that is not an object, 401 or 403 for a caller
	 *                      who may not author journeys, 404 for an unknown form, 422 with the findings.
	 *
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-a-registration-form-can-be-authored-as-a-runnable-journey-req-bqfj-001
	 * @spec openspec/changes/archive/2026-11-29-form-journey-for-a-bound-form/specs/journey-designer/spec.md#requirement-authoring-a-forms-journey-again-updates-the-same-journey-req-bqfj-002
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function author(string $id): JSONResponse {
		$refusal = $this->guard->refuseNonAdmin(forbiddenDetail: JourneyDesignerController::FORBIDDEN_DETAIL);
		if ($refusal !== null) {
			return $refusal;
		}

		$destination = $this->requestedDestination();
		if ($destination === null) {
			return new JSONResponse(
				['error' => 'invalid_destination', 'message' => 'The destination has to be an object with a register and a schema.'],
				Http::STATUS_BAD_REQUEST
			);
		}

		try {
			$result = $this->author->author(formId: $id, destination: $destination);
		} catch (OutOfBoundsException) {
			return new JSONResponse(
				['error' => 'form_not_found', 'message' => 'There is no registration form with this id.'],
				Http::STATUS_NOT_FOUND
			);
		} catch (Throwable $e) {
			return (new UnexpectedFailureAnswer(logger: $this->logger))->answer(what: 'authoring a form journey', e: $e);
		}

		return $this->answerFor(result: $result);
	}//end author()

	/**
	 * The destination the request names, [] when none, null when it is not an object.
	 *
	 * @return array<mixed>|null The destination, or null when malformed.
	 */
	private function requestedDestination(): ?array {
		$destination = $this->request->getParam('destination');
		if ($destination === null || $destination === '') {
			return [];
		}

		if (is_array($destination) === false) {
			return null;
		}

		return $destination;
	}//end requestedDestination()

	/**
	 * Answer an authored journey, or refuse it with its findings.
	 *
	 * @param array<string,mixed> $result The authoring result.
	 *
	 * @return JSONResponse The journey (200) or the findings (422).
	 */
	private function answerFor(array $result): JSONResponse {
		if ($result['findings'] !== []) {
			return new JSONResponse(
				['error' => 'journey_refused', 'message' => 'The form does not fit the destination its journey writes to.', 'findings' => $result['findings']],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		return new JSONResponse(['journeyRef' => $result['journeyRef'], 'journey' => $result['journey']], Http::STATUS_OK);
	}//end answerFor()
}//end class
