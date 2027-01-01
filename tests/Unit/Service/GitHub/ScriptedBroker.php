<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A credential-broker stand-in that answers each call from a script keyed by method and path.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use Psr\Container\ContainerInterface;

/**
 * Records every call as "METHOD path" with its decoded body and answers from the script.
 */
final class ScriptedBroker implements ContainerInterface {
	/**
	 * The calls in order: `[METHOD path, decoded body]`.
	 *
	 * @var array<int, array{0:string,1:mixed}>
	 */
	public array $calls = [];

	/**
	 * Constructor.
	 *
	 * @param array<string, array{0:int,1:array<string,mixed>}> $script `METHOD path` => [status, JSON body]; a missing call answers 404.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly array $script,
	) {
	}//end __construct()

	/**
	 * The container serves this stand-in as the broker.
	 *
	 * @param string $id The service id.
	 *
	 * @return mixed
	 */
	public function get(string $id): mixed {
		return $this;
	}//end get()

	/**
	 * Every id resolves.
	 *
	 * @param string $id The service id.
	 *
	 * @return bool
	 */
	public function has(string $id): bool {
		return true;
	}//end has()

	/**
	 * Answer one broker request.
	 *
	 * @param string      $credentialId The credential.
	 * @param string      $appId        The calling app.
	 * @param string      $method       The HTTP method.
	 * @param string      $path         The GitHub path.
	 * @param array       $headers      The headers.
	 * @param string|null $body         The JSON body.
	 * @param string|null $actingUserId The acting user.
	 *
	 * @return array{status:int,body:string}
	 */
	public function request(string $credentialId, string $appId, string $method, string $path, array $headers, ?string $body, ?string $actingUserId): array {
		$key = $method . ' ' . $path;
		$decoded = null;
		if ($body !== null) {
			$decoded = json_decode($body, true);
		}

		$this->calls[] = [$key, $decoded];
		$answer = ($this->script[$key] ?? [404, ['message' => 'Not Found']]);

		return ['status' => $answer[0], 'body' => (string)json_encode($answer[1])];
	}//end request()

	/**
	 * The keys of the calls made, in order.
	 *
	 * @return array<int,string>
	 */
	public function keys(): array {
		return array_column($this->calls, 0);
	}//end keys()
}//end class
