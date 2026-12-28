<?php

/**
 * Tests for the pre-save guard on the production version's manifest
 * (capability-requirements-backfill REQ-BQCV-027).
 *
 * The listener and LiveVersionWriteGuard are the real classes; the slug
 * resolver, the permission resolver, the session and OpenRegister's object
 * service are mocks.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Listener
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

namespace OCA\Buildiq\Tests\Unit\Listener;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ObjectSchemaSlugResolverInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Listener\LiveVersionWriteListener;
use OCA\Buildiq\Service\LiveVersionWriteGuard;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatingEvent;
use OCA\OpenRegister\Event\ObjectUpdatingEvent;
use OCP\EventDispatcher\Event;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

#[CoversClass(\OCA\Buildiq\Listener\LiveVersionWriteListener::class)]
#[CoversClass(\OCA\Buildiq\Service\LiveVersionWriteGuard::class)]
#[UsesClass(\OCA\Buildiq\Listener\LazyObjectService::class)]
#[UsesClass(\OCA\Buildiq\Service\ProductionVersion::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class LiveVersionWriteListenerTest extends TestCase {

	/**
	 * The app whose production version is v-1.
	 *
	 * @var array<string,mixed>
	 */
	private const APPLICATION = [
		'id'                => 'app-uuid',
		'productionVersion' => 'v-1',
		'permissions'       => ['owners' => ['user:olga'], 'editors' => ['user:ed']],
	];

	/**
	 * An editor's change to the production manifest is stopped with a 403.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testAnEditorsChangeToTheProductionManifestIsStopped(): void {
		$event = $this->update(uuid: 'v-1', before: ['pages' => [['id' => 'home']]], after: ['pages' => [['id' => 'changed']]]);

		$this->listener(isOwner: false)->handle($event);

		$this->assertTrue(condition: $event->isPropagationStopped());
		$this->assertSame(expected: 403, actual: $event->getErrors()['status']);
		$this->assertSame(expected: 'buildiq.rbac.owner_required', actual: $event->getErrors()['code']);
	}//end testAnEditorsChangeToTheProductionManifestIsStopped()

	/**
	 * An owner's change to the production manifest is stored.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testAnOwnersChangeIsStored(): void {
		$event = $this->update(uuid: 'v-1', before: ['pages' => []], after: ['pages' => [['id' => 'changed']]]);

		$this->listener(isOwner: true)->handle($event);

		$this->assertFalse(condition: $event->isPropagationStopped());
	}//end testAnOwnersChangeIsStored()

	/**
	 * An editor's change to a draft is stored, and the Application is still read to tell.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testAnEditorsChangeToADraftIsStored(): void {
		$event = $this->update(uuid: 'v-2', before: ['pages' => []], after: ['pages' => [['id' => 'changed']]]);

		$this->listener(isOwner: false)->handle($event);

		$this->assertFalse(condition: $event->isPropagationStopped());
	}//end testAnEditorsChangeToADraftIsStored()

	/**
	 * A write that keeps the manifest (a status change) passes without reading the Application.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testAWriteThatKeepsTheManifestPasses(): void {
		$manifest = ['name' => 'A', 'pages' => [['id' => 'home']]];
		$event    = $this->update(uuid: 'v-1', before: $manifest, after: $manifest, status: 'archived');

		$this->listener(isOwner: false, findCalls: 0)->handle($event);

		$this->assertFalse(condition: $event->isPropagationStopped());
	}//end testAWriteThatKeepsTheManifestPasses()

	/**
	 * A write without a signed-in user (a background job) passes.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testASystemWritePasses(): void {
		$event = $this->update(uuid: 'v-1', before: ['pages' => []], after: ['pages' => [['id' => 'changed']]]);

		$this->listener(isOwner: false, signedIn: false)->handle($event);

		$this->assertFalse(condition: $event->isPropagationStopped());
	}//end testASystemWritePasses()

	/**
	 * Other schemas, other events, a creation and a version of an unknown app are left alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-28-capability-requirements-backfill/specs/version-lifecycle-ui/spec.md#requirement-a-change-goes-live-only-when-an-owner-releases-it-req-bqcv-027
	 */
	public function testEverythingElseIsLeftAlone(): void {
		$other = $this->update(uuid: 'v-1', before: ['pages' => []], after: ['pages' => [['id' => 'x']]]);
		$this->listener(isOwner: false, schema: 'built-app', findCalls: 0)->handle($other);
		$this->assertFalse(condition: $other->isPropagationStopped());

		$created = new ObjectCreatingEvent($this->entity(uuid: 'v-1', data: ['manifest' => ['pages' => []]]));
		$this->listener(isOwner: false, findCalls: 0)->handle($created);
		$this->assertFalse(condition: $created->isPropagationStopped());

		$orphan = new ObjectUpdatingEvent(
			$this->entity(uuid: 'v-1', data: ['manifest' => ['pages' => [['id' => 'x']]]]),
			$this->entity(uuid: 'v-1', data: ['manifest' => ['pages' => []]])
		);
		$this->listener(isOwner: false, findCalls: 0)->handle($orphan);
		$this->assertFalse(condition: $orphan->isPropagationStopped());

		$this->listener(isOwner: false, findCalls: 0)->handle(new Event());
	}//end testEverythingElseIsLeftAlone()

	/**
	 * A write whose new state carries no manifest is no manifest change, and no app is read.
	 *
	 * @return void
	 */
	public function testAWriteWithoutAManifestPasses(): void {
		$event = new ObjectUpdatingEvent(
			$this->entity(uuid: 'v-1', data: ['application' => 'app-uuid', 'status' => 'archived']),
			$this->entity(uuid: 'v-1', data: ['application' => 'app-uuid', 'manifest' => ['pages' => []]])
		);

		$this->listener(isOwner: false, findCalls: 0)->handle($event);

		$this->assertFalse(condition: $event->isPropagationStopped());
	}//end testAWriteWithoutAManifestPasses()

	/**
	 * A relation served as an object is followed by its id, so an editor's live change is still stopped.
	 *
	 * @return void
	 */
	public function testAnApplicationRelationServedAsAnObjectIsFollowed(): void {
		$event = new ObjectUpdatingEvent(
			$this->entity(uuid: 'v-1', data: ['application' => ['id' => 'app-uuid'], 'manifest' => ['pages' => [['id' => 'x']]]]),
			$this->entity(uuid: 'v-1', data: ['application' => ['id' => 'app-uuid'], 'manifest' => ['pages' => []]])
		);

		$this->listener(isOwner: false, findCalls: 1)->handle($event);

		$this->assertTrue(condition: $event->isPropagationStopped());
	}//end testAnApplicationRelationServedAsAnObjectIsFollowed()

	/**
	 * A version whose Application no longer exists is no production version, so the write passes.
	 *
	 * @return void
	 */
	public function testAVersionOfAMissingApplicationPasses(): void {
		$event = $this->update(uuid: 'v-1', before: ['pages' => []], after: ['pages' => [['id' => 'changed']]]);

		$this->listener(isOwner: false, findCalls: 1, applicationFound: false)->handle($event);

		$this->assertFalse(condition: $event->isPropagationStopped());
	}//end testAVersionOfAMissingApplicationPasses()

	/**
	 * An update event of version `$uuid` of the app, from `$before` to `$after`.
	 *
	 * @param string              $uuid   The version uuid.
	 * @param array<string,mixed> $before The stored manifest.
	 * @param array<string,mixed> $after  The manifest being written.
	 * @param string              $status The status written.
	 *
	 * @return ObjectUpdatingEvent
	 */
	private function update(string $uuid, array $before, array $after, string $status = 'published'): ObjectUpdatingEvent {
		return new ObjectUpdatingEvent(
			$this->entity(uuid: $uuid, data: ['application' => 'app-uuid', 'status' => $status, 'manifest' => $after]),
			$this->entity(uuid: $uuid, data: ['application' => 'app-uuid', 'status' => 'published', 'manifest' => $before])
		);
	}//end update()

	/**
	 * The listener with a caller who is, or is not, an owner.
	 *
	 * @param bool   $isOwner   Whether the permission resolver matches the caller as owner.
	 * @param bool   $signedIn  Whether anyone is signed in.
	 * @param string $schema    The schema slug the resolver answers.
	 * @param int    $findCalls How often the Application may be read (-1: any).
	 * @param bool   $applicationFound Whether the Application can be read.
	 *
	 * @return LiveVersionWriteListener
	 */
	private function listener(
		bool $isOwner,
		bool $signedIn = true,
		string $schema = 'applicationVersion',
		int $findCalls = -1,
		bool $applicationFound = true
	): LiveVersionWriteListener {
		$slugs = $this->createMock(originalClassName: ObjectSchemaSlugResolverInterface::class);
		$slugs->method('registerSlug')->willReturn('buildiq');
		$slugs->method('schemaSlug')->willReturn($schema);

		$permissions = $this->createMock(originalClassName: PermissionResolverInterface::class);
		$permissions->method('resolveUserGroups')->willReturn([]);
		$permissions->method('matchesCaller')->willReturnCallback(
			static function (array $permissions, IUser $caller, array $userGroups, ?bool $allowAdminBypass, array $roles) use ($isOwner): bool {
				return $isOwner && $roles === ['owners'] && $allowAdminBypass === false;
			}
		);

		$session = $this->createMock(originalClassName: IUserSession::class);
		$user    = null;
		if ($signedIn === true) {
			$user = $this->createMock(originalClassName: IUser::class);
		}

		$session->method('getUser')->willReturn($user);

		$application = $this->createMock(originalClassName: ObjectEntity::class);
		$application->method('jsonSerialize')->willReturn(self::APPLICATION);
		$application->method('getObject')->willReturn(self::APPLICATION);

		$objects = $this->createMock(originalClassName: ObjectServiceInterface::class);
		$expectation = $this->any();
		if ($findCalls >= 0) {
			$expectation = $this->exactly(count: $findCalls);
		}

		$found = null;
		if ($applicationFound === true) {
			$found = $application;
		}

		$objects->expects($expectation)->method('find')->willReturn($found);

		$container = $this->createMock(originalClassName: ContainerInterface::class);
		$container->method('get')->willReturn($objects);

		$versions = $this->createMock(originalClassName: ApplicationVersionServiceInterface::class);
		$versions->method('hashManifest')->willReturnCallback(static fn (array $manifest): string => md5((string)json_encode($manifest)));

		return new LiveVersionWriteListener(
			container: $container,
			slugs: $slugs,
			guard: new LiveVersionWriteGuard(permissions: $permissions, userSession: $session),
			versions: $versions
		);
	}//end listener()

	/**
	 * A version entity with a uuid and object data.
	 *
	 * @param string              $uuid The uuid.
	 * @param array<string,mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = $this->createMock(originalClassName: ObjectEntity::class);
		$entity->method('getObject')->willReturn($data);
		$entity->method('getUuid')->willReturn($uuid);
		return $entity;
	}//end entity()
}//end class
