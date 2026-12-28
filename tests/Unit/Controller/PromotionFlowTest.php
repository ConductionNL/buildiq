<?php

/**
 * Promotion Flow Test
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

use OCA\Buildiq\Controller\PromotionFlow;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Kernel\Contracts\VersionPromotionServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Http;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The steps of one promotion request.
 */
class PromotionFlowTest extends TestCase {

	/**
	 * The object service the flow loads from.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * The promotion service the flow calls.
	 *
	 * @var VersionPromotionServiceInterface&MockObject
	 */
	private VersionPromotionServiceInterface $service;

	/**
	 * The permission resolver the guard asks.
	 *
	 * @var PermissionResolverInterface&MockObject
	 */
	private PermissionResolverInterface $resolver;

	/**
	 * The flow under test.
	 *
	 * @var PromotionFlow
	 */
	private PromotionFlow $flow;

	/**
	 * Build the flow over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name, $default = null): mixed => ($name === 'strategy' ? 'empty-start' : $default));
		$this->objects  = $this->createMock(ObjectServiceInterface::class);
		$this->service  = $this->createMock(VersionPromotionServiceInterface::class);
		$this->resolver = $this->createMock(PermissionResolverInterface::class);
		$this->resolver->method('resolveUserGroups')->willReturn([]);

		$this->flow = new PromotionFlow(
			request: $request,
			logger: $this->createMock(LoggerInterface::class),
			objectService: $this->objects,
			promotionService: $this->service,
			permissionResolver: $this->resolver
		);

	}//end setUp()

	/**
	 * An ObjectEntity carrying a payload.
	 *
	 * @param array<string,mixed> $payload The inner object.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $payload): ObjectEntity {
		$entity = new class() extends ObjectEntity {
			/**
			 * @var array<string,mixed>
			 */
			public array $payload = [];

			/**
			 * @return array<string,mixed>
			 */
			public function jsonSerialize(): array {
				return $this->payload;
			}

			/**
			 * @return array<string,mixed>
			 */
			public function getObject(): array {
				return $this->payload;
			}
		};
		$entity->payload = $payload;

		return $entity;

	}//end entity()

	/**
	 * A signed-in user.
	 *
	 * @return IUser
	 */
	private function user(): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');

		return $user;

	}//end user()

	/**
	 * Nobody signed in is a 401, and nothing is loaded.
	 *
	 * @return void
	 */
	public function testNobodySignedInIsRefused(): void {
		$this->objects->expects($this->never())->method('find');

		$response = $this->flow->promote(user: null, appUuid: 'a1', versionUuid: 'v1');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());

	}//end testNobodySignedInIsRefused()

	/**
	 * A version that belongs to another application is a 404.
	 *
	 * @return void
	 */
	public function testAVersionOfAnotherApplicationIsNotFound(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(payload: ['permissions' => ['owners' => ['alice']]]),
			$this->entity(payload: ['application' => 'someone-elses'])
		);
		$this->service->expects($this->never())->method('promote');

		$response = $this->flow->promote(user: $this->user(), appUuid: 'a1', versionUuid: 'v1');

		$this->assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		$this->assertStringContainsString('does not belong to Application a1', $response->getData()['detail']);

	}//end testAVersionOfAnotherApplicationIsNotFound()

	/**
	 * A caller with no role is refused before anything is promoted.
	 *
	 * @return void
	 */
	public function testACallerWithoutARoleIsForbidden(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(payload: ['permissions' => []]),
			$this->entity(payload: ['application' => 'a1'])
		);
		$this->resolver->method('matchesCaller')->willReturn(false);
		$this->service->expects($this->never())->method('promote');

		$response = $this->flow->promote(user: $this->user(), appUuid: 'a1', versionUuid: 'v1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame('insufficient_permission', $response->getData()['error']);

	}//end testACallerWithoutARoleIsForbidden()

	/**
	 * An editor releasing onto production is told an owner is required.
	 *
	 * @return void
	 */
	public function testAnEditorCannotReleaseToProduction(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(payload: ['permissions' => [], 'productionVersion' => 'v-live']),
			$this->entity(payload: ['application' => 'a1', 'promotesTo' => 'v-live'])
		);
		$this->resolver->method('matchesCaller')->willReturnCallback(
			static fn (array $permissions, IUser $caller, array $userGroups, bool $allowAdminBypass, array $roles): bool => in_array('editors', $roles, true)
		);
		$this->service->expects($this->never())->method('promote');

		$response = $this->flow->promote(user: $this->user(), appUuid: 'a1', versionUuid: 'v1');

		$this->assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
		$this->assertSame('buildiq.rbac.owner_required', $response->getData()['error']);

	}//end testAnEditorCannotReleaseToProduction()

	/**
	 * An owner's promotion goes through and answers with the updated version.
	 *
	 * @return void
	 */
	public function testAnOwnerPromotes(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->entity(payload: ['permissions' => []]),
			$this->entity(payload: ['application' => 'a1', 'uuid' => 'v1'])
		);
		$this->resolver->method('matchesCaller')->willReturn(true);
		$this->service->expects($this->once())->method('promote')->willReturn(['uuid' => 'v2']);

		$response = $this->flow->promote(user: $this->user(), appUuid: 'a1', versionUuid: 'v1');

		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame(['uuid' => 'v2'], $response->getData());

	}//end testAnOwnerPromotes()
}//end class
