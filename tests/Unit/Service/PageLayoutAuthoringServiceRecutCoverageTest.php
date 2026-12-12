<?php

/**
 * PageLayoutAuthoringService re-cut coverage test.
 *
 * A re-cut that drops an orphaned entry also drops it from the patch's order,
 * and removes a list patch left holding nothing but an order; a layout without
 * register or schema is refused; malformed orphan paths are skipped.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Buildiq\Integration\PageLayoutLeafProvider;
use OCA\Buildiq\Service\LayoutDeltaService;
use OCA\Buildiq\Service\PageLayoutAuthoringService;
use OCA\Buildiq\Service\PageLayoutFrozenBase;
use OCA\Buildiq\Service\PageLayoutLayerStack;
use OCA\Buildiq\Service\PageLayoutParts;
use OCA\Buildiq\Service\PageLayoutPresenter;
use OCA\Buildiq\Service\PageLayoutValidator;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;

/**
 * Covers PageLayoutAuthoringService's re-cut pruning and save guard.
 *
 * @covers \OCA\Buildiq\Service\PageLayoutAuthoringService
 * @uses   \OCA\Buildiq\Integration\PageLayoutLeafProvider
 * @uses   \OCA\Buildiq\Service\LayoutDeltaService
 * @uses   \OCA\Buildiq\Service\PageLayoutFrozenBase
 * @uses   \OCA\Buildiq\Service\PageLayoutLayerStack
 * @uses   \OCA\Buildiq\Service\PageLayoutParts
 * @uses   \OCA\Buildiq\Service\PageLayoutPresenter
 * @uses   \OCA\Buildiq\Service\PageLayoutValidator
 * @uses   \OCA\Buildiq\Service\AuthoredRowReader
 * @uses   \OCA\Buildiq\Service\KeyedListMerger
 * @uses   \OCA\Buildiq\Service\PageLayoutBodyRules
 * @uses   \OCA\Buildiq\Support\CanonicalJson
 * @uses   \OCA\Buildiq\Support\ObjectRecord
 */
final class PageLayoutAuthoringServiceRecutCoverageTest extends TestCase {

	/**
	 * Stored layouts by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $store = [];

	/**
	 * The service under test.
	 *
	 * @var PageLayoutAuthoringService
	 */
	private PageLayoutAuthoringService $service;

	/**
	 * Wire the service over an in-memory store.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->store = [];

		$objectService = $this->getMockBuilder(ObjectServiceInterface::class)
			->disableOriginalConstructor()
			->onlyMethods(['setRegister', 'setSchema', 'findAll', 'saveObject'])
			->getMockForAbstractClass();
		$objectService->method('setRegister')->willReturnSelf();
		$objectService->method('setSchema')->willReturnSelf();
		$objectService->method('findAll')->willReturnCallback(fn (): array => array_values($this->store));
		$objectService->method('saveObject')->willReturnCallback(
			function (array $object) {
				$this->store[(string)($object['id'] ?? '')] = $object;
				$entity = $this->createMock(ObjectEntityInterface::class);
				$entity->method('getObject')->willReturn($object);
				$entity->method('getUuid')->willReturn((string)($object['id'] ?? ''));
				return $entity;
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->willReturn('buildiq');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('beheerder');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$groupManager = $this->createMock(IGroupManager::class);
		$groupManager->method('isInGroup')->willReturn(true);

		$deltas = new LayoutDeltaService();
		$layers = new PageLayoutLayerStack(userSession: $session, groupManager: $groupManager);
		$provider = new PageLayoutLeafProvider(
			objectService: $objectService,
			appConfig: $appConfig,
			parts: new PageLayoutParts(
				deltas: $deltas,
				layers: $layers,
				frozenBase: new PageLayoutFrozenBase(layers: $layers),
				presenter: new PageLayoutPresenter()
			),
			logger: $this->createMock(LoggerInterface::class),
		);

		$this->service = new PageLayoutAuthoringService(
			objectService: $objectService,
			appConfig: $appConfig,
			validator: new PageLayoutValidator(),
			deltas: $deltas,
			provider: $provider,
		);
	}//end setUp()

	/**
	 * The schema-wide layout.
	 *
	 * @param list<string> $tabIds The tabs it carries.
	 *
	 * @return array<string, mixed>
	 */
	private static function schemaWide(array $tabIds): array {
		$tabs = [];
		foreach ($tabIds as $id) {
			$tabs[] = ['id' => $id, 'kind' => 'fieldGroup', 'label' => ucfirst($id), 'fields' => ['a']];
		}

		return [
			'id' => 'pl-schema',
			'name' => 'Standaard',
			'status' => 'published',
			'targetApp' => 'dossiq',
			'register' => 'dossiq',
			'schema' => 'Zaak',
			'typeProperty' => '',
			'typeValue' => '',
			'tabs' => $tabs,
		];
	}//end schemaWide()

	/**
	 * An override for a group with this patch.
	 *
	 * @param array<string, mixed> $delta The patch.
	 *
	 * @return array<string, mixed>
	 */
	private static function override(array $delta): array {
		return [
			'id' => 'pl-group',
			'name' => 'Groepsscherm',
			'status' => 'published',
			'targetApp' => 'dossiq',
			'register' => 'dossiq',
			'schema' => 'Zaak',
			'typeProperty' => '',
			'typeValue' => '',
			'audience' => ['kind' => 'group', 'ref' => 'behandelaars'],
			'layoutDelta' => $delta,
		];
	}//end override()

	/**
	 * A dropped entry also leaves the patch's order.
	 *
	 * @return void
	 */
	public function testARecutDropsTheOrphanFromTheOrder(): void {
		$this->service->save(self::schemaWide(['gegevens', 'documenten']), 'beheerder');
		$this->service->save(
			self::override([
				'tabs' => [
					'documenten' => ['label' => 'Stukken'],
					'gegevens' => ['label' => 'Zaakgegevens'],
					LayoutDeltaService::ORDER_KEY => ['documenten', 'gegevens'],
				],
			]),
			'beheerder'
		);
		$this->service->save(self::schemaWide(['gegevens']), 'beheerder');

		$result = $this->service->recut('pl-group');

		$this->assertSame(['tabs.documenten'], $result['dropped']);
		$this->assertSame(
			['gegevens' => ['label' => 'Zaakgegevens'], LayoutDeltaService::ORDER_KEY => ['gegevens']],
			$result['layout']['layoutDelta']['tabs']
		);
	}//end testARecutDropsTheOrphanFromTheOrder()

	/**
	 * A list patch left holding only its order is removed entirely.
	 *
	 * @return void
	 */
	public function testARecutRemovesAListPatchLeftWithOnlyAnOrder(): void {
		$this->service->save(self::schemaWide(['gegevens', 'documenten']), 'beheerder');
		$this->service->save(
			self::override([
				'tabs' => [
					'documenten' => ['label' => 'Stukken'],
					LayoutDeltaService::ORDER_KEY => ['documenten'],
				],
				'title' => 'Groepsscherm',
			]),
			'beheerder'
		);
		$this->service->save(self::schemaWide(['gegevens']), 'beheerder');

		$result = $this->service->recut('pl-group');

		$this->assertSame(['tabs.documenten'], $result['dropped']);
		$this->assertSame(['title' => 'Groepsscherm'], $result['layout']['layoutDelta']);
		$this->assertSame(['title' => 'Groepsscherm'], $this->store['pl-group']['layoutDelta']);
	}//end testARecutRemovesAListPatchLeftWithOnlyAnOrder()

	/**
	 * A layout without register or schema is refused.
	 *
	 * @return void
	 */
	public function testALayoutWithoutRegisterOrSchemaIsRefused(): void {
		$layout = self::schemaWide(['gegevens']);
		$layout['register'] = '';

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('A layout has to say which register and schema it is for.');

		$this->service->save($layout, 'beheerder');
	}//end testALayoutWithoutRegisterOrSchemaIsRefused()

	/**
	 * Paths without a dot, or naming a key that is not a list patch, are skipped.
	 *
	 * @return void
	 */
	public function testMalformedOrphanPathsAreSkipped(): void {
		$prune = new ReflectionMethod(PageLayoutAuthoringService::class, 'withoutPaths');
		$delta = ['tabs' => ['a' => ['label' => 'A']], 'title' => 'X'];

		$this->assertSame($delta, $prune->invoke($this->service, $delta, ['tabs', 'title.a', 'widgets.b']));
		$this->assertSame(['title' => 'X'], $prune->invoke($this->service, $delta, ['tabs', 'tabs.a']));
	}//end testMalformedOrphanPathsAreSkipped()
}//end class
