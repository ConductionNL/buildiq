<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests reading a version's save history when the versions cannot be read.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\AppChangeHistory;
use OCA\Buildiq\Service\VersionSaveHistory;
use OCA\Buildiq\Service\VersionSaveReader;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\AppFramework\Http;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * An app whose versions cannot be read answers 503, never an empty history.
 */
#[CoversClass(\OCA\Buildiq\Service\VersionSaveReader::class)]
#[UsesClass(\OCA\Buildiq\Service\AppChangeHistory::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
class VersionSaveReaderTest extends TestCase {
	/**
	 * The version schema failing to resolve makes the versions unreadable, so neither saves nor a manifest are read.
	 *
	 * @return void
	 */
	public function testUnreadableVersionsAreServiceUnavailable(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturn([['id' => 'app-uuid', 'slug' => 'permits']]);
		$register = new Register();
		$register->setId(1);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnCallback(
			static function (string|int $slug): Schema {
				if ($slug === ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA) {
					throw new RuntimeException('schema missing');
				}

				$schema = new Schema();
				$schema->setId(2);
				return $schema;
			}
		);

		$resolver = $this->createMock(PermissionResolverInterface::class);
		$resolver->method('seesApplication')->willReturn(true);
		$resolver->method('resolveUserGroups')->willReturn([]);
		$resolver->method('matchesCaller')->willReturn(true);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));
		$saves = $this->createMock(VersionSaveHistory::class);
		$saves->expects($this->never())->method('saves');
		$saves->expects($this->never())->method('manifest');

		$reader = new VersionSaveReader(
			permissionResolver: $resolver,
			apps: new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas),
			saves: $saves,
			userSession: $session
		);

		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $reader->saves(appSlug: 'permits', versionSlug: 'development'));
		$this->assertSame(Http::STATUS_SERVICE_UNAVAILABLE, $reader->manifest(appSlug: 'permits', versionSlug: 'development', saveId: 's1'));
	}//end testUnreadableVersionsAreServiceUnavailable()

	/**
	 * A version row that carries its uuid under `uuid` instead of `id` still has its saves read.
	 *
	 * @return void
	 */
	public function testAVersionKnownByItsUuidKeyHasItsSavesRead(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturnCallback(
			static function (array $query): array {
				if ((int)($query['@self']['schema'] ?? 0) === 3) {
					return [['uuid' => 'version-uuid', 'slug' => 'development', 'application' => 'app-uuid']];
				}

				return [['id' => 'app-uuid', 'slug' => 'permits']];
			}
		);
		$register = new Register();
		$register->setId(1);
		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willReturn($register);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturnCallback(
			static function (string|int $slug): Schema {
				$schema = new Schema();
				$schema->setId(2);
				if ($slug === ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA) {
					$schema->setId(3);
				}

				return $schema;
			}
		);

		$resolver = $this->createMock(PermissionResolverInterface::class);
		$resolver->method('seesApplication')->willReturn(true);
		$resolver->method('resolveUserGroups')->willReturn([]);
		$resolver->method('matchesCaller')->willReturn(true);
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($this->createMock(IUser::class));
		$saves = $this->createMock(VersionSaveHistory::class);
		$saves->expects($this->once())->method('saves')->with('version-uuid')->willReturn([]);

		$reader = new VersionSaveReader(
			permissionResolver: $resolver,
			apps: new AppChangeHistory(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas),
			saves: $saves,
			userSession: $session
		);

		$this->assertSame([], $reader->saves(appSlug: 'permits', versionSlug: 'development'));
	}//end testAVersionKnownByItsUuidKeyHasItsSavesRead()
}//end class
