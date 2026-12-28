<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Wire-contract tests for ShopController's two GitHub endpoints.
 *
 * Both are `#[NoAdminRequired]` and network-facing, and neither had any
 * automated contract proof — gate-25 reported them as uncovered public
 * endpoints. These pin the parts that matter at the wire: the anonymous
 * guard, the input validation that runs BEFORE any outbound call, and that
 * a failing upstream is translated rather than escaping as a 500.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Controller\ShopController;
use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHubShopSearch;
use OCA\Buildiq\Service\ShopRepoInstaller;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Contract tests for ShopController.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
class ShopControllerTest extends TestCase {

	/**
	 * Request mock.
	 *
	 * @var IRequest&MockObject
	 */
	private $request;

	/**
	 * Session mock.
	 *
	 * @var IUserSession&MockObject
	 */
	private $userSession;

	/**
	 * GitHub catalogue service mock.
	 *
	 * @var GitHubCatalogService&MockObject
	 */
	private $catalogService;

	/**
	 * Repo parser mock.
	 *
	 * @var AppRepoParser&MockObject
	 */
	private $repoParser;

	/**
	 * Applications controller mock (install delegates to it).
	 *
	 * @var ApplicationsController&MockObject
	 */
	private $appsController;

	/**
	 * Wire the collaborator mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->request = $this->createMock(IRequest::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->catalogService = $this->createMock(GitHubCatalogService::class);
		$this->repoParser = $this->createMock(AppRepoParser::class);
		$this->appsController = $this->createMock(ApplicationsController::class);

	}//end setUp()

	/**
	 * Build the controller under test.
	 *
	 * @return ShopController
	 */
	private function controller(): ShopController {
		return new ShopController(
			request: $this->request,
			userSession: $this->userSession,
			catalogService: $this->catalogService,
			shopSearch: new GitHubShopSearch(catalogService: $this->catalogService, logger: $this->createMock(LoggerInterface::class)),
			installer: new ShopRepoInstaller(
				catalogService: $this->catalogService,
				repoParser: $this->repoParser,
				appsController: $this->appsController
			)
		);

	}//end controller()

	/**
	 * Wire an authenticated user into the session mock.
	 *
	 * @param string $uid The UID.
	 *
	 * @return void
	 */
	private function authenticate(string $uid = 'bob'): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		$this->userSession->method('getUser')->willReturn($user);

	}//end authenticate()

	/**
	 * githubSearch: anonymous callers get 401 and no outbound call is made.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#unauthenticated-search-is-rejected
	 */
	public function testGithubSearchRejectsAnonymous(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->catalogService->expects(self::never())->method('search');

		$response = $this->controller()->githubSearch();

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testGithubSearchRejectsAnonymous()

	/**
	 * githubSearch: an authenticated caller reaches the catalogue service and
	 * gets its outcome back.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#authenticated-search-returns-normalised-cards
	 */
	public function testGithubSearchReturnsCards(): void {
		$this->authenticate();
		$this->request->method('getParam')->willReturn(null);
		$this->catalogService->expects(self::once())
			->method('search')
			->willReturn(
				// The full documented return shape of
				// GitHubCatalogService::search() —
				// {outcome, cards, brokerUsed, rateLimited}. Returning less
				// makes the controller read an undefined key, which is a
				// defect in the fixture rather than in the controller.
				[
					'outcome' => 'ok',
					'cards' => [['slug' => 'demo-app']],
					'brokerUsed' => false,
					'rateLimited' => false,
				]
			);

		$this->catalogService->method('isBrokerAvailable')->willReturn(true);

		$response = $this->controller()->githubSearch();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(
			['outcome' => 'ok', 'cards' => [['slug' => 'demo-app']], 'brokerCredentialAvailable' => true, 'brokerUsed' => false, 'rateLimited' => false],
			$response->getData()
		);

	}//end testGithubSearchReturnsCards()

	/**
	 * githubInstall: anonymous callers get 401 before any validation or work.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#unauthenticated-install-is-rejected
	 */
	public function testGithubInstallRejectsAnonymous(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->repoParser->expects(self::never())->method(self::anything());

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testGithubInstallRejectsAnonymous()

	/**
	 * githubInstall: an owner/repo that fails the pattern is a 400, and
	 * nothing is fetched.
	 *
	 * This is the guard that keeps an attacker-supplied string out of the
	 * outbound GitHub URL, so it is worth pinning explicitly.
	 *
	 * @return void
	 */
	public function testGithubInstallRejectsMalformedRepo(): void {
		$this->authenticate();
		$this->request->method('getParam')->willReturnMap(
			[
				['owner', null, 'not a valid owner/../..'],
				['repo', null, 'also bad'],
				['ref', null, null],
				['name', null, 'Demo'],
				['slug', null, 'demo-app'],
			]
		);

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame('invalid_repo', $response->getData()['error']);

	}//end testGithubInstallRejectsMalformedRepo()

	/**
	 * githubInstall: a well-formed repo with a missing name/slug is a 400.
	 *
	 * @return void
	 */
	public function testGithubInstallRequiresNameAndSlug(): void {
		$this->authenticate();
		$this->request->method('getParam')->willReturnMap(
			[
				['owner', null, 'ConductionNL'],
				['repo', null, 'buildiq'],
				['ref', null, null],
				['name', null, ''],
				['slug', null, ''],
			]
		);

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());

	}//end testGithubInstallRequiresNameAndSlug()

	/**
	 * githubInstall: a ref that fails the pattern is a 400 and nothing is fetched.
	 *
	 * @return void
	 */
	public function testGithubInstallRejectsMalformedRef(): void {
		$this->authenticate();
		$this->request->method('getParam')->willReturnMap(
			[
				['owner', null, 'ConductionNL'],
				['repo', null, 'buildiq'],
				['ref', null, 'v1 ; rm'],
				['name', null, 'Demo'],
				['slug', null, 'demo-app'],
			]
		);
		$this->catalogService->expects(self::never())->method('fetchRepoFiles');

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
		self::assertSame(['error' => 'invalid_ref'], $response->getData());

	}//end testGithubInstallRejectsMalformedRef()

	/**
	 * githubInstall: a bad repo wins over a bad ref and a missing name, and a
	 * missing name/slug answers the detail that explains it.
	 *
	 * @return void
	 */
	public function testGithubInstallValidationOrderAndDetail(): void {
		$cases = [
			[['bad owner!', 'buildiq', 'bad ref!', '', 'X'], ['error' => 'invalid_repo']],
			[['ConductionNL', 'bad repo!', null, 'Demo', 'demo'], ['error' => 'invalid_repo']],
			[['ConductionNL', 'buildiq', 'bad ref!', '', 'X'], ['error' => 'invalid_ref']],
			[['ConductionNL', 'buildiq', '', 'Demo', 'Not-Kebab'], ['error' => 'invalid_request', 'detail' => 'name and kebab-case slug required']],
			[['ConductionNL', 'buildiq', null, '', 'demo'], ['error' => 'invalid_request', 'detail' => 'name and kebab-case slug required']],
		];
		foreach ($cases as [$params, $expected]) {
			$this->setUp();
			$this->authenticate();
			$this->request->method('getParam')->willReturnMap(
				[
					['owner', null, $params[0]],
					['repo', null, $params[1]],
					['ref', null, $params[2]],
					['name', null, $params[3]],
					['slug', null, $params[4]],
				]
			);
			$this->catalogService->expects(self::never())->method('fetchRepoFiles');

			$response = $this->controller()->githubInstall();

			self::assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			self::assertSame($expected, $response->getData());
		}

	}//end testGithubInstallValidationOrderAndDetail()

	/**
	 * githubInstall: an empty ref fetches the default branch, and an
	 * unreachable repo is a 404 that never reaches the parser.
	 *
	 * @return void
	 */
	public function testGithubInstallUnreachableRepoIsNotFound(): void {
		$this->authenticate('dave');
		$this->request->method('getParam')->willReturnMap(
			[
				['owner', null, 'ConductionNL'],
				['repo', null, 'buildiq'],
				['ref', null, ''],
				['name', null, 'Demo'],
				['slug', null, 'demo-app'],
				['credentialId', null, null],
			]
		);
		$this->catalogService->expects(self::once())->method('fetchRepoFiles')
			->with(new RepoSource(owner: 'ConductionNL', repo: 'buildiq', ref: null, credentialId: null), 'dave')
			->willReturn([]);
		$this->repoParser->expects(self::never())->method('parse');

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame(['error' => GitHubCatalogService::OUTCOME_UNREACHABLE], $response->getData());

	}//end testGithubInstallUnreachableRepoIsNotFound()

	/**
	 * githubInstall: a repo the strict parser refuses is a 422 carrying the
	 * parse error, and nothing is installed.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/github-shop-catalogue/spec.md#installing-a-malformed-repo-creates-nothing-and-reports-the-file
	 */
	public function testGithubInstallParseFailureIsUnprocessable(): void {
		$this->authenticate();
		$this->request->method('getParam')->willReturnMap(
			[
				['owner', null, 'ConductionNL'],
				['repo', null, 'buildiq'],
				['ref', null, 'main'],
				['name', null, 'Demo'],
				['slug', null, 'demo-app'],
			]
		);
		$this->catalogService->method('fetchRepoFiles')->willReturn(['manifest.json' => '{']);
		$this->repoParser->expects(self::once())->method('parse')
			->with(['manifest.json' => '{'], ['owner' => 'ConductionNL', 'name' => 'buildiq'])
			->willThrowException(new AppRepoParseException('manifest_invalid', 'Manifest is not JSON', 'manifest.json'));
		$this->appsController->expects(self::never())->method('installFromTemplateArray');

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		self::assertSame(
			['error' => 'repo_parse_failed', 'code' => 'manifest_invalid', 'file' => 'manifest.json', 'detail' => 'Manifest is not JSON'],
			$response->getData()
		);

	}//end testGithubInstallParseFailureIsUnprocessable()

	/**
	 * githubInstall: a skills channel skipped for a missing credential scope
	 * reaches the caller as a top-level `warnings` entry of the install answer,
	 * exactly as the shared install seam reported it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#both-install-paths-surface-the-same-top-level-warning
	 */
	public function testGithubInstallSurfacesTheSkippedSkillsWarningAtTheTopLevel(): void {
		$warning = ['code' => 'credential-missing-hermiq-scope', 'channel' => 'skills', 'message' => 'This repository declares 3 skill(s) but the credential lacks hermiq scope.'];
		$this->authenticate();
		$this->request->method('getParam')->willReturnMap(
			[
				['owner', null, 'ConductionNL'],
				['repo', null, 'buildiq'],
				['ref', null, 'main'],
				['name', null, 'Demo'],
				['slug', null, 'demo-app'],
			]
		);
		$this->catalogService->method('fetchRepoFiles')->willReturn(['manifest.json' => '{}']);
		$this->repoParser->method('parse')->willReturn(['slug' => 'demo', 'manifest' => ['pages' => []]]);
		$this->appsController->expects(self::once())->method('installFromTemplateArray')
			->willReturn(['status' => Http::STATUS_CREATED, 'data' => ['slug' => 'demo-app', 'channels' => [], 'warnings' => [$warning]]]);

		$response = $this->controller()->githubInstall();

		self::assertSame(Http::STATUS_CREATED, $response->getStatus());
		self::assertSame([$warning], $response->getData()['warnings']);

	}//end testGithubInstallSurfacesTheSkippedSkillsWarningAtTheTopLevel()

	/**
	 * githubInstall hands the install seam the parsed template, the requested
	 * name and slug, the session user as owner, and the repo and credential
	 * the template was fetched with. A missing credential stays null.
	 *
	 * @return void
	 */
	public function testGithubInstallHandsTheTemplateAndSourceToTheInstallSeam(): void {
		foreach (['cred-1' => 'cred-1', '' => null] as $credential => $expected) {
			$this->setUp();
			$this->authenticate('carol');
			$this->request->method('getParam')->willReturnMap(
				[
					['owner', null, 'ConductionNL'],
					['repo', null, 'example-app'],
					['ref', null, 'v1.0'],
					['name', null, 'Example'],
					['slug', null, 'example'],
					['credentialId', null, $credential],
				]
			);
			$fetches = [];
			$this->catalogService->method('fetchRepoFiles')->willReturnCallback(
				static function (RepoSource $source, ?string $actingUserId) use (&$fetches): array {
					$fetches[] = [$source, $actingUserId];
					return ['manifest.json' => '{}'];
				}
			);
			$this->repoParser->method('parse')->willReturn(['slug' => 'tpl', 'manifest' => []]);
			$captured = null;
			$this->appsController->expects(self::once())->method('installFromTemplateArray')->willReturnCallback(
				static function (...$args) use (&$captured): array {
					$captured = $args;
					return ['status' => Http::STATUS_CREATED, 'data' => ['slug' => 'example']];
				}
			);

			$response = $this->controller()->githubInstall();

			self::assertEquals(
				[[new RepoSource(owner: 'ConductionNL', repo: 'example-app', ref: 'v1.0', credentialId: $expected), 'carol']],
				$fetches
			);
			self::assertSame(Http::STATUS_CREATED, $response->getStatus());
			self::assertSame(
				[
					'template' => ['slug' => 'tpl', 'manifest' => []],
					'name' => 'Example',
					'newSlug' => 'example',
					'ownerUid' => 'carol',
					'sourceOwner' => 'ConductionNL',
					'sourceRepo' => 'example-app',
					'credentialId' => $expected,
				],
				self::installArguments(args: $captured),
				'credential ' . $credential
			);
		}

	}//end testGithubInstallHandsTheTemplateAndSourceToTheInstallSeam()

	/**
	 * The install seam's arguments by name.
	 *
	 * @param array<int,mixed> $args The arguments as passed.
	 *
	 * @return array<string,mixed> The arguments by name.
	 */
	private static function installArguments(array $args): array {
		[$install, $ownerUid, $source] = array_pad($args, 3, null);
		$template = $install?->template;
		$name     = $install?->name;
		$newSlug  = $install?->newSlug;
		return [
			'template' => $template,
			'name' => $name,
			'newSlug' => $newSlug,
			'ownerUid' => $ownerUid,
			'sourceOwner' => $source?->owner,
			'sourceRepo' => $source?->repo,
			'credentialId' => $source?->credentialId,
		];

	}//end installArguments()

}//end class
