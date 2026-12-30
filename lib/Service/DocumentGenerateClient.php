<?php

/**
 * Buildiq DocumentGenerateClient
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The internal, owner-authenticated call to the document app's generate route, split out of DocumentGenerationService.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
 * @spec openspec/specs/automation-document-action/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Service\Connection\ConnectionReporter;
use OCP\Authentication\Token\IToken;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The one internal HTTP call to Filinq's pinned generate route, as the impersonated owner.
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
 */
class DocumentGenerateClient {
	/**
	 * Route name of the generate route, without its app id, resolved per instance by {@see self::generateRoute()}.
	 */
	private const GENERATE_ROUTE_SUFFIX = 'correspondence.generate';

	/**
	 * FQCN of Nextcloud core's internal login-token provider, resolved lazily from the container.
	 */
	private const TOKEN_PROVIDER_CLASS = 'OC\\Authentication\\Token\\IProvider';

	/**
	 * Constructor.
	 *
	 * @param IUserSession $userSession Reads the impersonated user for the token mint.
	 * @param IURLGenerator $urlGenerator Builds the absolute generate-route URL.
	 * @param IClientService $httpClientService NC HTTP client factory.
	 * @param ContainerInterface $container Lazily resolves the NC-core token provider.
	 * @param LoggerInterface $logger PSR logger.
	 * @param ConnectionReporter|null $connectionReporter Tells integriq what the call met, or nothing when absent.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IURLGenerator $urlGenerator,
		private readonly IClientService $httpClientService,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		private readonly ?ConnectionReporter $connectionReporter = null,
	) {

	}//end __construct()

	/**
	 * Resolve the generate route on this instance.
	 *
	 * The document app was renamed from docudesk to filinq, and its routes
	 * are registered under whichever id the instance runs. Each candidate id
	 * is tried newest first. Nextcloud's router answers '' for a route no
	 * enabled app registers, and linkToRouteAbsolute() turns that into the
	 * bare instance URL, so both mean "not this one".
	 *
	 * @return array{0: string, 1: string|null} The route name, and its URL or
	 *                                          null when no candidate answers
	 *                                          (the name is then the newest
	 *                                          candidate, for the report).
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
	 */
	private function generateRoute(): array {
		$candidates = FleetAppId::CANDIDATES['filinq'];
		$root       = $this->urlGenerator->getAbsoluteURL('');
		foreach ($candidates as $appId) {
			$route = $appId . '.' . self::GENERATE_ROUTE_SUFFIX;
			$url   = $this->urlGenerator->linkToRouteAbsolute($route);
			if ($url !== '' && $url !== $root) {
				return [$route, $url];
			}
		}

		return [$candidates[0] . '.' . self::GENERATE_ROUTE_SUFFIX, null];

	}//end generateRoute()

	/**
	 * The one internal HTTP call to Docudesk's pinned generate route, HTTP
	 * Basic-authenticated with a single-use token minted for the currently
	 * impersonated user (see class docblock "Transport detail").
	 *
	 * What the call met is reported to integriq's connection registry, at most
	 * once an hour while it stays the same (adopt-connection-registry). The
	 * report never changes the result.
	 *
	 * @param string $templateId Docudesk template UUID.
	 * @param array<int,array<string,string>> $dataRefs Exactly one `{register,schema,id}` entry
	 *                                                  (REQ: "Object data maps to template variables
	 *                                                  exclusively via dataRefs" — no flattening here).
	 * @param string $filename Requested download filename.
	 *
	 * @return array{status:int,body:string,contentType:?string}|null Null on any failure.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	public function callGenerate(string $templateId, array $dataRefs, string $filename): ?array {
		$credentials = $this->mintCallerToken();
		if ($credentials === null) {
			return null;
		}

		[$uid, $token, $provider] = $credentials;
		[$route, $url] = $this->generateRoute();
		if ($url === null) {
			$this->invalidateToken(provider: $provider, token: $token);
			$this->logger->error(
				'Buildiq: DocumentGenerationService found no route "' . $route . '", so the document call is skipped. '
				. 'Tried these app ids in order: ' . implode(', ', FleetAppId::CANDIDATES['filinq']) . '.'
			);
			$this->connectionReporter?->reportDocumentRouteMissing(route: $route);
			return null;
		}

		try {
			$response = $this->postGenerate(
				url: $url,
				auth: [$uid, $token],
				json: [
					'templateId' => $templateId,
					'dataRefs' => $dataRefs,
					'options' => ['format' => 'pdf'],
					'filename' => $filename,
				]
			);
		} finally {
			// ALWAYS invalidate — the token is scoped to exactly this one
			// call (class docblock "Transport detail"); a TEMPORARY_TOKEN
			// (the only lifetime constant guaranteed present across the
			// pinned `nextcloud/ocp` versions this app supports) would
			// otherwise remain valid until its normal session-expiry.
			$this->invalidateToken(provider: $provider, token: $token);
		}//end try

		if ($response === null) {
			return null;
		}

		return $this->generateResult(response: $response);
	}//end callGenerate()

	/**
	 * Mint a one-time internal token for the impersonated user, or null (logged)
	 * when no user is active or no token can be minted.
	 *
	 * @return array{0: string, 1: string, 2: mixed}|null The uid, the token and its provider.
	 */
	private function mintCallerToken(): array|null {
		$user = $this->userSession->getUser();
		if ($user === null) {
			$this->logger->warning('Buildiq: DocumentGenerationService has no impersonated user active — Docudesk call skipped.');
			return null;
		}

		$uid = $user->getUID();
		$minted = $this->mintOneTimeToken(uid: $uid);
		if ($minted === null) {
			$this->logger->error(
				'Buildiq: DocumentGenerationService could not mint an internal auth token for "' . $uid . '" — Docudesk call skipped.'
			);
			return null;
		}

		[$token, $provider] = $minted;

		return [$uid, $token, $provider];
	}//end mintCallerToken()

	/**
	 * POST the generate call; a transport failure is logged and reported, and answers null.
	 *
	 * @param string              $url  The generate route.
	 * @param array{0: string, 1: string} $auth The uid and one-time token.
	 * @param array<string,mixed> $json The request body.
	 *
	 * @return IResponse|null
	 */
	private function postGenerate(string $url, array $auth, array $json): IResponse|null {
		try {
			return $this->httpClientService->newClient()->post(
				$url,
				[
					'auth' => $auth,
					'headers' => ['OCS-APIRequest' => 'true'],
					'json' => $json,
					'timeout' => 30,
				]
			);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: DocumentGenerationService Docudesk call failed: ' . $e->getMessage(), ['exception' => $e]);
			$this->connectionReporter?->reportDocumentCall(httpStatus: $this->connectionReporter->httpStatusOf(exception: $e));
			return null;
		}
	}//end postGenerate()

	/**
	 * The generate result of a response, or null (logged) on a non-2xx status.
	 *
	 * @param IResponse $response The Docudesk response.
	 *
	 * @return array{status: int, body: mixed, contentType: string}|null
	 */
	private function generateResult(IResponse $response): array|null {
		$status = $response->getStatusCode();
		$this->connectionReporter?->reportDocumentCall(httpStatus: $status);
		if ($status < 200 || $status >= 300) {
			$this->logger->warning('Buildiq: DocumentGenerationService Docudesk call returned status ' . $status . '.');
			return null;
		}

		return [
			'status' => $status,
			'body' => $response->getBody(),
			'contentType' => $response->getHeader('Content-Type'),
		];
	}//end generateResult()

	/**
	 * Mint a short-lived Nextcloud login token for `$uid`, presented as HTTP
	 * Basic Auth on the one internal call (class docblock "Transport
	 * detail"), explicitly invalidated by the caller immediately after that
	 * one call for true single-use semantics. Best-effort/soft-optional —
	 * mirrors {@see JobOwnerImpersonator::impersonate()}'s defensive
	 * container-lookup shape for an NC-core collaborator that is not part
	 * of the public `nextcloud/ocp` stub surface.
	 *
	 * `IToken::TEMPORARY_TOKEN` (not `ONETIME_TOKEN`) is used deliberately —
	 * `ONETIME_TOKEN` is not present on every `nextcloud/ocp` stub version
	 * this app's `composer.json` range resolves to; `TEMPORARY_TOKEN` has
	 * been stable since NC 28. The explicit {@see invalidateToken()} call
	 * right after use gives the same effective one-shot lifetime.
	 *
	 * @param string $uid The impersonated user's uid.
	 *
	 * @return array{0:string,1:object}|null Tuple of `[tokenSecret, provider]`, or null on any failure.
	 */
	private function mintOneTimeToken(string $uid): ?array {
		try {
			if ($this->container->has(self::TOKEN_PROVIDER_CLASS) === false) {
				return null;
			}

			$provider = $this->container->get(self::TOKEN_PROVIDER_CLASS);
			if (method_exists($provider, 'generateToken') === false) {
				return null;
			}

			$secret = bin2hex(random_bytes(36));
			$provider->generateToken(
				$secret,
				$uid,
				$uid,
				null,
				'Buildiq automation (generateDocument)',
				IToken::TEMPORARY_TOKEN,
				IToken::DO_NOT_REMEMBER
			);

			return [$secret, $provider];
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: DocumentGenerationService could not mint an internal auth token: ' . $e->getMessage());
			return null;
		}//end try

	}//end mintOneTimeToken()

	/**
	 * Best-effort invalidation of the one-off token minted by
	 * {@see mintOneTimeToken()} — logs but never throws.
	 *
	 * @param object $provider The token provider returned by {@see mintOneTimeToken()}.
	 * @param string $token The token secret to invalidate.
	 *
	 * @return void
	 */
	private function invalidateToken(object $provider, string $token): void {
		try {
			if (method_exists($provider, 'invalidateToken') === true) {
				$provider->invalidateToken($token);
			}
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: DocumentGenerationService could not invalidate the internal auth token: ' . $e->getMessage());
		}

	}//end invalidateToken()
}//end class
