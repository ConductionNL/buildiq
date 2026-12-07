<?php

/**
 * Tests for RuleActionDispatcher's less-travelled branches.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\JobOwnerImpersonator;
use OCA\Buildiq\Service\RuleActionDispatcher;
use OCA\Buildiq\Service\RuleEngineService;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Pins notification defaults, object-op update and impersonation, start-workflow and call-rule-set.
 */
#[CoversClass(RuleActionDispatcher::class)]
#[UsesClass(ObjectRecord::class)]
final class RuleActionDispatcherBranchesCoverageTest extends TestCase
{
    private ObjectServiceInterface&MockObject $objects;
    private IManager&MockObject $notifications;
    private IUserSession&MockObject $session;
    private JobOwnerImpersonator&MockObject $impersonator;
    private ContainerInterface&MockObject $container;
    private LoggerInterface&MockObject $logger;

    /**
     * Wire mocked boundaries.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->objects       = $this->createMock(ObjectServiceInterface::class);
        $this->notifications = $this->createMock(IManager::class);
        $this->session       = $this->createMock(IUserSession::class);
        $this->impersonator  = $this->createMock(JobOwnerImpersonator::class);
        $this->container     = $this->createMock(ContainerInterface::class);
        $this->logger        = $this->createMock(LoggerInterface::class);
    }

    /**
     * The dispatcher under test.
     *
     * @return RuleActionDispatcher
     */
    private function dispatcher(): RuleActionDispatcher
    {
        return new RuleActionDispatcher(
            objectService: $this->objects,
            notificationManager: $this->notifications,
            httpClientService: $this->createMock(IClientService::class),
            userSession: $this->session,
            ownerImpersonator: $this->impersonator,
            container: $this->container,
            logger: $this->logger,
        );
    }

    /**
     * An empty subject falls back to the default; recipientUids join recipientUid, deduplicated and filtered.
     *
     * @return void
     */
    public function testNotificationDefaultSubjectAndRecipientList(): void
    {
        $users = [];
        $subjects = [];
        $objects = [];
        $notification = $this->createMock(INotification::class);
        $notification->method('setApp')->willReturnSelf();
        $notification->method('setDateTime')->willReturnSelf();
        $notification->method('setUser')->willReturnCallback(function (string $uid) use (&$users, $notification) {
            $users[] = $uid;
            return $notification;
        });
        $notification->method('setObject')->willReturnCallback(function (string $type, string $id) use (&$objects, $notification) {
            $objects[] = [$type, $id];
            return $notification;
        });
        $notification->method('setSubject')->willReturnCallback(function (string $s, array $p) use (&$subjects, $notification) {
            $subjects[] = [$s, $p];
            return $notification;
        });
        $this->notifications->method('createNotification')->willReturn($notification);
        $this->notifications->expects($this->exactly(3))->method('notify');

        $sent = ($this->dispatcher())(
            'send-notification',
            ['subject' => '', 'recipientUid' => 'ann', 'recipientUids' => ['bob', '', 7, 'ann', 'cid'], 'objectId' => 'o-1'],
            []
        );

        self::assertSame(3, $sent);
        self::assertSame(['ann', 'bob', 'cid'], $users);
        self::assertSame(['automation-action', ['subject' => 'Automation notification']], $subjects[0]);
        self::assertSame(['automation', 'o-1'], $objects[0]);
    }

    /**
     * object-op without a schema is skipped with a warning.
     *
     * @return void
     */
    public function testObjectOpWithoutSchemaIsSkipped(): void
    {
        $this->objects->expects($this->never())->method('saveObject');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('missing "schema"'));

        self::assertNull(($this->dispatcher())('object-op', ['operation' => 'create'], []));
    }

    /**
     * object-op update with a signed-in user saves directly with the uuid.
     *
     * @return void
     */
    public function testObjectOpUpdateWithUserSavesWithUuid(): void
    {
        $this->session->method('getUser')->willReturn($this->createMock(IUser::class));
        $this->impersonator->expects($this->never())->method('runAsOwner');
        $this->objects->expects($this->once())->method('saveObject')->with(
            ['title' => 't'],
            $this->callback(static fn (ObjectSaveOptions $o): bool => $o->uuid === 'obj-1' && $o->target->register === 'reg' && $o->target->schema === 'permit')
        )->willReturn(self::entity(uuid: 'obj-1', data: ['title' => 't']));

        $result = ($this->dispatcher())(
            'object-op',
            ['schema' => 'permit', 'register' => 'reg', 'operation' => 'update', 'id' => 'obj-1', 'object' => ['title' => 't']],
            []
        );

        self::assertSame('t', $result['title']);
    }

    /**
     * Without a signed-in user an object-op with an id runs as the object's owner.
     *
     * @return void
     */
    public function testObjectOpWithoutUserRunsAsOwner(): void
    {
        $this->session->method('getUser')->willReturn(null);
        $this->objects->expects($this->once())->method('saveObject')->with(
            [],
            $this->callback(static fn (ObjectSaveOptions $o): bool => $o->uuid === null && $o->target->register === 'buildiq')
        )->willReturn(self::entity(uuid: 'x', data: ['title' => 'owned']));
        $this->impersonator->expects($this->once())->method('runAsOwner')->willReturnCallback(
            static function (string $objectId, callable $work): mixed {
                self::assertSame('obj-9', $objectId);
                return $work();
            }
        );

        $result = ($this->dispatcher())('object-op', ['schema' => 'permit', 'id' => 'obj-9', 'object' => 'not-an-array'], []);

        self::assertSame('owned', $result['title']);
    }

    /**
     * A saved object entity.
     *
     * @param string              $uuid The uuid.
     * @param array<string,mixed> $data The object data.
     *
     * @return ObjectEntity
     */
    private static function entity(string $uuid, array $data): ObjectEntity
    {
        $entity = new ObjectEntity();
        $entity->setUuid($uuid);
        $entity->setObject($data);
        return $entity;
    }

    /**
     * start-workflow is logged as a no-op with the workflow id.
     *
     * @return void
     */
    public function testStartWorkflowIsLoggedNoOp(): void
    {
        $this->logger->expects($this->once())->method('info')->with(
            $this->stringContains('start-workflow'),
            ['workflowId' => 'wf-1']
        );

        self::assertNull(($this->dispatcher())('start-workflow', ['workflowId' => 'wf-1'], []));
    }

    /**
     * call-rule-set without a slug is skipped.
     *
     * @return void
     */
    public function testCallRuleSetWithoutSlugIsSkipped(): void
    {
        $this->container->expects($this->never())->method('has');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('missing "ruleSetSlug"'));

        self::assertNull(($this->dispatcher())('call-rule-set', [], []));
    }

    /**
     * call-rule-set without a resolvable engine is skipped.
     *
     * @return void
     */
    public function testCallRuleSetWithoutEngineIsSkipped(): void
    {
        $this->container->method('has')->with(RuleEngineService::class)->willReturn(false);
        $this->container->expects($this->never())->method('get');
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains('could not resolve RuleEngineService'));

        self::assertNull(($this->dispatcher())('call-rule-set', ['ruleSetSlug' => 'rs'], []));
    }

    /**
     * call-rule-set evaluates the nested rule set with the payload.
     *
     * @return void
     */
    public function testCallRuleSetEvaluatesNestedSet(): void
    {
        $engine = $this->createMock(RuleEngineService::class);
        $engine->expects($this->once())->method('evaluate')->with('rs', ['a' => 1])->willReturn(['ok' => true]);
        $this->container->method('has')->willReturn(true);
        $this->container->method('get')->with(RuleEngineService::class)->willReturn($engine);

        self::assertSame(['ok' => true], ($this->dispatcher())('call-rule-set', ['ruleSetSlug' => 'rs'], ['a' => 1]));
    }
}
