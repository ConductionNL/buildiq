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
use OCA\Buildiq\Service\TemplateInstall;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCA\OpenRegister\AppHost\Service\StoreDescriptor;
use OCA\OpenRegister\AppHost\Service\StoreListing;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Store search + Buildiq's own template install.
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */
class StoreController extends Controller {
	/**
	 * Kebab-case slug pattern shared by store item slugs.
	 */
	private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]*[a-z0-9]$/';

	/**
	 * The template fields a store card shows, by card slot.
	 */
	private const CARD_FIELDS = [
		'slug' => 'slug',
		'title' => 'title',
		'description' => 'description',
		'useCase' => 'useCase',
		'category' => 'category',
		'version' => 'version',
		'screenshotUrl' => 'screenshotUrl',
	];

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
	 * Buildiq's store parameters: `application-template` objects in the
	 * `buildiq` register of the configured remote catalogue.
	 *
	 * OpenRegister builds a descriptor from its read side, a StoreListing
	 * (openregister 793afd3d). The flat constructor it replaced made every
	 * search fail with "Unknown named parameter $appId", so the App store
	 * showed the unreachable state against any catalogue.
	 *
	 * @return StoreDescriptor
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	private function descriptor(): StoreDescriptor {
		return new StoreDescriptor(
			listing: new StoreListing(
				appId: AppIdentity::APP_ID,
				schema: 'application-template',
				defaultRegister: 'buildiq',
				cardFields: self::CARD_FIELDS
			)
		);
	}//end descriptor()

	/**
	 * Search the remote template store.
	 *
	 * Login-required (in-body guard, so an anonymous caller gets an explicit
	 * 401 rather than a redirect). Returns normalised cards or a generic
	 * outcome — NEVER the registry URL or token, which stay server-side.
	 *
	 * The outcome is also reported to integriq's connection registry, at most
	 * once an hour while it stays the same (adopt-connection-registry). The
	 * report never changes the response.
	 *
	 * @return JSONResponse 200 with `{outcome, cards, source}` (`source` is the catalogue's host,
	 *                      absent for `not_configured`); 401 for anonymous.
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-the-app-store-shows-the-shared-catalogue-as-a-section-req-bqrs-001
	 *
	 * @no-admin-idor-exempt Addresses no buildiq-owned object: the slug identifies a
	 *   template in an EXTERNAL catalogue (the configured store registry / a GitHub
	 *   repo), so there is nothing of another tenant's to reach by guessing it. The
	 *   install path CREATES a new app owned by the calling user rather than reading
	 *   an existing one.
	 */
	#[NoAdminRequired]
	public function search(): JSONResponse {
		if ($this->userSession->getUser() === null) {
			return $this->storeError(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$result = $this->runSearch();
		if ($result === null) {
			return $this->unreachableSearch();
		}

		$this->connectionReporter?->reportStoreSearch(outcome: (string)$result['outcome']);
		return new JSONResponse(data: $this->searchData(result: $result), statusCode: Http::STATUS_OK);
	}//end search()

	/**
	 * Ask the store service for the request's query, or null when the search failed.
	 *
	 * Detail goes to the log, a generic outcome to the browser: a registry's internals
	 * are not the caller's business.
	 *
	 * @return array<string,mixed>|null
	 */
	private function runSearch(): ?array {
		try {
			return $this->store->storeService->search(
				descriptor: $this->descriptor(),
				query: $this->stringParam(name: 'q'),
				kind: $this->stringParam(name: 'kind')
			);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq store: search failed: ' . $e->getMessage());
			return null;
		}
	}//end runSearch()

	/**
	 * The search answer when the catalogue could not be reached: reported as
	 * unreachable, a 200 with no cards so the section shows its notice.
	 *
	 * @return JSONResponse
	 */
	private function unreachableSearch(): JSONResponse {
		$this->connectionReporter?->reportStoreSearch(outcome: GenericStoreService::OUTCOME_UNREACHABLE);
		return new JSONResponse(
			data: ['outcome' => GenericStoreService::OUTCOME_UNREACHABLE, 'cards' => [], 'source' => $this->catalogueHost()],
			statusCode: Http::STATUS_OK
		);
	}//end unreachableSearch()

	/**
	 * A request parameter as a string, or null when it is absent or not a string.
	 *
	 * @param string $name The parameter name.
	 *
	 * @return string|null
	 */
	private function stringParam(string $name): ?string {
		$value = $this->request->getParam($name);
		if (is_string($value) === false) {
			return null;
		}

		return $value;
	}//end stringParam()

	/**
	 * The search response body: outcome and cards, plus the catalogue host unless
	 * no catalogue is configured.
	 *
	 * @param array<string, mixed> $result The store service's search result.
	 *
	 * @return array<string, mixed>
	 */
	private function searchData(array $result): array {
		$data = ['outcome' => $result['outcome'], 'cards' => $result['cards']];
		if ($result['outcome'] !== GenericStoreService::OUTCOME_NOT_CONFIGURED) {
			$data['source'] = $this->catalogueHost();
		}

		return $data;
	}//end searchData()

	/**
	 * The host name of the configured catalogue, for the section's lead line.
	 *
	 * Only the host: never the scheme, path, query or token of `registry_url`
	 * (design D5). Empty when no address is configured or it has no host.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-the-app-store-shows-the-shared-catalogue-as-a-section-req-bqrs-001
	 */
	private function catalogueHost(): string {
		$url = trim((string)$this->appConfig?->getValueString(AppIdentity::APP_ID, 'registry_url', ''));
		$host = parse_url($url, PHP_URL_HOST);
		if (is_string($host) === false) {
			return '';
		}

		return $host;
	}//end catalogueHost()

	/**
	 * Validate a remote slug and resolve its FULL payload for install.
	 *
	 * @param string $slug The remote item slug.
	 *
	 * @return array<string, mixed>|null Null when the slug is malformed, unresolved, or the store errored.
	 */
	private function resolveForInstall(string $slug): ?array {
		if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
			return null;
		}

		try {
			return $this->store->storeService->resolve(descriptor: $this->descriptor(), slug: $slug);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq store: resolve failed for ' . $slug . ': ' . $e->getMessage());
			return null;
		}
	}//end resolveForInstall()

	/**
	 * Build a uniform error JSONResponse.
	 *
	 * @param string $code The error code.
	 * @param int $status The HTTP status code.
	 * @param string|null $detail Optional detail message.
	 *
	 * @return JSONResponse
	 */
	private function storeError(string $code, int $status, ?string $detail = null): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end storeError()

	/**
	 * Publish one store item through the engine.
	 *
	 * OpenRegister's canonical routes include `POST /api/store/publish`, and
	 * buildiq answers its own store routes here rather than through the
	 * engine's GenericStoreController, so this action must exist or the route
	 * fails at dispatch. The engine decides: buildiq's descriptor declares no
	 * publish fields or groups, so it answers `not_publishable`.
	 *
	 * @return JSONResponse `{outcome, slug}`; 401 anonymous, 403 not admitted, 400 without an item.
	 *
	 * @spec openspec/specs/buildiq-store/spec.md#requirement-the-publish-route-answers
	 */
	#[NoAdminRequired]
	public function publish(): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->publishRefusal(outcome: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		$descriptor = $this->descriptor();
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
	 * @param string $templateSlug The remote template slug to install. Not `slug`: the JSON body's `slug` (the new app's) would override it.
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
	#[NoAdminRequired]
	public function install(string $templateSlug): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return $this->storeError(code: 'unauthenticated', status: Http::STATUS_UNAUTHORIZED);
		}

		if (preg_match(self::SLUG_PATTERN, $templateSlug) !== 1) {
			return $this->storeError(code: 'invalid_template_slug', status: Http::STATUS_BAD_REQUEST);
		}

		$newApp = $this->newAppParams();
		if ($newApp === null) {
			return $this->storeError(code: 'invalid_request', status: Http::STATUS_BAD_REQUEST, detail: 'name and kebab-case slug required');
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
		if ($name === '' || preg_match(self::SLUG_PATTERN, $newSlug) !== 1) {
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
		$template = $this->resolveForInstall(slug: $templateSlug);
		if ($template === null) {
			return $this->storeError(code: 'template_not_found', status: Http::STATUS_NOT_FOUND);
		}

		$result = $this->appsController->installFromTemplateArray(
			install: new TemplateInstall(template: $template, name: $newApp['name'], newSlug: $newApp['slug']),
			ownerUid: $newApp['ownerUid']
		);

		return new JSONResponse(data: $result['data'], statusCode: $result['status']);
	}//end cloneTemplate()
}//end class
