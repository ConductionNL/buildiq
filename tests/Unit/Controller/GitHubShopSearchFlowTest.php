<?php

/**
 * GitHub Shop Search Flow Test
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

use OCA\Buildiq\Controller\GitHubShopSearchFlow;
use OCA\Buildiq\Kernel\Contracts\GitHubCatalogServiceInterface;
use OCA\Buildiq\Kernel\Contracts\GitHubShopSearchInterface;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * The shop's GitHub search, from the query to the answer.
 */
class GitHubShopSearchFlowTest extends TestCase {

	/**
	 * The GitHub source.
	 *
	 * @var GitHubCatalogServiceInterface&MockObject
	 */
	private GitHubCatalogServiceInterface $catalog;

	/**
	 * The answer shaper.
	 *
	 * @var GitHubShopSearchInterface&MockObject
	 */
	private GitHubShopSearchInterface $shopSearch;

	/**
	 * The flow under test.
	 *
	 * @var GitHubShopSearchFlow
	 */
	private GitHubShopSearchFlow $flow;

	/**
	 * Build the flow over mocks, with the query `q=todo` and a credential.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null): mixed => (['q' => 'todo', 'credentialId' => 'cred-1'][$name] ?? $default)
		);
		$this->catalog    = $this->createMock(GitHubCatalogServiceInterface::class);
		$this->shopSearch = $this->createMock(GitHubShopSearchInterface::class);
		$this->flow       = new GitHubShopSearchFlow(request: $request, catalogService: $this->catalog, shopSearch: $this->shopSearch);

	}//end setUp()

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
	 * Nobody signed in is a 401 and GitHub is not called.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsRefused(): void {
		$this->catalog->expects($this->never())->method('search');

		$response = $this->flow->search(user: null);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(['error' => 'unauthenticated'], $response->getData());

	}//end testNobodySignedInIsRefused()

	/**
	 * The query, the user and the credential reach GitHub, and the shaped answer comes back.
	 *
	 * @return void
	 */
	public function testTheSearchAnswersWithTheShapedResult(): void {
		$this->catalog->expects($this->once())->method('search')->with('todo', 'alice', 'cred-1')->willReturn(['raw' => true]);
		$this->shopSearch->expects($this->once())->method('answered')->with(['raw' => true])->willReturn(['outcome' => 'ok']);

		$response = $this->flow->search(user: $this->user());

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['outcome' => 'ok'], $response->getData());

	}//end testTheSearchAnswersWithTheShapedResult()

	/**
	 * A failing GitHub call still answers 200 with the failure outcome.
	 *
	 * @return void
	 */
	public function testAFailingSearchAnswersWithTheFailureOutcome(): void {
		$this->catalog->method('search')->willThrowException(new RuntimeException('down'));
		$this->shopSearch->expects($this->once())->method('failed')->willReturn(['outcome' => 'unreachable']);

		$response = $this->flow->search(user: $this->user());

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['outcome' => 'unreachable'], $response->getData());

	}//end testAFailingSearchAnswersWithTheFailureOutcome()

	/**
	 * A request without a credential searches with the caller's own github credential.
	 *
	 * @return void
	 */
	public function testWithoutACredentialTheCallersOwnIsUsed(): void {
		$flow = $this->flowWithoutCredential(named: 'cred-own');
		$this->catalog->expects($this->once())->method('search')->with('todo', 'alice', 'cred-own')->willReturn([]);
		$this->shopSearch->method('answered')->willReturn(['outcome' => 'ok']);

		$this->assertSame(Http::STATUS_OK, $flow->search(user: $this->user())->getStatus());

	}//end testWithoutACredentialTheCallersOwnIsUsed()

	/**
	 * Without a credential in the request or with the broker, the search runs anonymously.
	 *
	 * @return void
	 */
	public function testWithoutAnyCredentialTheSearchIsAnonymous(): void {
		$flow = $this->flowWithoutCredential(named: null);
		$this->catalog->expects($this->once())->method('search')->with('todo', 'alice', null)->willReturn([]);
		$this->shopSearch->method('answered')->willReturn(['outcome' => 'ok']);

		$flow->search(user: $this->user());

	}//end testWithoutAnyCredentialTheSearchIsAnonymous()

	/**
	 * A credential in the request wins: the broker is not asked.
	 *
	 * @return void
	 */
	public function testARequestCredentialIsNotReplaced(): void {
		$container = $this->createMock(ContainerInterface::class);
		$container->expects($this->never())->method('get');
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null): mixed => (['q' => 'todo', 'credentialId' => 'cred-1'][$name] ?? $default)
		);
		$flow = new GitHubShopSearchFlow(request: $request, catalogService: $this->catalog, shopSearch: $this->shopSearch, brokerClient: new CredentialBrokerClient(container: $container));
		$this->catalog->expects($this->once())->method('search')->with('todo', 'alice', 'cred-1')->willReturn([]);
		$this->shopSearch->method('answered')->willReturn(['outcome' => 'ok']);

		$flow->search(user: $this->user());

	}//end testARequestCredentialIsNotReplaced()

	/**
	 * A flow whose request names no credential, over a broker that names the given one.
	 *
	 * @param string|null $named The credential the broker names for alice.
	 *
	 * @return GitHubShopSearchFlow
	 */
	private function flowWithoutCredential(?string $named): GitHubShopSearchFlow {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(
			static fn (string $name, $default = null): mixed => (['q' => 'todo'][$name] ?? $default)
		);
		$broker = new class ($named) {
			public function __construct(private readonly ?string $named) {
			}

			public function personalCredentialFor(string $uid, string $provider): ?string {
				return ($uid === 'alice' && $provider === 'github') ? $this->named : null;
			}
		};
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		return new GitHubShopSearchFlow(request: $request, catalogService: $this->catalog, shopSearch: $this->shopSearch, brokerClient: new CredentialBrokerClient(container: $container));

	}//end flowWithoutCredential()
}//end class
