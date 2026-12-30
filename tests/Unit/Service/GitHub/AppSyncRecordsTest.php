<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the Application and ApplicationVersion reads and stamps of the GitHub round-trip.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Service\GitHub\AppSyncRecords;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The linked repo, the version a push takes and the stamps after a sync.
 */
#[CoversClass(AppSyncRecords::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(RegisterStore::class)]
class AppSyncRecordsTest extends TestCase {
	/**
	 * Records over the given object service, with the register and schemas found.
	 *
	 * @param ObjectServiceInterface $objects The object service.
	 *
	 * @return AppSyncRecords
	 */
	private function records(ObjectServiceInterface $objects): AppSyncRecords {
		$registers = $this->createStub(type: RegisterMapper::class);
		$registers->method('find')->willReturn($this->createStub(type: Register::class));
		$schemas = $this->createStub(type: SchemaMapper::class);
		$schemas->method('find')->willReturn($this->createStub(type: Schema::class));

		return new AppSyncRecords(store: new RegisterStore(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas), logger: new NullLogger());
	}//end records()

	/**
	 * The id comes from @self.id, else id, else uuid.
	 *
	 * @return void
	 */
	public function testUuidOf(): void {
		$records = $this->records(objects: $this->createStub(type: ObjectServiceInterface::class));

		$this->assertSame(expected: 's1', actual: $records->uuidOf(object: ['@self' => ['id' => 's1'], 'id' => 'i1']));
		$this->assertSame(expected: 'i1', actual: $records->uuidOf(object: ['@self' => ['id' => ''], 'id' => 'i1']));
		$this->assertSame(expected: 'u1', actual: $records->uuidOf(object: ['uuid' => 'u1']));
	}//end testUuidOf()

	/**
	 * Without owner and name the app is not linked; a linked app without a branch uses main.
	 *
	 * @return void
	 */
	public function testLinkedRepo(): void {
		$records = $this->records(objects: $this->createStub(type: ObjectServiceInterface::class));

		$this->assertSame(expected: ['outcome' => 'not_linked'], actual: $records->linkedRepo(application: ['githubRepo' => ['owner' => 'acme', 'name' => '']]));
		$this->assertSame(
			expected: ['owner' => 'acme', 'name' => 'app', 'branch' => 'main'],
			actual: $records->linkedRepo(application: ['githubRepo' => ['owner' => 'acme', 'name' => 'app'], 'githubDefaultBranch' => ' '])
		);
		$this->assertSame(
			expected: 'trunk',
			actual: $records->linkedRepo(application: ['githubRepo' => ['owner' => 'acme', 'name' => 'app'], 'githubDefaultBranch' => 'trunk'])['branch']
		);
	}//end testLinkedRepo()

	/**
	 * Without a slug the production version is taken, else the first; a slug picks that version; other apps' versions are ignored.
	 *
	 * @return void
	 */
	public function testResolveVersion(): void {
		$objects = $this->createStub(type: ObjectServiceInterface::class);
		$objects->method('searchObjects')->willReturn([
			['id' => 'v0', 'slug' => 'other', 'application' => 'another-app'],
			['id' => 'v1', 'slug' => 'first', 'application' => 'app-1'],
			['id' => 'v2', 'slug' => 'prod', 'application' => 'app-1'],
		]);
		$records = $this->records(objects: $objects);

		$this->assertSame(expected: 'v2', actual: $records->resolveVersion(application: ['id' => 'app-1', 'productionVersion' => 'v2'], versionSlug: null)['id']);
		$this->assertSame(expected: 'v1', actual: $records->resolveVersion(application: ['id' => 'app-1'], versionSlug: null)['id']);
		$this->assertSame(expected: 'v1', actual: $records->resolveVersion(application: ['id' => 'app-1', 'productionVersion' => 'v2'], versionSlug: 'first')['id']);
		$this->assertNull(actual: $records->resolveVersion(application: ['id' => 'app-1'], versionSlug: 'other'));
		$this->assertNull(actual: $records->resolveVersion(application: ['id' => 'no-versions'], versionSlug: null));
	}//end testResolveVersion()

	/**
	 * A sync stamp writes the repo, branch and sha onto the Application; an empty sha writes nothing.
	 *
	 * @return void
	 */
	public function testStampSyncSha(): void {
		$objects = $this->createMock(type: ObjectServiceInterface::class);
		$objects->expects($this->once())->method('saveObject')->with(
			$this->callback(static fn (array $object): bool => $object['lastPulledSha'] === 'abc'
				&& $object['githubRepo'] === ['owner' => 'acme', 'name' => 'app']
				&& $object['githubDefaultBranch'] === 'trunk')
		);
		$records = $this->records(objects: $objects);
		$repo = ['owner' => 'acme', 'name' => 'app', 'branch' => 'trunk'];

		$records->stampSyncSha(application: ['id' => 'app-1'], stamp: ['repo' => $repo, 'field' => 'lastPulledSha', 'sha' => '']);
		$records->stampSyncSha(application: ['id' => 'app-1'], stamp: ['repo' => $repo, 'field' => 'lastPulledSha', 'sha' => 'abc']);
	}//end testStampSyncSha()
}//end class
