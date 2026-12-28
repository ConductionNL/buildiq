<?php

/**
 * Unit tests for ShopRepoInstaller.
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
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\ShopRepoInstaller;
use OCA\Buildiq\Service\TemplateInstall;
use OCP\AppFramework\Http;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Fetching, parsing and cloning a GitHub repository as a new app.
 */
#[CoversClass(ShopRepoInstaller::class)]
#[UsesClass(RepoSource::class)]
#[UsesClass(TemplateInstall::class)]
#[UsesClass(AppRepoParseException::class)]
final class ShopRepoInstallerTest extends TestCase {

	/**
	 * An unreachable repository is a 404 and nothing is parsed or installed.
	 *
	 * @return void
	 */
	public function testUnreachableRepositoryIs404(): void {
		$catalog = $this->createMock(originalClassName: GitHubCatalogService::class);
		$catalog->method('fetchRepoFiles')->willReturn([]);
		$parser = $this->createMock(originalClassName: AppRepoParser::class);
		$parser->expects(self::never())->method('parse');
		$apps = $this->createMock(originalClassName: ApplicationsController::class);
		$apps->expects(self::never())->method('installFromTemplateArray');

		$result = (new ShopRepoInstaller(catalogService: $catalog, repoParser: $parser, appsController: $apps))
			->install(source: new RepoSource(owner: 'acme', repo: 'tpl', ref: null, credentialId: null), actingUserId: 'sanne', name: 'N', newSlug: 'n');

		self::assertSame(Http::STATUS_NOT_FOUND, $result['status']);
		self::assertSame(['error' => GitHubCatalogServiceInterface::OUTCOME_UNREACHABLE], $result['data']);
	}//end testUnreachableRepositoryIs404()

	/**
	 * A repository the strict parser refuses is a 422 carrying the parser's answer.
	 *
	 * @return void
	 */
	public function testParseFailureIs422(): void {
		$catalog = $this->createMock(originalClassName: GitHubCatalogService::class);
		$catalog->method('fetchRepoFiles')->willReturn(['manifest.json' => '{}']);
		$failure = new AppRepoParseException(errorCode: 'missing_manifest', message: 'No manifest.', filePath: 'manifest.json');
		$parser = $this->createMock(originalClassName: AppRepoParser::class);
		$parser->method('parse')->willThrowException($failure);
		$apps = $this->createMock(originalClassName: ApplicationsController::class);
		$apps->expects(self::never())->method('installFromTemplateArray');

		$result = (new ShopRepoInstaller(catalogService: $catalog, repoParser: $parser, appsController: $apps))
			->install(source: new RepoSource(owner: 'acme', repo: 'tpl', ref: null, credentialId: null), actingUserId: 'sanne', name: 'N', newSlug: 'n');

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $result['status']);
		self::assertSame($failure->toArray(), $result['data']);
		self::assertSame('repo_parse_failed', $result['data']['error']);
	}//end testParseFailureIs422()

	/**
	 * A parsed repository is cloned for the acting user from an unpinned source, and the seam's answer is returned.
	 *
	 * @return void
	 */
	public function testParsedRepositoryIsInstalledUnpinned(): void {
		$catalog = $this->createMock(originalClassName: GitHubCatalogService::class);
		$catalog->expects(self::once())->method('fetchRepoFiles')->willReturn(['manifest.json' => '{}']);
		$parser = $this->createMock(originalClassName: AppRepoParser::class);
		$parser->method('parse')->willReturn(['slug' => 'tpl']);
		$apps = $this->createMock(originalClassName: ApplicationsController::class);
		$captured = [];
		$apps->expects(self::once())->method('installFromTemplateArray')->willReturnCallback(
			static function (TemplateInstall $install, string $ownerUid, RepoSource $source) use (&$captured): array {
				$captured = ['install' => $install, 'owner' => $ownerUid, 'source' => $source];
				return ['status' => Http::STATUS_CREATED, 'data' => ['slug' => 'n']];
			}
		);

		$result = (new ShopRepoInstaller(catalogService: $catalog, repoParser: $parser, appsController: $apps))
			->install(source: new RepoSource(owner: 'acme', repo: 'tpl', ref: 'v1', credentialId: 'cred'), actingUserId: 'sanne', name: 'Name', newSlug: 'n');

		self::assertSame(['status' => Http::STATUS_CREATED, 'data' => ['slug' => 'n']], $result);
		self::assertSame('sanne', $captured['owner']);
		self::assertNull($captured['source']->ref);
		self::assertSame('cred', $captured['source']->credentialId);
	}//end testParsedRepositoryIsInstalledUnpinned()
}//end class
