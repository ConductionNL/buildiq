<?php

/**
 * Coverage tests for AppOverrideService's degrade paths.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppOverrideDeltaValidator;
use OCA\Buildiq\Service\AppOverrideService;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\SlugSearch;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Exception\NotAuthorizedException;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Degrade paths of {@see AppOverrideService}.
 */
#[CoversClass(AppOverrideService::class)]
#[UsesClass(AppOverrideDeltaValidator::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(SlugSearch::class)]
final class AppOverrideServiceEdgesCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * @var IAppManager&MockObject
	 */
	private IAppManager&MockObject $apps;

	/**
	 * @var AppOverrideService
	 */
	private AppOverrideService $service;

	/**
	 * Set up doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
		$this->apps    = $this->createMock(IAppManager::class);
		$this->service = new AppOverrideService(objectService: $this->objects, logger: $this->logger, appManager: $this->apps);
	}//end setUp()

	/**
	 * Answer slug searches: the Application search with `$application` (or none), user-scope searches with `$user`.
	 *
	 * @param array<string,mixed>|null $application The hybrid Application, or null.
	 * @param mixed                    $user        Rows, an int, or a Throwable to throw.
	 *
	 * @return void
	 */
	private function searches(?array $application, mixed $user = []): void {
		$this->objects->method('searchObjectsBySlug')->willReturnCallback(
			static function (string $register, string $schema, array $filters = []) use ($application, $user): array|int {
				if (($filters['scope'] ?? null) === 'user') {
					if ($user instanceof \Throwable) {
						throw $user;
					}

					return $user;
				}

				return $application === null ? [] : [$application];
			}
		);
	}//end searches()

	/**
	 * An entity serialising to these fields.
	 *
	 * @param array<string,mixed> $data The fields.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn($data);
		return $entity;
	}//end entity()

	/**
	 * A production version whose delta is not a map reads as an empty delta, for findByAppId and the layered read.
	 *
	 * @return void
	 */
	public function testANonArrayDeltaReadsAsEmpty(): void {
		$this->searches(application: ['id' => 'app-1', 'slug' => 'decidesk', 'productionVersion' => 'v-1']);
		$this->objects->method('find')->willReturn($this->entity(['id' => 'v-1', 'manifestDelta' => 'garbage']));

		$record = $this->service->findByAppId(appId: 'decidesk');
		$this->assertSame([], $record['manifestDelta']);

		$this->assertSame(['appId' => 'decidesk', 'manifestDelta' => []], $this->service->resolveLayeredDelta(appId: 'decidesk', uid: null));
	}//end testANonArrayDeltaReadsAsEmpty()

	/**
	 * No hybrid app: no layered delta; an app without a production version has no record.
	 *
	 * @return void
	 */
	public function testMissingAppOrVersion(): void {
		$this->searches(application: null);
		$this->assertNull($this->service->resolveLayeredDelta(appId: 'nope', uid: 'u'));

		$this->setUp();
		$this->searches(application: ['id' => 'app-1', 'slug' => 'decidesk', 'productionVersion' => '']);
		$this->objects->expects($this->never())->method('find');
		$this->assertNull($this->service->findByAppId(appId: 'decidesk'));
	}//end testMissingAppOrVersion()

	/**
	 * A failing or count-shaped user-delta listing gives no deltas; the failure is logged.
	 *
	 * @return void
	 */
	public function testUserDeltaListingDegrades(): void {
		$this->searches(application: ['id' => 'app-1', 'slug' => 'decidesk'], user: new RuntimeException('search down'));
		$this->logger->expects($this->once())->method('error')
			->with('Buildiq: user delta list failed for decidesk: search down', $this->arrayHasKey('exception'));
		$this->assertSame([], $this->service->listUserDeltas(appId: 'decidesk'));

		$this->setUp();
		$this->searches(application: ['id' => 'app-1', 'slug' => 'decidesk'], user: 4);
		$this->assertSame([], $this->service->listUserDeltas(appId: 'decidesk'));
	}//end testUserDeltaListingDegrades()

	/**
	 * A user-delta lookup that fails, answers a count, or runs for an app without uuid finds nothing.
	 *
	 * @return void
	 */
	public function testUserDeltaLookupDegrades(): void {
		$none = ['allowed' => true, 'exists' => false, 'manifestDelta' => [], 'versionUuid' => null];

		$this->searches(application: ['id' => 'app-1', 'allowUserOverrides' => true], user: new RuntimeException('lookup down'));
		$this->logger->expects($this->once())->method('error')
			->with('Buildiq: user delta lookup failed for alice: lookup down', $this->arrayHasKey('exception'));
		$this->assertSame($none, $this->service->getUserDelta(appId: 'decidesk', uid: 'alice'));

		$this->setUp();
		$this->searches(application: ['id' => 'app-1', 'allowUserOverrides' => true], user: 2);
		$this->assertSame($none, $this->service->getUserDelta(appId: 'decidesk', uid: 'alice'));

		$this->setUp();
		$asked = 0;
		$this->objects->method('searchObjectsBySlug')->willReturnCallback(
			static function (string $register, string $schema, array $filters = []) use (&$asked): array {
				if (($filters['scope'] ?? null) === 'user') {
					$asked++;
				}

				return [['slug' => 'decidesk', 'allowUserOverrides' => true]];
			}
		);
		$this->assertSame($none, $this->service->getUserDelta(appId: 'decidesk', uid: 'alice'));
		$this->assertSame(0, $asked, 'an app without uuid is never searched for user deltas');
	}//end testUserDeltaLookupDegrades()

	/**
	 * Upserting an app that lost its production version creates a fresh app and version,
	 * named from the humanised app id when the app manager knows no name.
	 *
	 * @return void
	 */
	public function testUpsertWithoutProductionVersionCreatesTheApp(): void {
		$this->searches(application: ['id' => 'app-1', 'slug' => 'my-fleet-app', 'productionVersion' => 'gone']);
		$this->objects->method('find')->willReturn(null);
		$this->apps->method('getAppInfo')->willThrowException(new RuntimeException('unknown app'));

		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object) use (&$saved): ObjectEntityInterface {
				$saved[] = $object;
				return $this->entity(['id' => 'new-' . count($saved)] + $object);
			}
		);

		$result = $this->service->upsert(override: ['appId' => 'my-fleet-app', 'delta' => ['pages' => []], 'baseRef' => null], updatedBy: 'admin');

		$this->assertSame('new-1', $result['applicationUuid']);
		$this->assertSame('My fleet app', $saved[0]['name']);
		$this->assertSame('hybrid', $saved[0]['appType']);
		$this->assertSame(['pages' => []], $saved[1]['manifestDelta']);
		$this->assertSame('new-2', $saved[2]['productionVersion']);
	}//end testUpsertWithoutProductionVersionCreatesTheApp()

	/**
	 * An app manager answering no usable name also falls back to the humanised id.
	 *
	 * @return void
	 */
	public function testAppInfoWithoutNameFallsBack(): void {
		$this->searches(application: null);
		$this->apps->method('getAppInfo')->willReturn(['name' => '']);
		$names = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function (array $object) use (&$names): ObjectEntityInterface {
				$names[] = ($object['name'] ?? null);
				return $this->entity(['id' => 'x']);
			}
		);

		$this->service->upsert(override: ['appId' => 'open-catalogi', 'delta' => [], 'baseRef' => null], updatedBy: 'admin');

		$this->assertSame('Open catalogi', $names[0]);
	}//end testAppInfoWithoutNameFallsBack()

	/**
	 * A delete OpenRegister refuses for the caller's role is not swallowed.
	 *
	 * @return void
	 */
	public function testARefusedDeleteIsRethrown(): void {
		$this->searches(application: ['id' => 'app-1', 'slug' => 'decidesk']);
		$this->objects->method('deleteObject')->willThrowException(new NotAuthorizedException('not yours'));
		$this->logger->expects($this->never())->method('error');

		$this->expectException(NotAuthorizedException::class);
		$this->expectExceptionMessage('not yours');

		$this->service->delete(appId: 'decidesk');
	}//end testARefusedDeleteIsRethrown()
}//end class
