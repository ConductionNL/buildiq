<?php

/**
 * Buildiq ApplicationsController private-branch coverage tests.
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
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\ApplicationVersionService;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\ManifestResolverService;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Tests\Support\LegacyObjectArgs;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Small guard branches of ApplicationsController, driven directly.
 */
final class ApplicationsControllerPrivateBranchesCoverageTest extends TestCase {

	/**
	 * Object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * Manifest resolver double.
	 *
	 * @var ManifestResolverService&MockObject
	 */
	private ManifestResolverService&MockObject $resolver;

	/**
	 * Register mapper double.
	 *
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registers;

	/**
	 * Schema mapper double.
	 *
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemas;

	/**
	 * Group manager double.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groups;

	/**
	 * Request double.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->resolver = $this->createMock(ManifestResolverService::class);
		$this->registers = $this->createMock(RegisterMapper::class);
		$this->schemas = $this->createMock(SchemaMapper::class);
		$this->groups = $this->createMock(IGroupManager::class);
		$this->groups->method('getUserGroups')->willReturn([]);
		$this->request = $this->createMock(IRequest::class);
	}//end setUp()

	/**
	 * Build the controller.
	 *
	 * @param IUser|null $user The signed-in user, or null.
	 *
	 * @return ApplicationsController
	 */
	private function controller(?IUser $user): ApplicationsController {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$logger = $this->createMock(LoggerInterface::class);

		return new ApplicationsController(
			request: $this->request,
			logger: $logger,
			store: new RegisterStore(objectService: $this->objects, registerMapper: $this->registers, schemaMapper: $this->schemas),
			caller: new CallerContext(userSession: $session, groupManager: $this->groups, permissionResolver: new PermissionResolver($this->groups, $logger)),
			manifestResolver: $this->resolver,
			channelApplier: $this->createMock(AppChannelApplier::class),
		);
	}//end controller()

	/**
	 * A user double.
	 *
	 * @param string $uid The uid.
	 *
	 * @return IUser
	 */
	private function user(string $uid): IUser {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn($uid);
		return $user;
	}//end user()

	/**
	 * Invoke a private method.
	 *
	 * @param ApplicationsController $controller The controller.
	 * @param string $name Method name.
	 * @param array<string,mixed> $args Named args.
	 *
	 * @return mixed
	 */
	private function call(ApplicationsController $controller, string $name, array $args): mixed {
		$method = new ReflectionMethod(ApplicationsController::class, $name);
		return $method->invokeArgs($controller, $args);
	}//end call()

	/**
	 * No signed-in user owns anything, even an app listing "everyone" style owners.
	 *
	 * @return void
	 */
	public function testCallerOwnsIsFalseWithoutAUser(): void {
		self::assertFalse(
			$this->call($this->controller(null), 'callerOwns', ['applicationArray' => ['permissions' => ['owners' => ['user:bob']]]])
		);
	}//end testCallerOwnsIsFalseWithoutAUser()

	/**
	 * Without a resolved manifest, the application's inline manifest is the stored one.
	 *
	 * @return void
	 */
	public function testStoredManifestFallsBackToTheInlineManifest(): void {
		$this->resolver->expects(self::once())->method('resolve')
			->with('permits', null, self::anything())
			->willReturn(null);

		self::assertSame(
			['version' => '1.0.0', 'pages' => []],
			$this->call(
				$this->controller($this->user('bob')),
				'storedManifest',
				['slug' => 'permits', 'applicationArray' => ['manifest' => ['version' => '1.0.0', 'pages' => []]]]
			)
		);
	}//end testStoredManifestFallsBackToTheInlineManifest()

	/**
	 * An empty manifest and a manifest without a string version are refused with their own reasons.
	 *
	 * @return void
	 */
	public function testManifestShapeErrorNamesEmptyAndMissingVersion(): void {
		$controller = $this->controller($this->user('bob'));

		self::assertSame(
			'The manifest is an empty object; a virtual app manifest must declare version + pages.',
			$this->call($controller, 'manifestShapeError', ['manifest' => []])
		);
		self::assertSame(
			'The manifest is missing a string `version` property.',
			$this->call($controller, 'manifestShapeError', ['manifest' => ['version' => 2, 'pages' => []]])
		);
	}//end testManifestShapeErrorNamesEmptyAndMissingVersion()

	/**
	 * Role filtering without a caller yields nothing and no admin bypass.
	 *
	 * @return void
	 */
	public function testFilterApplicationsByRoleWithoutACallerReturnsNothing(): void {
		self::assertSame(
			[[], false],
			$this->call(
				$this->controller(null),
				'filterApplicationsByRole',
				['results' => [['id' => 'a', 'permissions' => []]], 'userGroups' => [], 'isAdmin' => true]
			)
		);
	}//end testFilterApplicationsByRoleWithoutACallerReturnsNothing()

	/**
	 * A count (int) from searchObjects is not a row list: allVersionRows answers null.
	 *
	 * @return void
	 */
	public function testAllVersionRowsIsNullWhenSearchReturnsACount(): void {
		$register = new Register();
		$register->setId(5);
		$schema = new Schema();
		$schema->setId(6);
		$this->registers->method('find')->willReturn($register);
		$this->schemas->method('find')->willReturn($schema);
		$this->objects->expects(self::once())->method('searchObjects')
			->with(['@self' => ['register' => 5, 'schema' => 6]])
			->willReturn(3);

		self::assertNull($this->call($this->controller($this->user('bob')), 'allVersionRows', []));
	}//end testAllVersionRowsIsNullWhenSearchReturnsACount()

	/**
	 * An owner-scoped lookup filters on `@self.owner`, not a top-level `owner`.
	 *
	 * @return void
	 */
	public function testLookupOneScopesByOwnerUnderSelf(): void {
		$this->objects->expects(self::once())->method('searchObjects')
			->with(['@self' => ['register' => 1, 'schema' => 2, 'owner' => 'bob'], 'slug' => 'permits'])
			->willReturn([['slug' => 'permits', 'id' => 'x']]);

		$found = $this->call(
			$this->controller($this->user('bob')),
			'lookupOne',
			['registerId' => 1, 'schemaId' => 2, 'slug' => 'permits', 'owner' => 'bob']
		);

		self::assertSame('permits', $found['slug']);
	}//end testLookupOneScopesByOwnerUnderSelf()

	/**
	 * A scalar node passes through the schema-ref rewrite unchanged.
	 *
	 * @return void
	 */
	public function testRewriteSchemaRefsReturnsScalarsUnchanged(): void {
		$controller = $this->controller($this->user('bob'));
		self::assertSame('permit', $this->call($controller, 'rewriteSchemaRefs', ['node' => 'permit', 'map' => ['permit' => 'x-permit']]));
		self::assertNull($this->call($controller, 'rewriteSchemaRefs', ['node' => null, 'map' => []]));
	}//end testRewriteSchemaRefsReturnsScalarsUnchanged()

	/**
	 * A companion schema absent from the rewrite map is not cloned, and the
	 * register is left untouched.
	 *
	 * @return void
	 */
	public function testCloneCompanionSchemasSkipsUnmappedCompanions(): void {
		$this->schemas->expects(self::never())->method('createFromArray');
		$this->registers->expects(self::never())->method('update');
		$register = new Register();
		$register->setSchemas([1]);

		self::assertSame(
			[],
			$this->call(
				$this->controller($this->user('bob')),
				'cloneCompanionSchemas',
				['companions' => [['slug' => 'other']], 'rewriteMap' => ['permit' => 'x-permit'], 'perAppRegister' => $register]
			)
		);
		self::assertSame([1], $register->getSchemas());
	}//end testCloneCompanionSchemasSkipsUnmappedCompanions()

	/**
	 * Copy answers the source-resolution failure when the register is missing.
	 *
	 * @return void
	 */
	public function testCopyReturnsTheResolutionFailureWhenTheRegisterIsMissing(): void {
		$this->groups->method('isInGroup')->willReturn(true);
		$this->request->method('getParams')->willReturn(['name' => 'Event permits', 'slug' => 'event-permits']);
		$this->registers->method('find')->willThrowException(new RuntimeException('no register'));
		$this->objects->expects(self::never())->method('find');

		$response = $this->controller($this->user('anna'))->copy('permit-tracker');

		self::assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $response->getStatus());
		self::assertSame('internal_error', $response->getData()['error']);
	}//end testCopyReturnsTheResolutionFailureWhenTheRegisterIsMissing()

	/**
	 * Two source schemas that de-namespace to the same slug make the copy a 409.
	 *
	 * @return void
	 */
	public function testCopyWithAmbiguousSchemasIsAConflict(): void {
		$this->groups->method('isInGroup')->willReturn(true);
		$this->request->method('getParams')->willReturn(['name' => 'Event permits', 'slug' => 'event-permits']);

		$shared = new Register();
		$shared->setId(926);
		$versionRegister = new Register();
		$versionRegister->setId(3001);
		$versionRegister->setSlug('permit-tracker-prod');
		$versionRegister->setSchemas([501, 502]);
		$this->registers->method('find')->willReturnCallback(
			static function (...$args) use ($shared, $versionRegister): Register {
				$id = (string)($args['id'] ?? $args[0]);
				if ($id === ApplicationVersionService::REGISTER_SLUG) {
					return $shared;
				}

				if ($id === 'permit-tracker-prod') {
					return $versionRegister;
				}

				throw new RuntimeException('register not found: ' . $id);
			}
		);
		$this->schemas->method('find')->willReturnCallback(
			static function (...$args): Schema {
				$id = (string)($args['id'] ?? $args[0]);
				$schema = new Schema();
				$schema->setId((int)$id);
				$schema->setSlug(match ($id) {
					'501' => 'permit-tracker-permit',
					'502' => 'permit',
					default => 'built-app-route',
				});
				return $schema;
			}
		);
		$this->objects->method('searchObjects')->willReturn([['slug' => 'permit-tracker', 'applicationUuid' => 'app-1']]);
		$this->objects->method('find')->willReturnCallback(
			static function (...$args): ?ObjectEntity {
				$args = LegacyObjectArgs::flatten(args: $args);
				$id = (string)($args['id'] ?? $args[0]);
				$entity = new ObjectEntity();
				$entity->setUuid($id);
				if ($id === 'app-1') {
					$entity->setObject([
						'id' => 'app-1',
						'slug' => 'permit-tracker',
						'productionVersion' => 'ver-1',
						'permissions' => ['owners' => ['user:anna']],
					]);
					return $entity;
				}

				if ($id === 'ver-1') {
					$entity->setObject(['id' => 'ver-1', 'register' => 'permit-tracker-prod', 'manifest' => ['pages' => []]]);
					return $entity;
				}

				return null;
			}
		);

		$response = $this->controller($this->user('anna'))->copy('permit-tracker');

		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		self::assertStringContainsString('copy_ambiguous_schemas', json_encode($response->getData()));
		self::assertStringContainsString('slug-collision', json_encode($response->getData()));
	}//end testCopyWithAmbiguousSchemasIsAConflict()

	/**
	 * A register's own owner getter wins; without a string owner the serialised owner (or its @self owner) is read.
	 *
	 * @return void
	 */
	public function testRegisterOwnerPrefersTheGetterOverTheSerialisedForm(): void {
		$controller = $this->controller(null);
		$withGetter = new class {
			public function getOwner(): string {
				return 'anna';
			}

			public function jsonSerialize(): array {
				return ['owner' => 'bert'];
			}
		};
		$serialisedOnly = new class {
			public function getOwner(): ?string {
				return null;
			}

			public function jsonSerialize(): array {
				return ['@self' => ['owner' => 'carla']];
			}
		};

		self::assertSame('anna', $this->call($controller, 'extractRegisterOwner', ['register' => $withGetter]));
		self::assertSame('carla', $this->call($controller, 'extractRegisterOwner', ['register' => $serialisedOnly]));
		self::assertSame('', $this->call($controller, 'extractRegisterOwner', ['register' => ['owner' => 'dirk']]));
	}//end testRegisterOwnerPrefersTheGetterOverTheSerialisedForm()
}//end class
