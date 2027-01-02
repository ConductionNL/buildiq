<?php

/**
 * Buildiq Credential Broker Client
 *
 * Sends one JSON call to GitHub through OpenRegister's credential broker. Only
 * {method, path, body} leave buildiq: the base URL is the broker's host-lock and
 * the Authorization header is injected there from the vault, so this process
 * never sees the token. Built by GitHubAppSyncService and GitHubPushService from
 * the container they are given; each keeps its own handling of the answer.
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

use OCA\Buildiq\Kernel\Values\BrokerAccess;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * One JSON call through the credential broker.
 *
 * @spec openspec/changes/openbuild-exporter/tasks.md#task-6.2
 */
final class CredentialBrokerClient {
	/**
	 * OpenRegister's credential broker, resolved by class name at call time.
	 */
	private const BROKER_CLASS = 'OCA\\OpenRegister\\Service\\Credential\\CredentialBrokerService';

	/**
	 * The app the broker checks the credential's grant against.
	 */
	private const APP_ID = 'buildiq';

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface   $container Resolves the broker when a call is made.
	 * @param LoggerInterface|null $logger    Records a failed credential lookup.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly ?LoggerInterface $logger=null,
	) {
	}//end __construct()

	/**
	 * Whether OpenRegister's credential broker is installed on this instance.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
	 */
	public function isAvailable(): bool {
		return class_exists(self::BROKER_CLASS) === true;
	}//end isAvailable()

	/**
	 * Send a JSON call under the given credential and return the broker's answer.
	 *
	 * Whatever the container or the broker throws is left to the caller, which
	 * decides how a transport failure is reported.
	 *
	 * @param array{method:string,path:string,body:array<string,mixed>|null} $request HTTP method, GitHub-relative path and optional JSON body.
	 * @param BrokerAccess $access The broker credential and its owner.
	 *
	 * @return mixed The broker's `{status, body}` answer.
	 *
	 * @spec openspec/changes/openbuild-exporter/tasks.md#task-6.2
	 */
	public function sendJson(array $request, BrokerAccess $access): mixed {
		$encoded = null;
		if ($request['body'] !== null) {
			$encoded = (string)json_encode($request['body']);
		}

		return $this->container->get(self::BROKER_CLASS)->request(
			$access->credentialId,
			self::APP_ID,
			(string)$request['method'],
			(string)$request['path'],
			['Accept' => 'application/vnd.github+json', 'Content-Type' => 'application/json'],
			$encoded,
			$access->actingUserId
		);
	}//end sendJson()

	/**
	 * The id of the user's own personal credential for a provider, as the broker
	 * names it, or null when it names none or cannot be asked (an OpenRegister
	 * without the lookup, or a broker that fails).
	 *
	 * Any failure is caught on purpose and answered with null, because the
	 * caller then searches without a personal credential; the failure is logged
	 * at debug level so it can still be traced.
	 *
	 * @param string $uid      The user.
	 * @param string $provider The provider id, for example `github`.
	 *
	 * @return string|null The credential id.
	 *
	 * @spec openspec/specs/template-catalogue-ui/spec.md
	 */
	public function personalCredentialFor(string $uid, string $provider): ?string {
		try {
			$credentialId = $this->askBroker(uid: $uid, provider: $provider);
		} catch (\Throwable $e) {
			$this->logger?->debug(
				'Personal credential lookup failed: '.$e->getMessage(),
				['app' => self::APP_ID, 'exception' => $e]
			);
			return null;
		}

		if (is_string($credentialId) === true && $credentialId !== '') {
			return $credentialId;
		}

		return null;
	}//end personalCredentialFor()

	/**
	 * Ask the broker for the user's personal credential id.
	 *
	 * @param string $uid      The user.
	 * @param string $provider The provider id.
	 *
	 * @return mixed What the broker answered, or null when it has no such lookup.
	 */
	private function askBroker(string $uid, string $provider): mixed {
		$broker = $this->container->get(self::BROKER_CLASS);
		if (method_exists($broker, 'personalCredentialFor') === false) {
			return null;
		}

		return $broker->personalCredentialFor($uid, $provider);
	}//end askBroker()
}//end class
