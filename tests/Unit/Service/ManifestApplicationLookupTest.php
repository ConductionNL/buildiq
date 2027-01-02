<?php

/**
 * Tests for ManifestApplicationLookup: the Application a manifest request names.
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

use OCA\Buildiq\Service\AppOrganisationGuard;
use OCA\Buildiq\Service\ManifestApplicationLookup;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Finding an Application by slug and the organisation scope check.
 */
#[CoversClass(ManifestApplicationLookup::class)]
final class ManifestApplicationLookupTest extends TestCase {
	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objects;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build doubles that resolve the register and schema ids.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The lookup under test.
	 *
	 * @param AppOrganisationGuard|null $guard The organisation guard, when the scope matters.
	 * @param bool                      $fails Whether reading the register fails.
	 *
	 * @return ManifestApplicationLookup
	 */
	private function lookup(?AppOrganisationGuard $guard = null, bool $fails = false): ManifestApplicationLookup {
		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(7);
		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn(9);
		$registers = $this->createMock(RegisterMapper::class);
		$schemas = $this->createMock(SchemaMapper::class);
		if ($fails === true) {
			$registers->method('find')->willThrowException(new RuntimeException('register missing'));
		} else {
			$registers->method('find')->willReturn($register);
		}

		$schemas->method('find')->willReturn($schema);

		return new ManifestApplicationLookup(
			objectService: $this->objects,
			registerMapper: $registers,
			schemaMapper: $schemas,
			logger: $this->logger,
			organisationGuard: $guard,
		);
	}//end lookup()

	/**
	 * The first search result is the Application, and the search names the register, schema and slug.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 */
	public function testFindApplicationBySlugReturnsTheFirstResult(): void {
		$this->objects->expects(self::once())->method('searchObjects')->with(
			query: ['@self' => ['register' => 7, 'schema' => 9], 'slug' => 'hello']
		)->willReturn([['slug' => 'hello', 'name' => 'Hello']]);

		self::assertSame(['slug' => 'hello', 'name' => 'Hello'], $this->lookup()->findApplicationBySlug(appSlug: 'hello'));
	}//end testFindApplicationBySlugReturnsTheFirstResult()

	/**
	 * A slug nobody has answers null, and so does a failed read, which is logged.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-70
	 */
	public function testFindApplicationBySlugAnswersNullOnAMissOrAFailure(): void {
		$this->objects->method('searchObjects')->willReturn([]);
		self::assertNull($this->lookup()->findApplicationBySlug(appSlug: 'none'));

		$this->logger->expects(self::once())->method('error');
		self::assertNull($this->lookup(fails: true)->findApplicationBySlug(appSlug: 'none'));
	}//end testFindApplicationBySlugAnswersNullOnAMissOrAFailure()

	/**
	 * A shared app is visible to everyone, a scoped one is hidden when there is no guard.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	public function testAScopedAppWithoutAGuardIsHiddenFromEveryone(): void {
		$lookup = $this->lookup();
		$caller = $this->createMock(IUser::class);

		self::assertTrue($lookup->visibleToCaller(application: ['slug' => 'a'], caller: $caller));
		self::assertTrue($lookup->visibleToCaller(application: ['organisationScope' => 'all'], caller: null));
		self::assertFalse($lookup->visibleToCaller(application: ['organisationScope' => 'holder'], caller: $caller));
	}//end testAScopedAppWithoutAGuardIsHiddenFromEveryone()

	/**
	 * An unknown slug and a scoped app of another organisation both answer null.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-05-operate-organisation-scoped-apps/specs/organisation-scoped-apps/spec.md#requirement-a-scoped-app-is-invisible-to-other-organisations-req-bqos-002
	 */
	public function testFindVisibleApplicationHidesWhatTheCallerMayNotSee(): void {
		$guard = $this->createMock(AppOrganisationGuard::class);
		$guard->method('canSee')->willReturn(false);
		$this->objects->method('searchObjects')->willReturnOnConsecutiveCalls([], [['slug' => 'x', 'organisationScope' => 'holder']], [['slug' => 'y']]);
		$lookup = $this->lookup(guard: $guard);

		self::assertNull($lookup->findVisibleApplication(appSlug: 'gone', caller: null));
		self::assertNull($lookup->findVisibleApplication(appSlug: 'x', caller: null));
		self::assertSame(['slug' => 'y'], $lookup->findVisibleApplication(appSlug: 'y', caller: null));
	}//end testFindVisibleApplicationHidesWhatTheCallerMayNotSee()
}//end class
