<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\GitHubCaller;
use OCA\Buildiq\Service\GitHub\ShortLivedCache;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\GitHubFormCatalogService;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * GitHubFormCatalogService::searchForms when GitHub cannot be read, and for
 * search hits that do not name a valid repository.
 */
#[CoversClass(GitHubFormCatalogService::class)]
#[UsesClass(ShortLivedCache::class)]
#[UsesClass(GitHubCaller::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\RepoFile::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\RepoSource::class)]
final class GitHubFormCatalogServiceFailureCoverageTest extends TestCase {

	/**
	 * The failed-fetch outcomes.
	 *
	 * @return array<string, array{0: bool, 1: string}>
	 */
	public static function failures(): array {
		return [
			'unreachable' => [false, GitHubCatalogService::OUTCOME_UNREACHABLE],
			'rate limited' => [true, GitHubCatalogService::OUTCOME_RATE_LIMITED],
		];
	}

	/**
	 * A failed topic fetch is reported with its outcome and not cached.
	 *
	 * @param bool   $rateLimited Whether GitHub rate-limited the call.
	 * @param string $outcome     The expected outcome.
	 *
	 * @return void
	 */
	#[DataProvider('failures')]
	public function testFailedFetchIsReportedAndNotCached(bool $rateLimited, string $outcome): void {
		$catalog = $this->createMock(GitHubCatalogService::class);
		$catalog->expects($this->exactly(2))->method('fetchTopic')
			->willReturn(['ok' => false, 'items' => [], 'brokerUsed' => true, 'rateLimited' => $rateLimited]);

		$service = new GitHubFormCatalogService($catalog, $this->createMock(ICacheFactory::class));
		$expected = ['outcome' => $outcome, 'cards' => [], 'brokerUsed' => true, 'rateLimited' => $rateLimited];

		self::assertSame($expected, $service->searchForms('permit', 'alice'));
		// Not cached: a second search asks GitHub again.
		self::assertSame($expected, $service->searchForms('permit', 'alice'));
	}

	/**
	 * A hit without a valid owner and name yields no card and no contents fetch.
	 *
	 * @return void
	 */
	public function testInvalidRepoHitIsDropped(): void {
		$catalog = $this->createMock(GitHubCatalogService::class);
		$catalog->method('fetchTopic')->willReturn([
			'ok' => true,
			'items' => [['owner' => ['login' => ''], 'name' => 'x'], ['name' => '../etc']],
			'brokerUsed' => false,
			'rateLimited' => false,
		]);
		$catalog->method('validRepo')->willReturn(false);
		$catalog->expects($this->never())->method('fetchFileContents');

		$service = new GitHubFormCatalogService($catalog, $this->createMock(ICacheFactory::class));

		self::assertSame(
			['outcome' => GitHubCatalogService::OUTCOME_OK, 'cards' => [], 'brokerUsed' => false, 'rateLimited' => false],
			$service->searchForms(null, null)
		);
	}

	/**
	 * A repo whose form file has the export kind but no form object gives a card that cannot be installed.
	 *
	 * @return void
	 */
	public function testAFormFileWithoutAFormObjectIsNotInstallable(): void {
		$catalog = $this->createMock(GitHubCatalogService::class);
		$catalog->method('fetchTopic')->willReturn([
			'ok' => true,
			'items' => [['owner' => ['login' => 'gemeente'], 'name' => 'meldingen', 'default_branch' => 'main']],
			'brokerUsed' => false,
			'rateLimited' => false,
		]);
		$catalog->method('validRepo')->willReturn(true);
		$catalog->method('fetchFileContents')->willReturn('{"kind": "form-template", "form": "not an object"}');

		$service = new GitHubFormCatalogService($catalog, $this->createMock(ICacheFactory::class));
		$cards   = $service->searchForms(null, null)['cards'];

		self::assertCount(1, $cards);
		self::assertSame('meldingen', $cards[0]['name']);
		self::assertFalse($cards[0]['installable']);
		self::assertNull($cards[0]['export']);
	}
}
