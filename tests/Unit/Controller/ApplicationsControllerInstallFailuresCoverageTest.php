<?php

/**
 * Tests for ApplicationsController's template install seam: failures and register reuse.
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

use OCA\Buildiq\Controller\ApplicationsController;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\ManifestResolverService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\TemplateInstall;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the 503/500 answers of the install seam and how an existing per-app register is reused.
 */
#[CoversClass(\OCA\Buildiq\Controller\ApplicationsController::class)]
#[UsesClass(\OCA\Buildiq\Service\Offline\OfflineSupport::class)]
#[UsesClass(\OCA\Buildiq\Service\RegisterStore::class)]
#[UsesClass(\OCA\Buildiq\Service\CallerContext::class)]
#[UsesClass(\OCA\Buildiq\Service\PermissionResolver::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
#[UsesClass(\OCA\Buildiq\Support\PageRegisterBinding::class)]
#[UsesClass(\OCA\Buildiq\Service\SchemaExportFlag::class)]
#[UsesClass(\OCA\Buildiq\Service\PageCodeGuard::class)]
#[UsesClass(\OCA\Buildiq\Service\Icon\SvgRasteriser::class)]
#[UsesClass(\OCA\Buildiq\Service\Offline\OfflineWorkerScript::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\RepoSource::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\LocalApplicationRef::class)]
#[UsesClass(\OCA\Buildiq\Service\TemplateInstall::class)]
final class ApplicationsControllerInstallFailuresCoverageTest extends TestCase
{
    private LoggerInterface&MockObject $logger;
    private ObjectServiceInterface&MockObject $objects;
    private RegisterMapper&MockObject $registers;
    private SchemaMapper&MockObject $schemas;
    private IUserSession&MockObject $session;
    private IRequest&MockObject $request;
    private IGroupManager&MockObject $groups;
    private AppChannelApplier&MockObject $channels;

    /**
     * Registers the mapper finds by slug; anything else throws.
     *
     * @var array<string, Register>
     */
    private array $knownRegisters = [];

    /**
     * Whether the shared schemas resolve.
     *
     * @var bool
     */
    private bool $schemasResolve = true;

    /**
     * Wire the doubles.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->logger   = $this->createMock(LoggerInterface::class);
        $this->objects  = $this->createMock(ObjectServiceInterface::class);
        $this->registers = $this->createMock(RegisterMapper::class);
        $this->schemas  = $this->createMock(SchemaMapper::class);
        $this->session  = $this->createMock(IUserSession::class);
        $this->request  = $this->createMock(IRequest::class);
        $this->groups   = $this->createMock(IGroupManager::class);
        $this->channels = $this->createMock(AppChannelApplier::class);

        $this->knownRegisters = [ApplicationVersionServiceInterface::REGISTER_SLUG => self::register(id: 926, slug: 'buildiq')];
        $this->registers->method('find')->willReturnCallback(
            function (...$args): Register {
                $slug = (string)($args['id'] ?? $args[0]);
                if (isset($this->knownRegisters[$slug]) === true) {
                    return $this->knownRegisters[$slug];
                }

                throw new RuntimeException('register not found: ' . $slug);
            }
        );
        $this->schemas->method('find')->willReturnCallback(
            function (...$args): Schema {
                if ($this->schemasResolve === false) {
                    throw new RuntimeException('no schema');
                }

                $schema = new Schema();
                $schema->setId(((string)($args['id'] ?? $args[0])) === 'built-app' ? 1636 : 1635);
                return $schema;
            }
        );
        $this->channels->method('apply')->willReturn([]);
    }

    /**
     * A Register with an id and slug.
     *
     * @param int    $id   The id.
     * @param string $slug The slug.
     *
     * @return Register
     */
    private static function register(int $id, string $slug): Register
    {
        $register = new Register();
        $register->setId($id);
        $register->setSlug($slug);
        return $register;
    }

    /**
     * Answer every companion-schema clone with schema 77.
     *
     * @return void
     */
    private function schemaStub(): void
    {
        $this->schemas->method('createFromArray')->willReturnCallback(
            static function (array $object): Schema {
                $schema = new Schema();
                $schema->setId(77);
                return $schema;
            }
        );
    }

    /**
     * The controller under test.
     *
     * @return ApplicationsController
     */
    private function controller(): ApplicationsController
    {
        return new ApplicationsController(
            request: $this->request,
            logger: $this->logger,
            store: new RegisterStore(objectService: $this->objects, registerMapper: $this->registers, schemaMapper: $this->schemas, auditTrailMapper: null),
            caller: new CallerContext(userSession: $this->session, groupManager: $this->groups, permissionResolver: new PermissionResolver($this->groups, $this->logger)),
            manifestResolver: $this->createMock(ManifestResolverService::class),
            channelApplier: $this->channels,
        );
    }

    /**
     * An entity whose jsonSerialize answers the payload.
     *
     * @param array<string, mixed> $payload The payload.
     *
     * @return ObjectEntity
     */
    private function entity(array $payload): ObjectEntity
    {
        $entity = $this->createMock(ObjectEntity::class);
        $entity->method('jsonSerialize')->willReturn($payload);
        return $entity;
    }

    /**
     * A template with one companion schema without a version.
     *
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return [
            'slug' => 'tpl',
            'manifest' => ['version' => '1', 'pages' => [['config' => ['schema' => 'permit']]]],
            'companionSchemas' => [['slug' => 'permit', 'title' => 'Permit'], 'not-a-schema', ['title' => 'no slug']],
        ];
    }

    /**
     * Unresolvable shared register/schemas answer 503, logged, from the install seam.
     *
     * @return void
     */
    public function testInstallWithoutSharedContextIsNotConfigured(): void
    {
        $this->schemasResolve = false;
        $this->logger->expects($this->once())->method('error')->with('Buildiq: register/schema resolution failed', ['exception' => 'no schema']);
        $this->objects->expects($this->never())->method('saveObject');

        $result = $this->controller()->installFromTemplateArray(install: new TemplateInstall(template: self::template(), name: 'N', newSlug: 'my-app'), ownerUid: 'alice');

        self::assertSame(
            ['status' => 503, 'data' => ['error' => 'not_configured', 'detail' => 'Buildiq register/schemas not initialised']],
            $result
        );
    }

    /**
     * createFromTemplate answers the same 503 when the shared context is missing.
     *
     * @return void
     */
    public function testCreateFromTemplateWithoutSharedContextIsNotConfigured(): void
    {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('alice');
        $this->session->method('getUser')->willReturn($user);
        $this->groups->method('isInGroup')->willReturn(true);
        $this->request->method('getParams')->willReturn(['name' => 'My app', 'slug' => 'my-app']);
        $this->schemasResolve = false;
        $this->objects->expects($this->never())->method('searchObjects');

        $response = $this->controller()->createFromTemplate(templateSlug: 'tpl');

        self::assertSame(503, $response->getStatus());
        self::assertSame(['error' => 'not_configured', 'detail' => 'Buildiq register/schemas not initialised'], $response->getData());
    }

    /**
     * A failing per-app register provisioning answers 500 clone_failed without saving the app.
     *
     * @return void
     */
    public function testRegisterProvisioningFailureIsCloneFailed(): void
    {
        $this->objects->method('searchObjects')->willReturn([]);
        $this->schemaStub();
        $this->registers->method('createFromArray')->willThrowException(new RuntimeException('db down'));
        $this->objects->expects($this->never())->method('saveObject');
        $this->logger->expects($this->once())->method('error')->with('Buildiq: companion-schema clone failed', ['exception' => 'db down']);

        $result = $this->controller()->installFromTemplateArray(install: new TemplateInstall(template: self::template(), name: 'N', newSlug: 'my-app'), ownerUid: 'alice');

        self::assertSame(
            ['status' => 500, 'data' => ['error' => 'clone_failed', 'detail' => 'Failed to provision per-app register/schemas']],
            $result
        );
    }

    /**
     * A failing Application save answers 500 with the save's message.
     *
     * @return void
     */
    public function testApplicationSaveFailureIsCloneFailed(): void
    {
        $this->objects->method('searchObjects')->willReturn([]);
        $this->registers->method('createFromArray')->willReturn(self::register(id: 2001, slug: 'buildiq-my-app'));
        $this->schemaStub();
        $this->objects->expects($this->once())->method('saveObject')->willThrowException(new RuntimeException('unique violated'));
        $this->logger->expects($this->once())->method('error')->with('Buildiq: application save failed', ['exception' => 'unique violated']);

        $result = $this->controller()->installFromTemplateArray(install: new TemplateInstall(template: self::template(), name: 'N', newSlug: 'my-app'), ownerUid: 'alice');

        self::assertSame(['status' => 500, 'data' => ['error' => 'clone_failed', 'detail' => 'unique violated']], $result);
    }

    /**
     * A failed slug lookup is logged and treated as no collision; companion schemas without a version get 0.1.0.
     *
     * @return void
     */
    public function testLookupFailureIsNoCollisionAndCompanionGetsDefaultVersion(): void
    {
        $this->objects->method('searchObjects')->willThrowException(new RuntimeException('index down'));
        $this->logger->expects($this->once())->method('warning')->with('Buildiq: lookup failed', ['exception' => 'index down']);
        $perApp = self::register(id: 2001, slug: 'buildiq-my-app');
        $this->registers->method('createFromArray')->willReturn($perApp);
        $this->registers->expects($this->once())->method('update')->with($perApp);
        $created = [];
        $this->schemas->expects($this->once())->method('createFromArray')->willReturnCallback(
            static function (array $object) use (&$created): Schema {
                $created[] = $object;
                $schema = new Schema();
                $schema->setId(55);
                return $schema;
            }
        );
        $this->objects->method('saveObject')->willReturnCallback(fn (array $object) => $this->entity($object + ['uuid' => 'u-1']));

        $result = $this->controller()->installFromTemplateArray(install: new TemplateInstall(template: self::template(), name: 'N', newSlug: 'my-app'), ownerUid: 'alice');

        self::assertSame(201, $result['status']);
        self::assertSame([55], $result['data']['companionSchemas']);
        self::assertSame('my-app-permit', $created[0]['slug']);
        self::assertSame('0.1.0', $created[0]['version']);
        self::assertSame([55], $perApp->getSchemas());
    }

    /**
     * A template without a companion-schema list clones no schemas and does not touch the register.
     *
     * @return void
     */
    public function testTemplateWithoutCompanionListClonesNoSchemas(): void
    {
        $this->objects->method('searchObjects')->willReturn([]);
        $this->registers->method('createFromArray')->willReturn(self::register(id: 2001, slug: 'buildiq-my-app'));
        $this->registers->expects($this->never())->method('update');
        $this->schemas->expects($this->never())->method('createFromArray');
        $this->objects->method('saveObject')->willReturnCallback(fn (array $object) => $this->entity($object + ['uuid' => 'u-1']));

        $result = $this->controller()->installFromTemplateArray(install: new TemplateInstall(template: ['companionSchemas' => 'x'], name: 'N', newSlug: 'my-app'), ownerUid: 'alice');

        self::assertSame(201, $result['status']);
        self::assertSame([], $result['data']['companionSchemas']);
    }

    /**
     * Existing legacy per-app registers: which are reused and which force an owner-namespaced one.
     *
     * @return array<string, array{0: Register, 1: string}>
     */
    public static function existingRegisters(): array
    {
        $ownedByAlice = new class extends Register {
            /**
             * The owner.
             *
             * @return string
             */
            public function getOwner(): string
            {
                return 'alice';
            }
        };
        $ownedByBobViaJson = new class extends Register {
            /**
             * The serialised register.
             *
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return ['@self' => ['owner' => 'bob']];
            }
        };
        $ownedByAliceViaJson = new class extends Register {
            /**
             * A non-string owner from the getter.
             *
             * @return null
             */
            public function getOwner(): ?string
            {
                return null;
            }

            /**
             * The serialised register.
             *
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return ['owner' => 'alice'];
            }
        };
        $noOwner = new class extends Register {
            /**
             * A serialisation without an owner.
             *
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return ['owner' => 5];
            }
        };

        return [
            'owned by caller (getter)'    => [$ownedByAlice, 'legacy'],
            'owned by caller (json)'      => [$ownedByAliceViaJson, 'legacy'],
            'no recorded owner'           => [$noOwner, 'legacy'],
            'owned by someone else (json)' => [$ownedByBobViaJson, 'namespaced'],
        ];
    }

    /**
     * The caller's (or an unowned) legacy register is reused; another user's forces a namespaced one.
     *
     * @param Register $existing The register at the legacy slug.
     * @param string   $expected `legacy` or `namespaced`.
     *
     * @return void
     */
    #[DataProvider('existingRegisters')]
    public function testExistingLegacyRegisterReuse(Register $existing, string $expected): void
    {
        $existing->setId(3000);
        $existing->setSlug('legacy');
        $legacySlug = ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . 'my-app';
        $this->knownRegisters[$legacySlug] = $existing;
        $this->objects->method('searchObjects')->willReturn([]);
        $this->objects->method('saveObject')->willReturnCallback(fn (array $object) => $this->entity($object + ['uuid' => 'u-1']));
        $this->schemaStub();

        $createdSlugs = [];
        $this->registers->method('createFromArray')->willReturnCallback(
            static function (array $data) use (&$createdSlugs): Register {
                $createdSlugs[] = $data['slug'];
                return self::register(id: 4000, slug: $data['slug']);
            }
        );

        $result = $this->controller()->installFromTemplateArray(install: new TemplateInstall(template: self::template(), name: 'N', newSlug: 'my-app'), ownerUid: 'alice');

        self::assertSame(201, $result['status']);
        if ($expected === 'legacy') {
            self::assertSame([], $createdSlugs);
            self::assertSame('legacy', $result['data']['register']);
            return;
        }

        $namespaced = ApplicationVersionServiceInterface::VERSION_REGISTER_PREFIX . 'alice-my-app';
        self::assertSame([$namespaced], $createdSlugs);
        self::assertSame($namespaced, $result['data']['register']);
    }
}
