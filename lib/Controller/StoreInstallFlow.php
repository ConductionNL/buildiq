<?php

/**
 * Buildiq StoreInstallFlow
 *
 * Publishes to the template store and installs one of its templates for the caller.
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
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Service\StoreClient;
use OCA\Buildiq\Service\TemplateInstall;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUser;

/**
 * Publish and install against the configured template catalogue.
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */
class StoreInstallFlow {
	/**
	 * Constructor.
	 *
	 * @param IRequest               $request        The current HTTP request.
	 * @param StoreClient            $store          OpenRegister's store client and the authorizer that decides who may publish.
	 * @param StoreSearchFlow        $search         The catalogue lookups.
	 * @param ApplicationsController $appsController Shared clone/install seam.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
		private readonly StoreClient $store,
		private readonly StoreSearchFlow $search,
		private readonly ApplicationsController $appsController,
	) {

	}//end __construct()

	/**
	 * Publish one store item through the engine.
	 *
	 * OpenRegister's canonical routes include `POST /api/store/publish`, and
	 * buildiq answers its own store routes here rather than through the
	 * engine's GenericStoreController, so this action must exist or the route
	 * fails at dispatch. The engine decides: buildiq's descriptor declares no
	 * publish fields or groups, so it answers `not_publishable`.
	 *
	 * @param IUser|null $user The signed-in user, null when nobody is.
	 *
	 * @return JSONResponse `{outcome, slug}`; 401 anonymous, 403 not admitted, 400 without an item.
	 *
	 * @spec openspec/specs/buildiq-store/spec.md#requirement-the-publish-route-answers
	 */
		public function publish(?IUser $user): JSONResponse {
		if ($user === null) {
			return $this->publishRefusal(outcome: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$descriptor = $this->search->descriptor();
		if ($this->store->actionAuthorizer === null
			|| $this->store->actionAuthorizer->canPublish(descriptor: $descriptor, user: $user) === false
		) {
			return $this->publishRefusal(outcome: 'forbidden', status: Http::STATUS_FORBIDDEN);
		}

		$item = $this->request->getParam('item');
		if (is_array($item) === false) {
			return $this->publishRefusal(outcome: GenericStoreService::OUTCOME_NOT_PUBLISHABLE, status: Http::STATUS_BAD_REQUEST);
		}

		return new JSONResponse(
			data: $this->store->storeService->publish(descriptor: $descriptor, payload: $item),
			statusCode: Http::STATUS_OK
		);
	}//end publish()

	/**
	 * A refused publish: the outcome, no slug, and the status that says why.
	 *
	 * @param string $outcome The refusal outcome.
	 * @param int $status The HTTP status.
	 *
	 * @return JSONResponse
	 */
	private function publishRefusal(string $outcome, int $status): JSONResponse {
		return new JSONResponse(data: ['outcome' => $outcome, 'slug' => ''], statusCode: $status);
	}//end publishRefusal()

	/**
	 * Resolve a remote template by slug and install it locally (clone).
	 *
	 * Login-required (in-body guard). The remote `{slug}` is validated and
	 * resolved by the inherited helper; this action owns only the local clone
	 * and its response.
	 *
	 * @param IUser|null $user         The signed-in user, who becomes the app owner; null when nobody is.
	 * @param string     $templateSlug The remote template slug to install.
	 *
	 * @return JSONResponse 201 with the new app; 400/401/404/5xx on failure.
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 *
	 * @no-admin-idor-exempt Addresses no buildiq-owned object: the slug identifies a
	 *   template in an EXTERNAL catalogue (the configured store registry / a GitHub
	 *   repo), so there is nothing of another tenant's to reach by guessing it. The
	 *   install path CREATES a new app owned by the calling user rather than reading
	 *   an existing one.
	 */
		public function install(?IUser $user, string $templateSlug): JSONResponse {
		if ($user === null) {
			return $this->search->storeError(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		if (preg_match(StoreSearchFlow::SLUG_PATTERN, $templateSlug) !== 1) {
			return $this->search->storeError(code: 'invalid_template_slug', status: Http::STATUS_BAD_REQUEST);
		}

		$newApp = $this->newAppParams();
		if ($newApp === null) {
			return $this->search->storeError(code: 'invalid_request', status: Http::STATUS_BAD_REQUEST, detail: 'name and kebab-case slug required');
		}

		$newApp['ownerUid'] = $user->getUID();
		return $this->cloneTemplate(templateSlug: $templateSlug, newApp: $newApp);
	}//end install()

	/**
	 * The new app's name and slug from the request, or null when the name is
	 * empty or the slug is not kebab-case.
	 *
	 * @return array{name: string, slug: string}|null
	 */
	private function newAppParams(): ?array {
		$name = (string)($this->request->getParam('name') ?? '');
		$newSlug = (string)($this->request->getParam('slug') ?? '');
		if ($name === '' || preg_match(StoreSearchFlow::SLUG_PATTERN, $newSlug) !== 1) {
			return null;
		}

		return ['name' => $name, 'slug' => $newSlug];
	}//end newAppParams()

	/**
	 * Clone a store template into a new app owned by the caller.
	 *
	 * Resolves the FULL payload (manifest + companionSchemas) the clone path
	 * needs, then reuses the exact local clone path (companion namespacing,
	 * manifest rewrite, per-app register, owner-tagged persist). The seam
	 * returns a {status, data} result; this action owns the JSONResponse.
	 *
	 * @param string                                              $templateSlug The validated template slug.
	 * @param array{name: string, slug: string, ownerUid: string} $newApp       The new app's name, slug and owner.
	 *
	 * @return JSONResponse
	 */
	private function cloneTemplate(string $templateSlug, array $newApp): JSONResponse {
		$template = $this->search->resolveForInstall(slug: $templateSlug);
		if ($template === null) {
			return $this->search->storeError(code: 'template_not_found', status: Http::STATUS_NOT_FOUND);
		}

		$result = $this->appsController->installFromTemplateArray(
			install: new TemplateInstall(template: $template, name: $newApp['name'], newSlug: $newApp['slug']),
			ownerUid: $newApp['ownerUid']
		);

		return new JSONResponse(data: $result['data'], statusCode: $result['status']);
	}//end cloneTemplate()
}//end class
