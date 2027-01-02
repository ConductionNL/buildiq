<?php

/**
 * Cards and broker routing of the GitHub shop search: a conforming repo
 * yields an installable card with its descriptor fields, a repo without a
 * readable descriptor is surfaced as unparseable, an allowed credential
 * routes through the broker, and a denying broker falls back to anonymous.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/github-shop-catalogue/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Kernel\Values\RepoFile;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHub\ShortLivedCache;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Card building and broker routing of {@see GitHubCatalogService::search()}.
 */
#[CoversClass(GitHubCatalogService::class)]
#[UsesClass(ShortLivedCache::class)]
#[UsesClass(RepoSource::class)]
#[UsesClass(GitHubCaller::class)]
#[UsesClass(RepoFile::class)]
final class GitHubCatalogServiceCardsTest extends TestCase {

	/**
	 * The anonymous HTTP client.
	 *
	 * @var IClient&MockObject
	 */
	private IClient&MockObject $client;

	/**
	 * The DI container the broker is resolved from.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * The service without a cache, over a scripted client and container.
	 *
	 * @return GitHubCatalogService
	 */
	private function service(): GitHubCatalogService {
		$this->client = $this->createMock(IClient::class);
		$clients      = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($this->client);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(false);
		$this->container = $this->createMock(ContainerInterface::class);

		return new GitHubCatalogService(clientService: $clients, cacheFactory: $factory, logger: new NullLogger(), container: $this->container);
	}//end service()

	/**
	 * A response double.
	 *
	 * @param int    $status The status.
	 * @param string $body   The body.
	 *
	 * @return IResponse
	 */
	private function response(int $status, string $body): IResponse {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn($body);
		return $response;
	}//end response()

	/**
	 * The body GitHub answers for a path: one hit per search, and the
	 * descriptor (or a 404 when null) for a contents read.
	 *
	 * @param string            $path       The requested path or URL.
	 * @param array<mixed>|null $descriptor The repo's descriptor, or null for none.
	 *
	 * @return array{0:int,1:string} Status and body.
	 */
	private static function github(string $path, ?array $descriptor): array {
		if (str_contains($path, '/search/repositories') === true) {
			return [200, (string)json_encode(['items' => [['full_name' => 'gemeente/permits', 'stargazers_count' => 7]]])];
		}

		if ($descriptor === null) {
			return [404, ''];
		}

		return [200, (string)json_encode(['content' => base64_encode((string)json_encode($descriptor)), 'encoding' => 'base64'])];
	}//end github()

	/**
	 * Script the anonymous client to answer as GitHub with this descriptor.
	 *
	 * @param array<mixed>|null $descriptor The repo's descriptor, or null for none.
	 * @param array<int,string> $urls       Collects every requested URL.
	 *
	 * @return void
	 */
	private function anonymousGitHub(?array $descriptor, array &$urls): void {
		$this->client->method('get')->willReturnCallback(
			function (string $url) use ($descriptor, &$urls): IResponse {
				$urls[] = $url;
				[$status, $body] = self::github(path: $url, descriptor: $descriptor);
				return $this->response($status, $body);
			}
		);
	}//end anonymousGitHub()

	/**
	 * A conforming repo's card carries the descriptor's slug, name,
	 * description, category, appType and version, and is installable.
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-a-conforming-repo-yields-an-installable-card
	 *
	 * @return void
	 */
	public function testAConformingRepoYieldsAnInstallableCard(): void {
		$service = $this->service();
		$urls    = [];
		$this->anonymousGitHub(
			descriptor: [
				'slug'        => 'permits',
				'name'        => 'Permits',
				'description' => 'Track permit requests',
				'category'    => 'government',
				'appType'     => 'case',
				'version'     => '1.2.0',
			],
			urls: $urls
		);

		$cards = $service->search(query: null, actingUserId: 'alice')['cards'];

		$this->assertCount(1, $cards);
		$this->assertTrue($cards[0]['installable']);
		$this->assertFalse($cards[0]['unparseable']);
		$this->assertSame(
			['permits', 'Permits', 'Track permit requests', 'government', 'case', '1.2.0'],
			[$cards[0]['slug'], $cards[0]['name'], $cards[0]['description'], $cards[0]['category'], $cards[0]['appType'], $cards[0]['version']]
		);
	}//end testAConformingRepoYieldsAnInstallableCard()

	/**
	 * A repo without a readable descriptor stays in the result as a
	 * non-installable, unparseable card.
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-a-repo-without-a-parseable-descriptor-is-surfaced-not-dropped
	 *
	 * @return void
	 */
	public function testARepoWithoutADescriptorIsSurfacedNotDropped(): void {
		$service = $this->service();
		$urls    = [];
		$this->anonymousGitHub(descriptor: null, urls: $urls);

		$result = $service->search(query: null, actingUserId: 'alice');

		$this->assertSame('ok', $result['outcome']);
		$this->assertSame(
			[['owner' => 'gemeente', 'repo' => 'permits', 'stars' => 7, 'name' => 'permits', 'installable' => false, 'unparseable' => true]],
			$result['cards']
		);
	}//end testARepoWithoutADescriptorIsSurfacedNotDropped()

	/**
	 * With an allowed credential every request goes through the broker, the
	 * anonymous client is never used, and no token reaches the answer.
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-an-allowed-github-credential-upgrades-the-request
	 *
	 * @return void
	 */
	public function testAnAllowedCredentialRoutesThroughTheBroker(): void {
		$service = $this->service();
		$broker  = $this->createMock(CredentialBrokerService::class);
		$paths   = [];
		$broker->method('request')->willReturnCallback(
			static function (string $credentialId, string $appId, string $method, string $path, array $headers=[], ?string $body=null, ?string $actingUserId=null) use (&$paths): array {
				$paths[] = [$credentialId, $appId, $method, $actingUserId];
				[$status, $answer] = self::github(path: $path, descriptor: ['slug' => 'permits', 'name' => 'Permits']);
				return ['status' => $status, 'headers' => ['Authorization' => 'Bearer ghp_secret'], 'body' => $answer];
			}
		);
		$this->container->method('get')->willReturn($broker);
		$this->client->expects($this->never())->method('get');

		$result = $service->search(query: null, actingUserId: 'alice', credentialId: 'cred-1');

		$this->assertTrue($result['brokerUsed']);
		$this->assertSame('permits', $result['cards'][0]['slug']);
		$this->assertNotEmpty($paths);
		foreach ($paths as $call) {
			$this->assertSame(['cred-1', 'buildiq', 'GET', 'alice'], $call);
		}

		$this->assertStringNotContainsString('ghp_secret', (string)json_encode($result));
	}//end testAnAllowedCredentialRoutesThroughTheBroker()

	/**
	 * A broker that refuses the call leaves the search anonymous, and it
	 * still answers its cards.
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-missing-broker-or-rules-falls-back-to-anonymous
	 *
	 * @return void
	 */
	public function testADenyingBrokerFallsBackToAnonymous(): void {
		$service = $this->service();
		$broker  = $this->createMock(CredentialBrokerService::class);
		$broker->method('request')->willThrowException(new RuntimeException('no allowRule for this path'));
		$this->container->method('get')->willReturn($broker);
		$urls = [];
		$this->anonymousGitHub(descriptor: ['slug' => 'permits', 'name' => 'Permits'], urls: $urls);

		$result = $service->search(query: null, actingUserId: 'alice', credentialId: 'cred-1');

		$this->assertFalse($result['brokerUsed']);
		$this->assertNotEmpty($urls);
		$this->assertStringStartsWith('https://api.github.com/', $urls[0]);
		$this->assertSame('permits', $result['cards'][0]['slug']);
	}//end testADenyingBrokerFallsBackToAnonymous()
}//end class
