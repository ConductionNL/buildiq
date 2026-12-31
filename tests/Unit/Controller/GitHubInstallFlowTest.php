<?php

/**
 * GitHub Install Flow Test
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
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

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Controller\GitHubInstallFlow;
use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Kernel\Contracts\AppRepoParserInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Installing an app from a GitHub repository.
 */
class GitHubInstallFlowTest extends TestCase {

	/**
	 * The GitHub source.
	 *
	 * @var GitHubCatalogServiceInterface&MockObject
	 */
	private GitHubCatalogServiceInterface $catalog;

	/**
	 * The strict parser.
	 *
	 * @var AppRepoParserInterface&MockObject
	 */
	private AppRepoParserInterface $parser;

	/**
	 * The shared install seam.
	 *
	 * @var ApplicationsController&MockObject
	 */
	private ApplicationsController $apps;

	/**
	 * Build a flow whose request carries the given parameters.
	 *
	 * @param array<string,string> $params The request parameters.
	 *
	 * @return GitHubInstallFlow
	 */
	private function flow(array $params): GitHubInstallFlow {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null): mixed => ($params[$name] ?? $default));
		$this->catalog = $this->createMock(GitHubCatalogServiceInterface::class);
		$this->parser  = $this->createMock(AppRepoParserInterface::class);
		$this->apps    = $this->createMock(ApplicationsController::class);

		return new GitHubInstallFlow(request: $request, catalogService: $this->catalog, repoParser: $this->parser, appsController: $this->apps);

	}//end flow()

	/**
	 * A user with a fixed uid.
	 *
	 * @return IUser
	 */
	private function user(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		return $user;

	}//end user()

	/**
	 * A well-formed request.
	 *
	 * @param array<string,string> $override What to change.
	 *
	 * @return array<string,string>
	 */
	private function params(array $override=[]): array {
		return array_merge(['owner' => 'acme', 'repo' => 'shop', 'name' => 'Shop', 'slug' => 'shop'], $override);

	}//end params()

	/**
	 * Nobody signed in is a 401.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsRefused(): void {
		$response = $this->flow($this->params())->install(user: null);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testNobodySignedInIsRefused()

	/**
	 * Unsafe or missing input is a 400 and GitHub is not called.
	 *
	 * @return void
	 */
	public function testUnsafeInputIsRefusedBeforeGitHubIsCalled(): void {
		$cases = [
			'invalid_repo' => $this->params(['owner' => 'a/../b']),
			'invalid_ref' => $this->params(['ref' => 'main;rm']),
			'invalid_request' => $this->params(['slug' => 'Not Kebab']),
		];

		foreach ($cases as $code => $params) {
			$flow = $this->flow($params);
			$this->catalog->expects($this->never())->method('fetchRepoFiles');

			$response = $flow->install(user: $this->user());

			$this->assertSame(Http::STATUS_BAD_REQUEST, $response->getStatus());
			$this->assertSame($code, $response->getData()['error']);
		}

		$noName = $this->flow($this->params(['name' => '']))->install(user: $this->user());
		$this->assertSame('name and kebab-case slug required', $noName->getData()['detail']);

	}//end testUnsafeInputIsRefusedBeforeGitHubIsCalled()

	/**
	 * A repository GitHub cannot read is a 404.
	 *
	 * @return void
	 */
	public function testAnUnreachableRepoIsNotFound(): void {
		$flow = $this->flow($this->params());
		$this->catalog->method('fetchRepoFiles')->willReturn([]);

		$response = $flow->install(user: $this->user());

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame(GitHubCatalogServiceInterface::OUTCOME_UNREACHABLE, $response->getData()['error']);

	}//end testAnUnreachableRepoIsNotFound()

	/**
	 * A repository that fails the strict parse is a 422 and nothing is installed.
	 *
	 * @return void
	 */
	public function testAParseFailureIsUnprocessable(): void {
		$flow = $this->flow($this->params());
		$this->catalog->method('fetchRepoFiles')->willReturn(['app.json' => '{}']);
		$this->parser->method('parse')->willThrowException(new AppRepoParseException(errorCode: 'descriptor_missing', message: 'No descriptor.'));
		$this->apps->expects($this->never())->method('installFromTemplateArray');

		$response = $flow->install(user: $this->user());

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame('descriptor_missing', $response->getData()['code']);

	}//end testAParseFailureIsUnprocessable()

	/**
	 * A good repository is installed for the caller and the seam's answer is returned.
	 *
	 * @return void
	 */
	public function testAGoodRepoIsInstalledForTheCaller(): void {
		$flow = $this->flow($this->params(['ref' => 'v1.0']));
		$this->catalog->method('fetchRepoFiles')->willReturn(['app.json' => '{}']);
		$this->parser->method('parse')->willReturn(['name' => 'Shop']);
		$this->apps->expects($this->once())->method('installFromTemplateArray')
			->with($this->anything(), 'alice', $this->callback(static fn ($source): bool => $source->ref === null && $source->repo === 'shop'))
			->willReturn(['data' => ['uuid' => 'a1'], 'status' => Http::STATUS_CREATED]);

		$response = $flow->install(user: $this->user());

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['uuid' => 'a1'], $response->getData());

	}//end testAGoodRepoIsInstalledForTheCaller()
}//end class
