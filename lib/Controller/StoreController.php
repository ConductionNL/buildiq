<?php

/**
 * Buildiq StoreController
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * HTTP surface for the remote template "store" (buildiq-remote-template-
 * store):
 *   - GET  /api/store/templates            — search remote templates (cards).
 *   - POST /api/store/templates/{templateSlug}/install — resolve the remote template by
 *            slug and install it LOCALLY by cloning through the shared
 *            ApplicationsController::installFromTemplateArray seam (so an
 *            installed store app is a normal local Application + per-app
 *            register, identical to a local template clone).
 *
 * ADR-080: DISCOVERY (configure / search / resolve) is OpenRegister's. This
 * controller INJECTS AppHost's GenericStoreService — which owns the
 * SSRF-guarded, redirect-refusing, token-private fetch that used to live in
 * this app's own RemoteTemplateStoreService. That service is deleted; its
 * behaviour and its SSRF negative controls moved to OpenRegister's
 * GenericStoreServiceTest. The old implementation reached OpenRegister's SSRF
 * guard through a dynamic class-string with a weaker local fallback — in the
 * engine the guard is simply always there.
 *
 * Composition, NOT inheritance, and deliberately so. A cross-app `extends` is
 * resolved by the AUTOLOADER rather than the container, which breaks in three
 * separate places: Nextcloud's router reflects every controller during route
 * MATCHING (an absent OpenRegister would 500 EVERY route in this app, not just
 * the store), the unit suite cannot load the class at all because OR is stubbed
 * rather than autoloaded, and phpstan/psalm reject "extends unknown class". An
 * injected type-hint has none of those problems — it is the same shape as the
 * OCA\OpenRegister\Service\ObjectService dependency 8 other controllers here
 * already carry, resolved for static analysis by one stub entry.
 *
 * INSTALL stays here, and only install: cloning an application template into a
 * local virtual app is Buildiq-specific (companion namespacing, manifest
 * rewrite, per-app register, owner-tagged persist) and has different
 * authorization from the connector-adapter and agent-template installs in other
 * apps. That is the ADR-080 Decision 3 seam.
 *
 * Both endpoints carry #[NoAdminRequired] and an in-body authentication guard
 * (any authenticated Buildiq user may search + install; the install caller
 * becomes the new app's owner — mirrors the local createFromTemplate posture).
 * No publishing in this cut.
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

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Buildiq\Service\StoreClient;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;

/**
 * Store search + Buildiq's own template install.
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */
class StoreController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current HTTP request.
	 * @param LoggerInterface $logger PSR logger.
	 * @param IUserSession $userSession Current NC user session.
	 * @param StoreClient $store OpenRegister's store client and the authorizer that decides who may publish.
	 * @param ApplicationsController $appsController Shared clone/install seam.
	 * @param ConnectionReporterInterface|null $connectionReporter Tells integriq what a search met, or nothing when absent.
	 * @param IAppConfig|null $appConfig Reads the catalogue address, for its host name only.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	public function __construct(
		IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly IUserSession $userSession,
		private readonly StoreClient $store,
		private readonly ApplicationsController $appsController,
		private readonly ?ConnectionReporterInterface $connectionReporter = null,
		private readonly ?IAppConfig $appConfig = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()

	/**
	 * Search the remote template store.
	 *
	 * Login-required (in-body guard, so an anonymous caller gets an explicit
	 * 401 rather than a redirect). Returns normalised cards or a generic
	 * outcome, never the registry URL or token, which stay server-side.
	 *
	 * @return JSONResponse 200 with `{outcome, cards, source}`; 401 for anonymous.
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-the-app-store-shows-the-shared-catalogue-as-a-section-req-bqrs-001
	 *
	 * @no-admin-idor-exempt Addresses no buildiq-owned object: the slug identifies a
	 *   template in an EXTERNAL catalogue, so there is nothing of another tenant's to
	 *   reach by guessing it. The install path CREATES a new app owned by the caller.
	 */
	#[NoAdminRequired]
	public function search(): JSONResponse {
		return $this->searchFlow()->search(signedIn: $this->userSession->getUser() !== null);

	}//end search()

	/**
	 * Publish one store item through the engine.
	 *
	 * @return JSONResponse The engine's answer, or the refusal.
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 *
	 * @no-admin-idor-exempt The engine's authorizer decides who may publish; nothing buildiq-owned is addressed.
	 */
	#[NoAdminRequired]
	public function publish(): JSONResponse {
		return $this->installFlow()->publish(user: $this->userSession->getUser());

	}//end publish()

	/**
	 * Install a template from the store as a new app owned by the caller.
	 *
	 * @param string $templateSlug The remote template slug.
	 *
	 * @return JSONResponse 201 with the new Application; 400/401/404 on failure.
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 *
	 * @no-admin-idor-exempt The slug identifies a template in an EXTERNAL catalogue; the install CREATES a new app owned by the caller.
	 */
	#[NoAdminRequired]
	public function install(string $templateSlug): JSONResponse {
		return $this->installFlow()->install(user: $this->userSession->getUser(), templateSlug: $templateSlug);

	}//end install()

	/**
	 * The catalogue search and lookups.
	 *
	 * @return StoreSearchFlow
	 */
	private function searchFlow(): StoreSearchFlow {
		return new StoreSearchFlow(
			request: $this->request,
			logger: $this->logger,
			store: $this->store,
			connectionReporter: $this->connectionReporter,
			appConfig: $this->appConfig
		);

	}//end searchFlow()

	/**
	 * Publish and install against the catalogue.
	 *
	 * @return StoreInstallFlow
	 */
	private function installFlow(): StoreInstallFlow {
		return new StoreInstallFlow(
			request: $this->request,
			store: $this->store,
			search: $this->searchFlow(),
			appsController: $this->appsController
		);

	}//end installFlow()
}//end class
