<?php

/**
 * Coverage tests for EditorBaseService::authorizeBase().
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/app-delta-override/tasks.md#task-5.1
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PermissionResolverInterface;
use OCA\Buildiq\Service\EditorBaseService;
use OCA\Buildiq\Service\ManifestBaseResolver;
use OCA\Buildiq\Service\RegisterRecordLookup;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The base of a version is only given to an owner or editor of its app.
 */
#[CoversClass(EditorBaseService::class)]
final class EditorBaseServiceAuthorizeCoverageTest extends TestCase {

	private ManifestResolverServiceInterface&MockObject $manifests;

	private PermissionResolverInterface&MockObject $permissions;

	private RegisterRecordLookup&MockObject $records;

	private ManifestBaseResolver&MockObject $bases;

	private IUser&MockObject $caller;

	/**
	 * Mock the collaborators.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->manifests   = $this->createMock(ManifestResolverServiceInterface::class);
		$this->permissions = $this->createMock(PermissionResolverInterface::class);
		$this->records     = $this->createMock(RegisterRecordLookup::class);
		$this->bases       = $this->createMock(ManifestBaseResolver::class);
		$this->caller      = $this->createMock(IUser::class);
	}//end setUp()

	/**
	 * The service under test.
	 *
	 * @return EditorBaseService
	 */
	private function service(): EditorBaseService {
		return new EditorBaseService(manifests: $this->manifests, permissions: $this->permissions, records: $this->records, bases: $this->bases);
	}//end service()

	/**
	 * Resolve the version ids.
	 *
	 * @return void
	 */
	private function resolves(): void {
		$this->manifests->method('resolveVersionForCaller')
			->with('crm', 'next', $this->caller)
			->willReturn(['applicationUuid' => 'app-1', 'versionUuid' => 'ver-1']);
	}//end resolves()

	/**
	 * A designer gets the resolver's base, and the visibility callback asks the permission resolver.
	 *
	 * @return void
	 */
	public function testDesignerGetsBase(): void {
		$this->resolves();
		$application = ['uuid' => 'app-1', 'permissions' => ['editors' => ['user:ed']]];
		$version     = ['uuid' => 'ver-1'];
		$this->records->method('byUuid')->willReturnMap([
			['built-app', 'app-1', $application],
			['applicationVersion', 'ver-1', $version],
		]);
		$this->permissions->expects($this->once())->method('resolveUserGroups')->with($this->caller)->willReturn(['staff']);
		$this->permissions->expects($this->once())
			->method('matchesCaller')
			->with(['editors' => ['user:ed']], $this->caller, ['staff'], false, ['owners', 'editors'])
			->willReturn(true);
		$this->permissions->expects($this->once())
			->method('seesApplication')
			->with(['slug' => 'base'], $this->caller)
			->willReturn(true);

		$result = ['base' => ['slug' => 'base'], 'orphanedDeltaPaths' => ['/a']];
		$this->bases->expects($this->once())
			->method('baseOf')
			->willReturnCallback(static function (array $v, callable $visible) use ($version, $result): array {
				self::assertSame($version, $v);
				self::assertTrue($visible(['slug' => 'base']));
				return $result;
			});

		self::assertSame($result, $this->service()->authorizeBase(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testDesignerGetsBase()

	/**
	 * A version the caller may not open reads as null without further reads.
	 *
	 * @return void
	 */
	public function testUnresolvedVersionIsNull(): void {
		$this->manifests->method('resolveVersionForCaller')->willReturn(null);
		$this->records->expects($this->never())->method('byUuid');

		self::assertNull($this->service()->authorizeBase(appSlug: 'crm', versionSlug: null, caller: $this->caller));
	}//end testUnresolvedVersionIsNull()

	/**
	 * A missing application reads as null.
	 *
	 * @return void
	 */
	public function testMissingApplicationIsNull(): void {
		$this->resolves();
		$this->records->expects($this->once())->method('byUuid')->with('built-app', 'app-1')->willReturn(null);
		$this->bases->expects($this->never())->method('baseOf');

		self::assertNull($this->service()->authorizeBase(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testMissingApplicationIsNull()

	/**
	 * Malformed permissions are not a designer, without asking the resolver.
	 *
	 * @return void
	 */
	public function testMalformedPermissionsIsNull(): void {
		$this->resolves();
		$this->records->method('byUuid')->willReturn(['permissions' => 'owners']);
		$this->permissions->expects($this->never())->method('matchesCaller');
		$this->bases->expects($this->never())->method('baseOf');

		self::assertNull($this->service()->authorizeBase(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testMalformedPermissionsIsNull()

	/**
	 * A caller who is not owner or editor reads as null.
	 *
	 * @return void
	 */
	public function testNonDesignerIsNull(): void {
		$this->resolves();
		$this->records->method('byUuid')->willReturn(['permissions' => []]);
		$this->permissions->method('resolveUserGroups')->willReturn([]);
		$this->permissions->expects($this->once())->method('matchesCaller')->willReturn(false);
		$this->bases->expects($this->never())->method('baseOf');

		self::assertNull($this->service()->authorizeBase(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testNonDesignerIsNull()

	/**
	 * A missing version reads as null.
	 *
	 * @return void
	 */
	public function testMissingVersionIsNull(): void {
		$this->resolves();
		$this->records->method('byUuid')->willReturnMap([
			['built-app', 'app-1', ['permissions' => []]],
			['applicationVersion', 'ver-1', null],
		]);
		$this->permissions->method('matchesCaller')->willReturn(true);
		$this->bases->expects($this->never())->method('baseOf');

		self::assertNull($this->service()->authorizeBase(appSlug: 'crm', versionSlug: 'next', caller: $this->caller));
	}//end testMissingVersionIsNull()
}//end class
