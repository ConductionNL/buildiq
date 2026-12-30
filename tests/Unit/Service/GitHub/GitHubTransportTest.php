<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Service\GitHub\GitHubTransport;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The GitHub GET: anonymous answers, rate limits and the broker fallback.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubTransportTest extends TestCase {

	/**
	 * A transport whose anonymous client answers with the given status and body, or throws.
	 *
	 * @param int  The HTTP status.
	 * @param string  The response body.
	 * @param string|null  Receives the URL the client was asked for.
	 * @param bool  Whether the client throws instead.
	 *
	 * @return GitHubTransport
	 */
	private function transport(int $status, string $body, ?string &$url = null, bool $throws = false): GitHubTransport {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		$client = $this->createMock(IClient::class);
		$client->method('get')->willReturnCallback(
			function (string $uri) use ($response, &$url, $throws, $status) {
				$url = $uri;
				if ($throws === true) {
					throw new RuntimeException('Client error: ' . $status);
				}

				return $response;
			}
		);
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);

		return new GitHubTransport(clientService: $clients, logger: new NullLogger(), container: $this->createMock(ContainerInterface::class));
	}//end transport()

	/**
	 * A 200 answer is ok, anonymous, and the path is appended to the API base.
	 *
	 * @return void
	 */
	public function testAnonymousOkAnswer(): void {
		$url = null;
		$result = $this->transport(status: 200, body: '{"a":1}', url: $url)->get(path: '/repos/o/r', caller: new GitHubCaller(actingUserId: null, credentialId: null));

		self::assertSame('https://api.github.com/repos/o/r', $url);
		self::assertSame(['ok' => true, 'status' => 200, 'body' => '{"a":1}', 'rateLimited' => false, 'brokerUsed' => false], $result);
	}//end testAnonymousOkAnswer()

	/**
	 * A 403 answer is not ok and counts as rate limited.
	 *
	 * @return void
	 */
	public function testForbiddenAnswerIsRateLimited(): void {
		$result = $this->transport(status: 403, body: '')->get(path: '/x', caller: new GitHubCaller(actingUserId: 'u', credentialId: null));

		self::assertFalse($result['ok']);
		self::assertTrue($result['rateLimited']);
	}//end testForbiddenAnswerIsRateLimited()

	/**
	 * A client that throws with 429 in its message gives a rate-limited failure.
	 *
	 * @return void
	 */
	public function testThrowingClientIsAFailure(): void {
		$result = $this->transport(status: 429, body: '', throws: true)->get(path: '/x', caller: new GitHubCaller(actingUserId: null, credentialId: null));

		self::assertSame(['ok' => false, 'status' => 0, 'body' => '', 'rateLimited' => true, 'brokerUsed' => false], $result);
	}//end testThrowingClientIsAFailure()

	/**
	 * A named credential the broker does not admit falls back to the anonymous call.
	 *
	 * @return void
	 */
	public function testUnadmittedCredentialGoesAnonymous(): void {
		// The container gives no broker, so the brokered call fails and is not used.
		$transport = $this->transport(status: 200, body: '{}');

		$result = $transport->get(path: '/x', caller: new GitHubCaller(actingUserId: 'u', credentialId: 'cred-1'));

		self::assertTrue($result['ok']);
		self::assertFalse($result['brokerUsed']);
	}//end testUnadmittedCredentialGoesAnonymous()
}//end class
