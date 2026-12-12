<?php

/**
 * Tests for the change history endpoint's refusal and failure paths.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ApplicationHistoryController;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\AppChangeHistory;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\AuditTrailMapper;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the 404, 503 and 500 answers of the change history endpoint.
 */
#[CoversClass(ApplicationHistoryController::class)]
#[UsesClass(AppChangeHistory::class)]
#[UsesClass(ObjectRecord::class)]
final class ApplicationHistoryControllerErrorsCoverageTest extends TestCase
{
    /**
     * Permissions the resolver was asked with.
     *
     * @var array<int,mixed>
     */
    private array $asked = [];

    /**
     * An unknown app is 404 and the resolver is never asked.
     *
     * @return void
     */
    public function testUnknownAppIsNotFound(): void
    {
        $response = $this->controller(application: null)->index(appSlug: 'permits');

        self::assertSame([404, ['error' => 'not_found']], [$response->getStatus(), $response->getData()]);
        self::assertSame([], $this->asked);
    }

    /**
     * A non-array permissions value is read as no permissions; the caller is then refused.
     *
     * @return void
     */
    public function testNonArrayPermissionsAreReadAsEmpty(): void
    {
        $response = $this->controller(application: ['id' => 'a', 'permissions' => 'owners'], allow: false)->index(appSlug: 'permits');

        self::assertSame([403, ['error' => 'buildiq.rbac.no_role']], [$response->getStatus(), $response->getData()]);
        self::assertSame([[]], $this->asked);
    }

    /**
     * When the versions cannot be read the app answers 404.
     *
     * @return void
     */
    public function testUnreadableVersionsAreNotFound(): void
    {
        $response = $this->controller(application: ['id' => 'a', 'permissions' => ['owners' => ['user:olaf']]], versionsFail: true)->index(appSlug: 'permits');

        self::assertSame([404, ['error' => 'not_found']], [$response->getStatus(), $response->getData()]);
        self::assertSame([['owners' => ['user:olaf']]], $this->asked);
    }

    /**
     * Without OpenRegister's audit trail the endpoint answers 503.
     *
     * @return void
     */
    public function testMissingAuditTrailIsUnavailable(): void
    {
        $response = $this->controller(application: ['id' => 'a'], withTrail: false)->index(appSlug: 'permits');

        self::assertSame([503, ['error' => 'audit_unavailable']], [$response->getStatus(), $response->getData()]);
    }

    /**
     * An exception while reading is logged and answered 500.
     *
     * @return void
     */
    public function testFailureIsLoggedAndInternalError(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->stringContains('could not be read'),
            $this->callback(static fn (array $ctx): bool => $ctx['slug'] === 'permits' && $ctx['message'] === 'boom' && $ctx['exception'] instanceof RuntimeException)
        );

        $response = $this->controller(application: ['id' => 'a'], throw: true, logger: $logger)->index(appSlug: 'permits');

        self::assertSame([500, ['error' => 'internal_error']], [$response->getStatus(), $response->getData()]);
    }

    /**
     * Build the controller over a real AppChangeHistory with doubles beneath it.
     *
     * @param array<string,mixed>|null $application  The app the slug resolves to.
     * @param bool                     $allow        Whether the caller holds a role.
     * @param bool                     $versionsFail Whether the version schema cannot be resolved.
     * @param bool                     $withTrail    Whether the audit trail is available.
     * @param bool                     $throw        Whether the object search throws.
     * @param LoggerInterface|null     $logger       The logger.
     *
     * @return ApplicationHistoryController
     */
    private function controller(
        ?array $application,
        bool $allow=true,
        bool $versionsFail=false,
        bool $withTrail=true,
        bool $throw=false,
        ?LoggerInterface $logger=null,
    ): ApplicationHistoryController {
        $objects = $this->createMock(ObjectServiceInterface::class);
        $objects->method('searchObjects')->willReturnCallback(
            static function (array $query) use ($application, $throw): array {
                if ($throw === true) {
                    throw new RuntimeException('boom');
                }

                if (isset($query['slug']) === true) {
                    return $application === null ? [] : [$application];
                }

                return [];
            }
        );

        $register = new Register();
        $register->setId(1);
        $registers = $this->createMock(RegisterMapper::class);
        $registers->method('find')->willReturn($register);
        $schemas = $this->createMock(SchemaMapper::class);
        $schemas->method('find')->willReturnCallback(
            static function (string $slug) use ($versionsFail): Schema {
                if ($versionsFail === true && $slug !== 'built-app') {
                    throw new RuntimeException('no schema');
                }

                $schema = new Schema();
                $schema->setId(2);
                return $schema;
            }
        );

        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('olaf');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($user);

        $resolver = $this->createMock(PermissionResolverInterface::class);
        $resolver->method('seesApplication')->willReturn(true);
        $resolver->method('resolveUserGroups')->willReturn([]);
        $resolver->method('matchesCaller')->willReturnCallback(
            function (array $permissions) use ($allow): bool {
                $this->asked[] = $permissions;
                return $allow;
            }
        );

        $trails = null;
        if ($withTrail === true) {
            $trails = $this->createMock(AuditTrailMapper::class);
        }

        return new ApplicationHistoryController(
            request: $this->createMock(IRequest::class),
            userSession: $session,
            permissionResolver: $resolver,
            history: new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas, trails: $trails),
            logger: ($logger ?? $this->createMock(LoggerInterface::class)),
        );
    }
}
