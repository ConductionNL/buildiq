<?php

/**
 * Store Search Flow Test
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

use OCA\Buildiq\Controller\StoreSearchFlow;
use OCA\Buildiq\Kernel\Contracts\ConnectionReporterInterface;
use OCA\Buildiq\Service\StoreClient;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCP\AppFramework\Http;
use OCP\IAppConfig;
use OCP\IRequest;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * One search of the remote template store, and the lookups install shares.
 */
class StoreSearchFlowTest extends TestCase {

	/**
	 * The store service.
	 *
	 * @var GenericStoreService&MockObject
	 */
	private GenericStoreService $storeService;

	/**
	 * Tells integriq what a search met.
	 *
	 * @var ConnectionReporterInterface&MockObject
	 */
	private ConnectionReporterInterface $reporter;

	/**
	 * The flow under test.
	 *
	 * @var StoreSearchFlow
	 */
	private StoreSearchFlow $flow;

	/**
	 * Build the flow over mocks, with a catalogue at registry.example.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null): mixed => (['q' => 'crm', 'kind' => 7][$name] ?? $default));
		$config = $this->createMock(IAppConfig::class);
		$config->method('getValueString')->willReturn('https://registry.example/path?token=secret');
		$this->storeService = $this->createMock(GenericStoreService::class);
		$this->reporter     = $this->createMock(ConnectionReporterInterface::class);

		$this->flow = new StoreSearchFlow(
			request: $request,
			logger: $this->createMock(LoggerInterface::class),
			store: new StoreClient($this->storeService),
			connectionReporter: $this->reporter,
			appConfig: $config
		);

	}//end setUp()

	/**
	 * Nobody signed in is a 401 and the store is not asked.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsRefused(): void {
		$this->storeService->expects($this->never())->method('search');

		$response = $this->flow->search(signedIn: false);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		$this->assertSame(['error' => 'unauthenticated'], $response->getData());

	}//end testNobodySignedInIsRefused()

	/**
	 * The query reaches the store, the outcome is reported and only the host is shown.
	 *
	 * @return void
	 */
	public function testASearchAnswersWithCardsAndTheHostOnly(): void {
		$this->storeService->expects($this->once())->method('search')->willReturn(['outcome' => 'ok', 'cards' => [['slug' => 'crm']]]);
		$this->reporter->expects($this->once())->method('reportStoreSearch')->with('ok');

		$response = $this->flow->search(signedIn: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['outcome' => 'ok', 'cards' => [['slug' => 'crm']], 'source' => 'registry.example'], $response->getData());

	}//end testASearchAnswersWithCardsAndTheHostOnly()

	/**
	 * An unconfigured catalogue has no source line.
	 *
	 * @return void
	 */
	public function testAnUnconfiguredCatalogueHasNoSource(): void {
		$this->storeService->method('search')->willReturn(['outcome' => GenericStoreService::OUTCOME_NOT_CONFIGURED, 'cards' => []]);

		$data = $this->flow->search(signedIn: true)->getData();

		$this->assertArrayNotHasKey('source', $data);

	}//end testAnUnconfiguredCatalogueHasNoSource()

	/**
	 * A failing store answers 200 as unreachable and says so to integriq.
	 *
	 * @return void
	 */
	public function testAFailingStoreIsReportedUnreachable(): void {
		$this->storeService->method('search')->willThrowException(new RuntimeException('down'));
		$this->reporter->expects($this->once())->method('reportStoreSearch')->with(GenericStoreService::OUTCOME_UNREACHABLE);

		$response = $this->flow->search(signedIn: true);

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(GenericStoreService::OUTCOME_UNREACHABLE, $response->getData()['outcome']);
		$this->assertSame([], $response->getData()['cards']);

	}//end testAFailingStoreIsReportedUnreachable()

	/**
	 * Only a well-formed slug is resolved, and a store error is a miss.
	 *
	 * @return void
	 */
	public function testOnlyAWellFormedSlugIsResolved(): void {
		$this->storeService->expects($this->once())->method('resolve')->willReturn(['slug' => 'crm']);

		$this->assertNull($this->flow->resolveForInstall(slug: 'Not Kebab'));
		$this->assertSame(['slug' => 'crm'], $this->flow->resolveForInstall(slug: 'crm'));

	}//end testOnlyAWellFormedSlugIsResolved()

	/**
	 * A resolve that throws is a miss, and the error envelope omits an absent detail.
	 *
	 * @return void
	 */
	public function testAThrowingResolveIsAMissAndTheEnvelopeIsLean(): void {
		$this->storeService->method('resolve')->willThrowException(new RuntimeException('down'));

		$this->assertNull($this->flow->resolveForInstall(slug: 'crm'));
		$this->assertSame(['error' => 'x'], $this->flow->storeError(code: 'x', status: 400)->getData());
		$this->assertSame(['error' => 'x', 'detail' => 'why'], $this->flow->storeError(code: 'x', status: 400, detail: 'why')->getData());

	}//end testAThrowingResolveIsAMissAndTheEnvelopeIsLean()
}//end class
