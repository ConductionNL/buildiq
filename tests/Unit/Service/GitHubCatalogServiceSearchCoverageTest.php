<?php

/**
 * Coverage tests for GitHubCatalogService search: cache hits, failed rounds and card shapes.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHub\ShortLivedCache;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\ICache;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Search paths of {@see GitHubCatalogService}.
 */
#[CoversClass(GitHubCatalogService::class)]
#[UsesClass(ShortLivedCache::class)]
#[UsesClass(RepoSource::class)]
#[UsesClass(GitHubCaller::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\RepoFile::class)]
final class GitHubCatalogServiceSearchCoverageTest extends TestCase {

	/**
	 * @var IClient&MockObject
	 */
	private IClient&MockObject $client;

	/**
	 * The fake distributed cache.
	 *
	 * @var array<string,mixed>
	 */
	private array $store = [];

	/**
	 * The service, over an in-memory cache and a scripted HTTP client.
	 *
	 * @return GitHubCatalogService
	 */
	private function service(): GitHubCatalogService {
		$this->client = $this->createMock(IClient::class);
		$clients      = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($this->client);

		$cache = $this->createMock(ICache::class);
		$cache->method('get')->willReturnCallback(fn (string $key): mixed => ($this->store[$key] ?? null));
		$cache->method('set')->willReturnCallback(
			function (string $key, mixed $value): bool {
				$this->store[$key] = $value;
				return true;
			}
		);
		$factory = $this->createMock(ICacheFactory::class);
		$factory->method('isAvailable')->willReturn(true);
		$factory->method('createDistributed')->willReturn($cache);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('has')->willReturn(false);

		return new GitHubCatalogService(clientService: $clients, cacheFactory: $factory, logger: new NullLogger(), container: $container);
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
	 * Every topic throwing a 429 answers rate-limited with no cards, and is not cached.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-rate-limiting-yields-a-generic-outcome-not-the-raw-body
	 */
	public function testARateLimitedRoundIsReportedAndNotCached(): void {
		$service = $this->service();
		$this->client->expects($this->exactly(4))->method('get')
			->willThrowException(new RuntimeException('Client error: 429 Too Many Requests'));

		$expected = [
			'outcome'     => GitHubCatalogService::OUTCOME_RATE_LIMITED,
			'cards'       => [],
			'brokerUsed'  => false,
			'rateLimited' => true,
		];
		$this->assertSame($expected, $service->search(query: 'x', actingUserId: null));
		$this->assertSame($expected, $service->search(query: 'x', actingUserId: null), 'a failed round is asked again');
		$this->assertSame([], $this->store);
	}//end testARateLimitedRoundIsReportedAndNotCached()

	/**
	 * A transport failure without a rate-limit status answers unreachable; a non-2xx answer too.
	 *
	 * @return void
	 */
	public function testAnUnreachableRound(): void {
		$service = $this->service();
		$this->client->method('get')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('connection reset')),
			$this->response(500, '')
		);

		$result = $service->search(query: '', actingUserId: null);

		$this->assertSame('github_unreachable', $result['outcome']);
		$this->assertFalse($result['rateLimited']);
	}//end testAnUnreachableRound()

	/**
	 * A good round builds cards from owner/name or the full name, skips items without coordinates,
	 * carries descriptor credentials, and is then served from the cache.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-search-targets-the-buildiq-app-topic-on-the-fixed-host
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-a-user-term-is-appended-to-the-topic-query
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#scenario-a-cached-search-is-served-without-an-outbound-request
	 */
	public function testCardsAreBuiltAndCached(): void {
		$service = $this->service();
		$items   = json_encode(
			[
				'items' => [
					['full_name' => 'acme/shop', 'stargazers_count' => 3],
					['full_name' => 'lonely'],
					'not-an-item',
				],
			]
		);
		$descriptor = base64_encode((string)json_encode(['slug' => 'shop', 'name' => 'Shop', 'credentials' => [['host' => 'api.acme.test']]]));
		$urls       = [];
		$this->client->method('get')->willReturnCallback(
			function (string $url) use (&$urls, $items, $descriptor): IResponse {
				$urls[] = $url;
				if (str_contains($url, '/search/repositories') === true) {
					if (str_contains($url, 'openbuild-app') === true) {
						return $this->response(403, '');
					}

					return $this->response(200, (string)$items);
				}

				return $this->response(200, (string)json_encode(['content' => $descriptor, 'encoding' => 'base64']));
			}
		);

		$first = $service->search(query: ' Shop ', actingUserId: 'u');

		$this->assertSame('ok', $first['outcome']);
		$this->assertTrue($first['rateLimited'], 'one topic was rate-limited, so the set may be incomplete');
		$this->assertCount(1, $first['cards']);
		$this->assertSame('acme', $first['cards'][0]['owner']);
		$this->assertSame('shop', $first['cards'][0]['repo']);
		$this->assertSame(3, $first['cards'][0]['stars']);
		$this->assertTrue($first['cards'][0]['installable']);
		$this->assertSame([['host' => 'api.acme.test']], $first['cards'][0]['credentials']);
		$this->assertSame('https://api.github.com/search/repositories?q=topic%3Abuildiq-app%20Shop&per_page=30', $urls[0]);

		$calls = count($urls);
		$this->assertSame($first, $service->search(query: 'shop', actingUserId: 'u'));
		$this->assertCount($calls, $urls, 'the second search is served from the cache');
	}//end testCardsAreBuiltAndCached()
}//end class
