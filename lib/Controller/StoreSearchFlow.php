<?php

/**
 * Buildiq StoreSearchFlow
 *
 * One search of the remote template store, and the lookups the install and publish steps share.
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

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Buildiq\Service\StoreClient;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCA\OpenRegister\AppHost\Service\StoreDescriptor;
use OCA\OpenRegister\AppHost\Service\StoreListing;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Searches the configured template catalogue and resolves one of its items.
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */
class StoreSearchFlow {
	/**
	 * Kebab-case slug pattern shared by store item slugs.
	 */
	public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]*[a-z0-9]$/';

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
	 * @param IRequest                         $request           The current HTTP request.
	 * @param LoggerInterface                  $logger            PSR logger.
	 * @param StoreClient                      $store             OpenRegister's store client.
	 * @param ConnectionReporterInterface|null $connectionReporter Tells integriq what a search met, or nothing when absent.
	 * @param IAppConfig|null                  $appConfig         Reads the catalogue address, for its host name only.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
		private readonly LoggerInterface $logger,
		private readonly StoreClient $store,
		private readonly ?ConnectionReporterInterface $connectionReporter = null,
		private readonly ?IAppConfig $appConfig = null,
	) {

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
	public function descriptor(): StoreDescriptor {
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
	 * @param bool $signedIn Whether a user is signed in.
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
		public function search(bool $signedIn): JSONResponse {
		if ($signedIn === false) {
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
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function resolveForInstall(string $slug): ?array {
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
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function storeError(string $code, int $status, ?string $detail = null): JSONResponse {
		$body = ['error' => $code];
		if ($detail !== null) {
			$body['detail'] = $detail;
		}

		return new JSONResponse(data: $body, statusCode: $status);
	}//end storeError()
}//end class
