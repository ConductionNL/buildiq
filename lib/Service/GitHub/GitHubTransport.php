<?php

/**
 * Buildiq GitHubTransport
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\GitHub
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

namespace OCA\Buildiq\Service\GitHub;

use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCP\Http\Client\IClientService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Sends one GET to the GitHub API, through the OpenRegister credential broker
 * when a credential is named and the broker admits it, otherwise anonymously.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubTransport {
	/**
	 * The fixed GitHub API host — compile-time constant, no SSRF surface.
	 */
	private const API_BASE = 'https://api.github.com';
	/**
	 * The credential-broker service FQCN (resolved lazily; may be absent).
	 */
	private const BROKER_CLASS = 'OCA\\OpenRegister\\Service\\Credential\\CredentialBrokerService';
	/**
	 * The broker `appId` Buildiq identifies itself with.
	 */
	private const APP_ID = 'buildiq';
	/**
	 * Connect + request timeout (seconds) for every anonymous call.
	 */
	private const TIMEOUT = 10;

	/**
	 * Constructor.
	 *
	 * @param IClientService $clientService NC HTTP client factory (anonymous calls).
	 * @param LoggerInterface $logger PSR logger (secret-free diagnostics only).
	 * @param ContainerInterface $container DI container, resolves the OpenRegister
	 *                                      broker at call time (never the global server).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IClientService $clientService,
		private readonly LoggerInterface $logger,
		private readonly ContainerInterface $container,
	) {
	}//end __construct()
	/**
	 * Whether the OpenRegister credential broker is present on this instance.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function isBrokerAvailable(): bool {
		return class_exists(self::BROKER_CLASS) === true;
	}//end isBrokerAvailable()
	/**
	 * Perform a GET — via the broker when a credential is supplied and the broker
	 * admits the call, else anonymously (feature-detect + fall back).
	 *
	 * @param string $path The GitHub-relative path (starts with `/`).
	 * @param GitHubCaller $caller The session user and the optional allowed `github` credential.
	 *
	 * @return array{ok:bool,status:int,body:string,rateLimited:bool,brokerUsed:bool}
	 *
	 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
	 */
	public function get(string $path, GitHubCaller $caller): array {
		if ($caller->credentialId !== null && $caller->credentialId !== '' && $this->isBrokerAvailable() === true) {
			$brokered = $this->brokerGet(path: $path, caller: $caller);
			if ($brokered !== null) {
				return $brokered;
			}

			// Broker denied / rules missing — fall through to anonymous.
		}

		return $this->anonymousGet(path: $path);
	}//end get()
	/**
	 * Route a GET through the OpenRegister credential broker.
	 *
	 * @param string $path The GitHub-relative path.
	 * @param GitHubCaller $caller The session user (broker owner guard) and the `github` credential.
	 *
	 * @return array{ok:bool,status:int,body:string,rateLimited:bool,brokerUsed:bool}|null Null when the broker
	 *                                                                                     denies the call (caller falls back to anonymous).
	 */
	private function brokerGet(string $path, GitHubCaller $caller): ?array {
		try {
			$broker = $this->container->get(self::BROKER_CLASS);
			$response = $broker->request(
				(string)$caller->credentialId,
				self::APP_ID,
				'GET',
				$path,
				['Accept' => 'application/vnd.github+json'],
				null,
				$caller->actingUserId
			);
		} catch (Throwable $e) {
			$this->logger->debug('Buildiq GitHub catalog: broker call not admitted, falling back to anonymous.');
			return null;
		}

		$status = (int)($response['status'] ?? 0);
		$body = (string)($response['body'] ?? '');

		return [
			'ok' => ($status >= 200 && $status < 300),
			'status' => $status,
			'body' => $body,
			'rateLimited' => ($status === 403 || $status === 429),
			'brokerUsed' => true,
		];
	}//end brokerGet()
	/**
	 * Perform an anonymous GET against the fixed GitHub host.
	 *
	 * @param string $path The GitHub-relative path.
	 *
	 * @return array{ok:bool,status:int,body:string,rateLimited:bool,brokerUsed:bool}
	 */
	private function anonymousGet(string $path): array {
		try {
			$response = $this->clientService->newClient()->get(
				self::API_BASE . $path,
				[
					'timeout' => self::TIMEOUT,
					'connect_timeout' => self::TIMEOUT,
					'headers' => [
						'Accept' => 'application/vnd.github+json',
						'User-Agent' => 'Buildiq-Shop',
					],
				]
			);
		} catch (Throwable $e) {
			$rateLimited = (str_contains($e->getMessage(), '403') === true || str_contains($e->getMessage(), '429') === true);
			return ['ok' => false, 'status' => 0, 'body' => '', 'rateLimited' => $rateLimited, 'brokerUsed' => false];
		}

		$status = $response->getStatusCode();

		return [
			'ok' => ($status >= 200 && $status < 300),
			'status' => $status,
			'body' => (string)$response->getBody(),
			'rateLimited' => ($status === 403 || $status === 429),
			'brokerUsed' => false,
		];
	}//end anonymousGet()
}//end class
