<?php

/**
 * Store Install Flow Test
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
use OCA\Buildiq\Controller\StoreInstallFlow;
use OCA\Buildiq\Controller\StoreSearchFlow;
use OCA\Buildiq\Service\StoreClient;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCA\OpenRegister\AppHost\Store\StoreActionAuthorizer;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Publishing to the template store and installing one of its templates.
 */
class StoreInstallFlowTest extends TestCase {

	/**
	 * The store service.
	 *
	 * @var GenericStoreService&MockObject
	 */
	private GenericStoreService $storeService;

	/**
	 * Who may publish.
	 *
	 * @var StoreActionAuthorizer&MockObject
	 */
	private StoreActionAuthorizer $authorizer;

	/**
	 * The shared install seam.
	 *
	 * @var ApplicationsController&MockObject
	 */
	private ApplicationsController $apps;

	/**
	 * Build a flow whose request carries the given parameters.
	 *
	 * @param array<string,mixed> $params     The request parameters.
	 * @param bool                $authorizer Whether a publish authorizer is present.
	 *
	 * @return StoreInstallFlow
	 *
	 * @SuppressWarnings(PHPMD.BooleanArgumentFlag) A test switch.
	 */
	private function flow(array $params, bool $authorizer=true): StoreInstallFlow {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null): mixed => ($params[$name] ?? $default));
		$this->storeService = $this->createMock(GenericStoreService::class);
		$this->authorizer   = $this->createMock(StoreActionAuthorizer::class);
		$this->apps         = $this->createMock(ApplicationsController::class);
		$store              = new StoreClient($this->storeService, ($authorizer === true ? $this->authorizer : null));
		$search             = new StoreSearchFlow(request: $request, logger: $this->createMock(LoggerInterface::class), store: $store);

		return new StoreInstallFlow(request: $request, store: $store, search: $search, appsController: $this->apps);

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
	 * Publishing needs a signed-in user who is allowed to.
	 *
	 * @return void
	 */
	public function testPublishNeedsAnAllowedUser(): void {
		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->flow([])->publish(user: null)->getStatus());
		$this->assertSame(Http::STATUS_FORBIDDEN, $this->flow([], authorizer: false)->publish(user: $this->user())->getStatus());

		$flow = $this->flow([]);
		$this->authorizer->method('canPublish')->willReturn(false);
		$response = $flow->publish(user: $this->user());
		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame(['outcome' => 'forbidden', 'slug' => ''], $response->getData());

	}//end testPublishNeedsAnAllowedUser()

	/**
	 * An allowed publish without an item is refused, with one it goes to the engine.
	 *
	 * @return void
	 */
	public function testAnAllowedPublishNeedsAnItem(): void {
		$flow = $this->flow([]);
		$this->authorizer->method('canPublish')->willReturn(true);
		$this->assertSame(Http::STATUS_BAD_REQUEST, $flow->publish(user: $this->user())->getStatus());

		$flow = $this->flow(['item' => ['slug' => 'crm']]);
		$this->authorizer->method('canPublish')->willReturn(true);
		$this->storeService->expects($this->once())->method('publish')->willReturn(['outcome' => 'published', 'slug' => 'crm']);
		$response = $flow->publish(user: $this->user());
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame('published', $response->getData()['outcome']);

	}//end testAnAllowedPublishNeedsAnItem()

	/**
	 * Installing needs a signed-in user, a well-formed template slug and a name with a kebab-case slug.
	 *
	 * @return void
	 */
	public function testInstallRefusesBadInput(): void {
		$good = ['name' => 'Shop', 'slug' => 'shop'];

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->flow($good)->install(user: null, templateSlug: 'crm')->getStatus());

		$bad = $this->flow($good)->install(user: $this->user(), templateSlug: 'Not Kebab');
		$this->assertSame('invalid_template_slug', $bad->getData()['error']);

		$noName = $this->flow(['name' => '', 'slug' => 'shop'])->install(user: $this->user(), templateSlug: 'crm');
		$this->assertSame(Http::STATUS_BAD_REQUEST, $noName->getStatus());
		$this->assertSame('name and kebab-case slug required', $noName->getData()['detail']);

	}//end testInstallRefusesBadInput()

	/**
	 * A template the store does not know is a 404 and nothing is cloned.
	 *
	 * @return void
	 */
	public function testAnUnknownTemplateIsNotFound(): void {
		$flow = $this->flow(['name' => 'Shop', 'slug' => 'shop']);
		$this->storeService->method('resolve')->willReturn(null);
		$this->apps->expects($this->never())->method('installFromTemplateArray');

		$response = $flow->install(user: $this->user(), templateSlug: 'crm');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertSame('template_not_found', $response->getData()['error']);

	}//end testAnUnknownTemplateIsNotFound()

	/**
	 * A known template is cloned for the caller and the seam's answer is returned.
	 *
	 * @return void
	 */
	public function testAKnownTemplateIsClonedForTheCaller(): void {
		$flow = $this->flow(['name' => 'Shop', 'slug' => 'shop']);
		$this->storeService->method('resolve')->willReturn(['slug' => 'crm']);
		$this->apps->expects($this->once())->method('installFromTemplateArray')
			->with($this->anything(), 'alice')
			->willReturn(['data' => ['uuid' => 'a1'], 'status' => Http::STATUS_CREATED]);

		$response = $flow->install(user: $this->user(), templateSlug: 'crm');

		$this->assertSame(Http::STATUS_CREATED, $response->getStatus());
		$this->assertSame(['uuid' => 'a1'], $response->getData());

	}//end testAKnownTemplateIsClonedForTheCaller()
}//end class
