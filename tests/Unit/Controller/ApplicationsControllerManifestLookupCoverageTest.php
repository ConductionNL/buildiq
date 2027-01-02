<?php

/**
 * Tests for ApplicationsController's slug lookup, manifest and diff edge paths.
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
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\ManifestResolverService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RegisterStore;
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
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Pins the route disambiguation, the inconsistent-state and no-manifest answers,
 * the anonymous refusal, and the diff's miss and failure answers.
 */
#[CoversClass(\OCA\Buildiq\Controller\ApplicationsController::class)]
#[UsesClass(\OCA\Buildiq\Service\Offline\OfflineSupport::class)]
#[UsesClass(\OCA\Buildiq\Service\RegisterStore::class)]
#[UsesClass(\OCA\Buildiq\Service\CallerContext::class)]
#[UsesClass(\OCA\Buildiq\Service\PermissionResolver::class)]
#[UsesClass(\OCA\Buildiq\Service\AppOrganisationGuard::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
#[UsesClass(\OCA\Buildiq\Service\PageCodeGuard::class)]
#[UsesClass(\OCA\Buildiq\Service\Icon\SvgRasteriser::class)]
#[UsesClass(\OCA\Buildiq\Service\Offline\OfflineWorkerScript::class)]
final class ApplicationsControllerManifestLookupCoverageTest extends TestCase
{
    private const ROUTE_SCHEMA = 11;
    private const APP_SCHEMA = 12;
    private const VERSION_SCHEMA = 13;

    private ObjectServiceInterface&MockObject $objects;
    private ManifestResolverService&MockObject $resolver;
    private LoggerInterface&MockObject $logger;
    private IUserSession&MockObject $session;
    private IGroupManager&MockObject $groups;

    /**
     * Whether the Application schema resolves.
     *
     * @var bool
     */
    private bool $appSchemaResolves = true;

    /**
     * Wire the doubles.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->objects  = $this->createMock(ObjectServiceInterface::class);
        $this->resolver = $this->createMock(ManifestResolverService::class);
        $this->logger   = $this->createMock(LoggerInterface::class);
        $this->groups   = $this->createMock(IGroupManager::class);
        $this->groups->method('getUserGroups')->willReturn([]);
        $this->groups->method('isInGroup')->willReturn(false);
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn('bob');
        $this->session = $this->createMock(IUserSession::class);
        $this->session->method('getUser')->willReturn($user);
    }

    /**
     * The controller under test.
     *
     * @param IUserSession|null $session A session to use instead of bob's.
     *
     * @return ApplicationsController
     */
    private function controller(?IUserSession $session=null): ApplicationsController
    {
        $register = new Register();
        $register->setId(1);
        $registers = $this->createMock(RegisterMapper::class);
        $registers->method('find')->willReturn($register);
        $schemas = $this->createMock(SchemaMapper::class);
        $schemas->method('find')->willReturnCallback(
            function (...$args): Schema {
                $slug = (string)($args['id'] ?? $args[0]);
                $ids = ['built-app-route' => self::ROUTE_SCHEMA, 'built-app' => self::APP_SCHEMA, 'applicationVersion' => self::VERSION_SCHEMA];
                if ($slug === 'built-app' && $this->appSchemaResolves === false) {
                    throw new RuntimeException('no app schema');
                }

                $schema = new Schema();
                $schema->setId($ids[$slug] ?? 99);
                return $schema;
            }
        );

        $session = ($session ?? $this->session);
        return new ApplicationsController(
            request: $this->createMock(IRequest::class),
            logger: $this->logger,
            store: new RegisterStore(objectService: $this->objects, registerMapper: $registers, schemaMapper: $schemas, auditTrailMapper: null),
            caller: new CallerContext(userSession: $session, groupManager: $this->groups, permissionResolver: new PermissionResolver($this->groups, $this->logger)),
            manifestResolver: $this->resolver,
            channelApplier: $this->createMock(AppChannelApplier::class),
        );
    }

    /**
     * An entity serialising to the payload.
     *
     * @param array<string, mixed> $payload The payload.
     *
     * @return ObjectEntity
     */
    private static function entity(array $payload): ObjectEntity
    {
        $entity = new class() extends ObjectEntity {
            /**
             * The payload.
             *
             * @var array<string, mixed>
             */
            public array $payload = [];

            /**
             * The payload.
             *
             * @return array<string, mixed>
             */
            public function jsonSerialize(): array
            {
                return $this->payload;
            }
        };
        $entity->payload = $payload;
        return $entity;
    }

    /**
     * An app bob owns.
     *
     * @param string               $uuid  The uuid.
     * @param array<string, mixed> $extra Extra fields.
     *
     * @return array<string, mixed>
     */
    private static function app(string $uuid, array $extra=[]): array
    {
        return $extra + ['id' => $uuid, 'slug' => 'permits', 'permissions' => ['owners' => ['user:bob']]];
    }

    /**
     * Answer route and Application searches.
     *
     * @param array<int, mixed> $routes The route rows.
     * @param array<int, mixed> $apps   The Application rows.
     * @param array<int, mixed> $versions The version rows.
     *
     * @return void
     */
    private function searches(array $routes, array $apps, array $versions=[]): void
    {
        $this->objects->method('searchObjects')->willReturnCallback(
            static function (array $query) use ($routes, $apps, $versions): array {
                return match ($query['@self']['schema'] ?? null) {
                    self::ROUTE_SCHEMA => $routes,
                    self::APP_SCHEMA => $apps,
                    self::VERSION_SCHEMA => $versions,
                    default => [],
                };
            }
        );
    }

    /**
     * Answer finds of Applications by uuid; versions are not found.
     *
     * @param array<string, array<string, mixed>> $apps    Apps by uuid.
     * @param array<int, string>                  $asked   OUT: the uuids asked for.
     *
     * @return void
     */
    private function finds(array $apps, array &$asked=[]): void
    {
        $this->objects->method('find')->willReturnCallback(
            static function (int|string $id) use ($apps, &$asked): ?ObjectEntity {
                $asked[] = (string)$id;
                if (isset($apps[(string)$id]) === true) {
                    return self::entity(payload: $apps[(string)$id]);
                }

                throw new RuntimeException('Object not found');
            }
        );
    }

    /**
     * With two routes, the one pointing at the live Application wins.
     *
     * @return void
     */
    public function testTwoRoutesPickTheLiveApplication(): void
    {
        $this->searches(
            routes: [['slug' => 'permits', 'applicationUuid' => 'old'], ['slug' => 'permits', 'applicationUuid' => 'live']],
            apps: [['slug' => 'other', 'id' => 'x'], ['slug' => 'permits', 'uuid' => 'live']]
        );
        $asked = [];
        $this->finds(apps: ['live' => self::app(uuid: 'live')], asked: $asked);
        $this->resolver->method('resolveServed')->willReturn(['version' => '1', 'pages' => []]);

        $response = $this->controller()->getManifest(slug: 'permits');

        self::assertSame(200, $response->getStatus());
        self::assertSame(['live'], $asked);
    }

    /**
     * With two routes and no live Application among them, the live Application's uuid is used.
     *
     * @return void
     */
    public function testTwoStaleRoutesFallBackToTheLiveApplication(): void
    {
        $this->searches(
            routes: [['applicationUuid' => 'old-1'], ['applicationUuid' => 'old-2']],
            apps: [['slug' => 'permits', '@self' => ['id' => 'live']]]
        );
        $asked = [];
        $this->finds(apps: ['live' => self::app(uuid: 'live')], asked: $asked);
        $this->resolver->method('resolveServed')->willReturn(['version' => '1', 'pages' => []]);

        self::assertSame(200, $this->controller()->getManifest(slug: 'permits')->getStatus());
        self::assertSame(['live'], $asked);
    }

    /**
     * With two routes and no resolvable Application schema, the first route is used.
     *
     * @return void
     */
    public function testTwoRoutesWithoutAppSchemaUseTheFirst(): void
    {
        $this->appSchemaResolves = false;
        $this->searches(routes: [['applicationUuid' => 'first'], ['applicationUuid' => 'second']], apps: []);
        $asked = [];
        $this->finds(apps: ['first' => self::app(uuid: 'first')], asked: $asked);
        $this->resolver->method('resolveServed')->willReturn(['version' => '1', 'pages' => []]);

        self::assertSame(200, $this->controller()->getManifest(slug: 'permits')->getStatus());
        self::assertSame(['first'], $asked);
    }

    /**
     * A route pointing at an Application find() answers null for is 500 inconsistent_state.
     *
     * @return void
     */
    public function testRouteToAMissingApplicationIsInconsistent(): void
    {
        $this->searches(routes: [['applicationUuid' => 'gone']], apps: []);
        $this->objects->method('find')->willReturn(null);
        $this->logger->expects($this->once())->method('warning')->with('Buildiq: Application gone (for slug permits) not found');

        $response = $this->controller()->getManifest(slug: 'permits');

        self::assertSame(500, $response->getStatus());
        self::assertSame(['error' => 'inconsistent_state', 'message' => 'Route points to an Application that does not exist'], $response->getData());
    }

    /**
     * Serve the Application named "Pet Store" with a stored manifest, passing it through the caller filter unchanged.
     *
     * @param array<string, mixed> $stored The manifest blob the resolver returns.
     *
     * @return array<string, mixed> The manifest body of the 200 response.
     */
    private function servedManifestOfPetStore(array $stored): array
    {
        $this->searches(routes: [['applicationUuid' => 'a1']], apps: []);
        $this->finds(apps: ['a1' => self::app(uuid: 'a1', extra: ['name' => 'Pet Store'])]);
        $this->resolver->method('resolveServed')->willReturn($stored);
        $this->resolver->method('filterManifestForCaller')->willReturnCallback(
            static fn (array $manifest): array => $manifest
        );

        $response = $this->controller()->getManifest(slug: 'permits');

        self::assertSame(200, $response->getStatus());
        self::assertIsArray($response->getData());

        return $response->getData();
    }

    /**
     * The response's top-level name is the Application's display name, not the stale slug in the stored blob.
     *
     * @return void
     *
     * @spec openspec/specs/openbuild-runtime/spec.md#scenario-manifest-name-always-reflects-the-applications-authoritative-display-name
     */
    public function testAStaleManifestNameIsReplacedByTheApplicationName(): void
    {
        $body = $this->servedManifestOfPetStore(stored: ['version' => '1', 'name' => 'pet-store', 'pages' => []]);

        self::assertSame('Pet Store', $body['name']);
    }

    /**
     * A stored manifest with no name at all still answers with the Application's display name.
     *
     * @return void
     *
     * @spec openspec/specs/openbuild-runtime/spec.md#scenario-manifest-name-always-reflects-the-applications-authoritative-display-name
     */
    public function testAManifestWithoutANameGetsTheApplicationName(): void
    {
        $body = $this->servedManifestOfPetStore(stored: ['version' => '1', 'pages' => []]);

        self::assertSame('Pet Store', $body['name']);
    }

    /**
     * A stored name that already equals the Application's name is left as it is.
     *
     * @return void
     *
     * @spec openspec/specs/openbuild-runtime/spec.md#scenario-manifest-name-matches-an-already-consistent-manifest-blob
     */
    public function testAnAlreadyConsistentManifestNameIsUnchanged(): void
    {
        $body = $this->servedManifestOfPetStore(stored: ['version' => '1', 'name' => 'Pet Store', 'pages' => []]);

        self::assertSame('Pet Store', $body['name']);
        self::assertSame('1', $body['version']);
    }

    /**
     * An Application with no route entry resolves by its own slug: the owner gets 200 with the
     * production manifest, and only the Application whose slug matches exactly is read.
     *
     * @return void
     *
     * @spec openspec/specs/openbuild-runtime/spec.md#scenario-an-app-without-a-route-entry-still-resolves
     */
    public function testAnAppWithoutARouteEntryResolvesBySlug(): void
    {
        $this->searches(
            routes: [],
            apps: [['slug' => 'hello-world-2', 'uuid' => 'other'], ['slug' => 'hello-world', 'uuid' => 'a1']]
        );
        $asked = [];
        $this->finds(apps: ['a1' => self::app(uuid: 'a1', extra: ['slug' => 'hello-world'])], asked: $asked);
        $this->resolver->method('resolveServed')->willReturn(['version' => '1', 'pages' => []]);

        $response = $this->controller()->getManifest(slug: 'hello-world');

        self::assertSame(200, $response->getStatus());
        self::assertSame(['a1'], $asked);
        self::assertIsArray($response->getData());
        self::assertArrayHasKey('runtime', $response->getData());
    }

    /**
     * A permitted app with no resolvable and no stored manifest is 404 no_manifest.
     *
     * @return void
     */
    public function testNoManifestIsNotFound(): void
    {
        $this->searches(routes: [['applicationUuid' => 'a1']], apps: []);
        $this->finds(apps: ['a1' => self::app(uuid: 'a1')]);
        $this->resolver->method('resolveServed')->willReturn(null);
        $this->logger->expects($this->once())->method('warning')->with('Buildiq: Application a1 has no resolvable manifest');

        $response = $this->controller()->getManifest(slug: 'permits');

        self::assertSame(404, $response->getStatus());
        self::assertSame(['error' => 'no_manifest', 'message' => 'Application has no manifest'], $response->getData());
    }

    /**
     * A slug with no route and no Application of that name is a 404 with a JSON error
     * body, and no manifest is resolved.
     *
     * @return void
     *
     * @spec openspec/specs/openbuild-runtime/spec.md#scenario-unknown-slug-returns-404
     */
    public function testAnUnknownSlugIsNotFound(): void
    {
        $this->searches(routes: [], apps: []);
        $this->resolver->expects($this->never())->method('resolveServed');

        $response = $this->controller()->getManifest(slug: 'no-such-app');

        self::assertSame(404, $response->getStatus());
        self::assertIsArray($response->getData());
        self::assertArrayHasKey('error', $response->getData());
        self::assertNotSame('', (string)$response->getData()['error']);
    }

    /**
     * Without a signed-in user the manifest is refused 403.
     *
     * @return void
     */
    public function testAnonymousCallerIsForbidden(): void
    {
        $this->searches(routes: [['applicationUuid' => 'a1']], apps: []);
        $this->finds(apps: ['a1' => self::app(uuid: 'a1', extra: ['manifest' => ['version' => '1', 'pages' => []]])]);
        $this->resolver->expects($this->never())->method('resolveServed');
        $anonymous = $this->createMock(IUserSession::class);
        $anonymous->method('getUser')->willReturn(null);

        $response = $this->controller(session: $anonymous)->getManifest(slug: 'permits');

        self::assertSame(403, $response->getStatus());
        self::assertSame(['error' => 'forbidden', 'code' => 'buildiq.rbac.no_role'], $response->getData());
    }

    /**
     * A signed-in user the Application's permissions do not admit is refused 403 before either
     * resolution branch runs, and the answer carries no manifest.
     *
     * @return void
     *
     * @spec openspec/specs/openbuild-runtime/spec.md#scenario-the-permissions-gate-answers-before-any-manifest-is-emitted
     */
    public function testAUserTheApplicationDoesNotAdmitGetsNoManifest(): void
    {
        $this->searches(routes: [['applicationUuid' => 'a1']], apps: []);
        $this->finds(apps: ['a1' => self::app(uuid: 'a1', extra: ['manifest' => ['version' => '1', 'pages' => [['id' => 'secret']]]])]);
        $this->resolver->expects($this->never())->method('resolveServed');
        $stranger = $this->createMock(IUser::class);
        $stranger->method('getUID')->willReturn('eve');
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($stranger);

        $response = $this->controller(session: $session)->getManifest(slug: 'permits');

        self::assertSame(403, $response->getStatus());
        self::assertStringNotContainsString('secret', (string)json_encode($response->getData()));
        self::assertArrayNotHasKey('pages', (array)$response->getData());
    }

    /**
     * A diff token that does not resolve (lookup throws) is a 404 naming it.
     *
     * @return void
     */
    public function testDiffWithAThrowingVersionLookupIsNotFound(): void
    {
        $this->logger->expects($this->once())->method('debug')->with(
            'Buildiq: diff token {token} did not resolve to an ApplicationVersion: {message}',
            $this->callback(static fn (array $ctx): bool => $ctx['token'] === 'v9' && $ctx['message'] === 'version index down')
        );

        $controller = $this->controllerWithThrowingVersionSearch();
        $response = $controller->diffVersions(slug: 'permits', from: 'v9', to: 'draft');

        self::assertSame(404, $response->getStatus());
        self::assertSame(['error' => 'not_found', 'message' => 'from version not found: v9'], $response->getData());
    }

    /**
     * The draft side of a diff falls back to the production version's served manifest.
     *
     * @return void
     */
    public function testDraftFallsBackToTheProductionVersionManifest(): void
    {
        $this->searches(routes: [['applicationUuid' => 'a1']], apps: []);
        $prod = ['id' => 'v-prod', 'application' => 'a1', 'semver' => '1.0.0', 'manifest' => ['version' => '1', 'pages' => ['p']]];
        $this->objects->method('find')->willReturnCallback(
            static function (int|string $id) use ($prod): ObjectEntity {
                return match ((string)$id) {
                    'a1' => self::entity(payload: self::app(uuid: 'a1', extra: ['productionVersion' => 'v-prod', 'version' => '0.9'])),
                    'v-prod' => self::entity(payload: $prod),
                };
            }
        );
        $this->resolver->method('servedManifest')->willReturn(null);

        $response = $this->controller()->diffVersions(slug: 'permits', from: 'v-prod', to: 'draft');

        self::assertSame(200, $response->getStatus());
        $data = $response->getData();
        self::assertSame(['version' => '1', 'pages' => ['p']], $data['to']['manifest']);
        self::assertSame('0.9', $data['to']['version']);
        self::assertSame('1.0.0', $data['from']['semver']);
    }

    /**
     * An unexpected failure while diffing is logged and answered 500.
     *
     * @return void
     */
    public function testDiffFailureIsInternalError(): void
    {
        $this->searches(routes: [['applicationUuid' => 'a1']], apps: []);
        $this->objects->method('find')->willReturnCallback(
            static fn (int|string $id): ObjectEntity => (string)$id === 'a1'
                ? self::entity(payload: self::app(uuid: 'a1'))
                : self::entity(payload: ['id' => 'v1', 'application' => 'a1'])
        );
        $this->resolver->method('servedManifest')->willThrowException(new RuntimeException('merge exploded'));
        $this->logger->expects($this->once())->method('error')->with(
            'Buildiq: diffVersions failed for slug permits: merge exploded',
            $this->anything()
        );

        $response = $this->controller()->diffVersions(slug: 'permits', from: 'v1', to: 'draft');

        self::assertSame(500, $response->getStatus());
        self::assertSame(['error' => 'internal_error', 'message' => 'Failed to resolve diff'], $response->getData());
    }

    /**
     * A controller whose version-by-slug search throws.
     *
     * @return ApplicationsController
     */
    private function controllerWithThrowingVersionSearch(): ApplicationsController
    {
        $objects = $this->createMock(ObjectServiceInterface::class);
        $objects->method('searchObjects')->willReturnCallback(
            static function (array $query): array {
                if (($query['@self']['schema'] ?? null) === self::VERSION_SCHEMA) {
                    throw new RuntimeException('version index down');
                }

                return (($query['@self']['schema'] ?? null) === self::ROUTE_SCHEMA) ? [['applicationUuid' => 'a1']] : [];
            }
        );
        $objects->method('find')->willReturnCallback(
            static function (int|string $id): ObjectEntity {
                if ((string)$id === 'a1') {
                    return self::entity(payload: self::app(uuid: 'a1'));
                }

                throw new RuntimeException('Object not found');
            }
        );
        $this->objects = $objects;
        return $this->controller();
    }
}
