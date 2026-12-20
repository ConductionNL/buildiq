<?php

/**
 * Buildiq RegistrationFormController
 *
 * The authoring surface for the registration forms a case type carries. Two
 * routes:
 *   - GET /api/registration-forms?register=&schema= — the stored forms.
 *   - PUT /api/registration-forms — validate and store one form.
 *
 * ADMIN, NOT "BUILDIQ IS ENABLED FOR YOU"
 * ---------------------------------------
 * A registration form is what a citizen fills in, and a preset on it can carry
 * a value the citizen never sees. That is an administrative act, so the gate is
 * NC's admin middleware plus an `isAdmin()` check in the body, and a signed-in
 * non-admin is the principal the tests probe with.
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
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use InvalidArgumentException;
use OCA\Buildiq\Exception\FormDestinationRefusedException;
use OCA\Buildiq\Kernel\Contracts\RegistrationFormAuthoringServiceInterface;
use OCA\Buildiq\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * HTTP surface for authoring registration forms.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
 */
class RegistrationFormController extends Controller {
	/**
	 * The sentence a signed-in non-admin is refused with.
	 */
	private const FORBIDDEN_DETAIL = 'A registration form is what a citizen fills in, so authoring one takes an administrator.';

	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current request.
	 * @param RegistrationFormAuthoringServiceInterface $authoring The save path.
	 * @param IUserSession $userSession The calling user.
	 * @param IGroupManager $groupManager Resolves admin membership.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @return void
	 */
	public function __construct(
		IRequest $request,
		private readonly RegistrationFormAuthoringServiceInterface $authoring,
		private readonly IUserSession $userSession,
		private readonly IGroupManager $groupManager,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(appName: 'buildiq', request: $request);
	}//end __construct()

	/**
	 * The admin gate for this controller.
	 *
	 * @return AdminAuthoringGuard The guard.
	 */
	private function guard(): AdminAuthoringGuard {
		return new AdminAuthoringGuard(userSession: $this->userSession, groupManager: $this->groupManager);
	}//end guard()

	/**
	 * The answer to a failure that is not a refusal.
	 *
	 * @return UnexpectedFailureAnswer The failure answer.
	 */
	private function failure(): UnexpectedFailureAnswer {
		return new UnexpectedFailureAnswer(logger: $this->logger);
	}//end failure()

	/**
	 * The stored forms for one schema.
	 *
	 * @return JSONResponse 200 with `{items, total}`; 400 without a register and schema.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004)
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function index(): JSONResponse {
		$scope = $this->guard()->adminScope(request: $this->request, forbiddenDetail: self::FORBIDDEN_DETAIL);
		if ($scope instanceof JSONResponse) {
			return $scope;
		}

		try {
			$items = $this->authoring->listFor($scope->register, $scope->schema);
		} catch (Throwable $e) {
			return $this->failure()->answer(what: 'listing registration forms', e: $e);
		}

		return new JSONResponse(['items' => $items, 'total' => count($items)], Http::STATUS_OK);
	}//end index()

	/**
	 * What the consuming schema declares: its property names and the channels
	 * it accepts, so the builder offers pickers instead of free text.
	 *
	 * @return JSONResponse 200 with `{properties, channels, note}`; 400 without a register and schema.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-007)
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function target(): JSONResponse {
		$scope = $this->guard()->adminScope(request: $this->request, forbiddenDetail: self::FORBIDDEN_DETAIL);
		if ($scope instanceof JSONResponse) {
			return $scope;
		}

		return $this->targetOf(register: $scope->register, schema: $scope->schema);
	}//end target()

	/**
	 * The target schema of one register and schema, or the failure answer.
	 *
	 * @param string $register The register the admin works on.
	 * @param string $schema   The schema the admin works on.
	 *
	 * @return JSONResponse
	 */
	private function targetOf(string $register, string $schema): JSONResponse {
		try {
			$target = $this->authoring->targetFor(
				$register,
				$schema,
				(string)$this->request->getParam('channelProperty', '')
			);
		} catch (Throwable $e) {
			return $this->failure()->answer(what: 'reading the target schema', e: $e);
		}

		return new JSONResponse($target, Http::STATUS_OK);
	}//end targetOf()

	/**
	 * Store one form.
	 *
	 * @return JSONResponse 200 with `{form, warnings, findings}` (a draft keeps its findings);
	 *   422 when a rule refuses it, with `findings` when the destination refuses a form that is not a draft.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-004, REQ-OBRF-005)
	 */
	#[AuthorizedAdminSetting(AdminSettings::class)]
	public function save(): JSONResponse {
		$refusal = $this->guard()->refuseNonAdmin(forbiddenDetail: self::FORBIDDEN_DETAIL);
		if ($refusal !== null) {
			return $refusal;
		}

		$form = $this->body();
		if ($form === null) {
			return $this->error(code: 'invalid_form', status: Http::STATUS_UNPROCESSABLE_ENTITY, detail: 'The body has to be one form object.');
		}

		return $this->saved(form: $form);
	}//end save()

	/**
	 * Save the form and answer the result, or the refusal: every destination
	 * finding, a rule's refusal, or a generic failure.
	 *
	 * @param array<string, mixed> $form The form object from the request body.
	 *
	 * @return JSONResponse
	 */
	private function saved(array $form): JSONResponse {
		try {
			$result = $this->authoring->save($form);
		} catch (FormDestinationRefusedException $e) {
			// Every finding goes back, so the designer marks each on its field.
			return new JSONResponse(
				['error' => 'destination_findings', 'message' => $e->getMessage(), 'findings' => $e->getFindings()],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		} catch (InvalidArgumentException $e) {
			return $this->error(code: 'refused', status: Http::STATUS_UNPROCESSABLE_ENTITY, detail: $e->getMessage());
		} catch (Throwable $e) {
			return $this->failure()->answer(what: 'saving a registration form', e: $e);
		}

		return new JSONResponse($result, Http::STATUS_OK);
	}//end saved()


	/**
	 * The request body as one form object.
	 *
	 * @return array<string, mixed>|null The form, or null when the body is not one object.
	 */
	private function body(): ?array {
		$params = $this->request->getParams();
		unset($params['_route']);

		if ($params === [] || array_is_list($params) === true) {
			return null;
		}

		return $params;
	}//end body()

	/**
	 * One refusal.
	 *
	 * @param string $code The machine-readable code.
	 * @param int $status The HTTP status.
	 * @param string $detail What went wrong, in a sentence.
	 *
	 * @return JSONResponse The refusal.
	 */
	private function error(string $code, int $status, string $detail): JSONResponse {
		return new JSONResponse(['error' => $code, 'message' => $detail], $status);
	}//end error()
}//end class
