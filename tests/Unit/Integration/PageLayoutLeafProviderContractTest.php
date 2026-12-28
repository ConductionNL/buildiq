<?php

/**
 * Unit tests for PageLayoutLeafProvider's host read, single-item read,
 * read-only contract, drift flagging and override base.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Integration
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

namespace OCA\Buildiq\Tests\Unit\Integration;

use OCA\Buildiq\Integration\PageLayoutLeafProvider;
use OCA\Buildiq\Service\LayoutDeltaService;
use OCA\Buildiq\Service\PageLayoutFrozenBase;
use OCA\Buildiq\Service\PageLayoutLayerStack;
use OCA\Buildiq\Service\PageLayoutParts;
use OCA\Buildiq\Service\PageLayoutPresenter;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use OCA\Buildiq\Tests\Support\LegacyObjectArgs;

/**
 * Covers the paths around resolution: reading the host when the caller did
 * not hand it over, `get()`, the refused writes, a failed drift flag and the
 * base an override is cut against.
 */
#[CoversClass(\OCA\Buildiq\Integration\PageLayoutLeafProvider::class)]
#[UsesClass(\OCA\Buildiq\Integration\AppLocalLeafProvider::class)]
#[UsesClass(\OCA\Buildiq\Service\LayoutDeltaService::class)]
#[UsesClass(\OCA\Buildiq\Support\CanonicalJson::class)]
#[UsesClass(\OCA\Buildiq\Service\PageLayoutFrozenBase::class)]
#[UsesClass(\OCA\Buildiq\Service\PageLayoutLayerStack::class)]
#[UsesClass(\OCA\Buildiq\Service\PageLayoutParts::class)]
#[UsesClass(\OCA\Buildiq\Service\PageLayoutPresenter::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
final class PageLayoutLeafProviderContractTest extends TestCase {
	/**
	 * The register the object service was last pointed at.
	 *
	 * @var string
	 */
	private string $register = '';

	/**
	 * The object service double.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objectService;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Build the provider. `findAll` answers `$layouts` from buildiq's own
	 * register, and `find` answers the first of `$hostRows` as an entity.
	 *
	 * @param array<int, mixed> $layouts What the layout read returns.
	 * @param mixed $hostRows The host rows, or a Throwable for the host read to throw.
	 *
	 * @return PageLayoutLeafProvider The provider.
	 */
	private function makeProvider(array $layouts, mixed $hostRows = []): PageLayoutLeafProvider {
		$this->objectService = $this->getMockBuilder(ObjectServiceInterface::class)
			->disableOriginalConstructor()
			->onlyMethods(['setRegister', 'setSchema', 'find', 'findAll', 'saveObject'])
			->getMockForAbstractClass();

		$this->objectService->method('find')->willReturnCallback(
			function () use ($hostRows): ?ObjectEntityInterface {
				if ($hostRows instanceof \Throwable) {
					throw $hostRows;
				}

				$host = ($hostRows[0] ?? null);
				if (is_array($host) === false) {
					return null;
				}

				$entity = $this->createMock(originalClassName: ObjectEntityInterface::class);
				$entity->method('getObject')->willReturn($host);
				return $entity;
			}
		);

		$this->objectService->method('setRegister')->willReturnCallback(
			function (string $register) {
				$this->register = $register;
				return $this->objectService;
			}
		);
		$this->objectService->method('setSchema')->willReturnSelf();
		$this->objectService->method('findAll')->willReturnCallback(
			function () use ($layouts) {
				if ($this->register === 'layouts-register') {
					return $layouts;
				}

				return [];
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('getValueString')->with('buildiq', 'register', 'buildiq')->willReturn('layouts-register');

		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('handler');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$layers = new PageLayoutLayerStack(userSession: $session, groupManager: $this->createMock(IGroupManager::class));
		$this->logger = $this->createMock(LoggerInterface::class);

		return new PageLayoutLeafProvider(
			objectService: $this->objectService,
			appConfig: $appConfig,
			parts: new PageLayoutParts(
				deltas: new LayoutDeltaService(),
				layers: $layers,
				frozenBase: new PageLayoutFrozenBase(layers: $layers),
				presenter: new PageLayoutPresenter()
			),
			logger: $this->logger,
		);
	}//end makeProvider()

	/**
	 * A published layout.
	 *
	 * @param array<string, mixed> $overrides Fields to change.
	 *
	 * @return array<string, mixed> The layout.
	 */
	private function layout(array $overrides = []): array {
		return array_merge(
			[
				'id' => 'pl-schema',
				'status' => 'published',
				'register' => 'dossiq',
				'schema' => 'Zaak',
				'typeProperty' => '',
				'typeValue' => '',
				'header' => ['titleField' => 'omschrijving', 'fields' => [['field' => 'a']]],
				'tabs' => [],
			],
			$overrides
		);
	}//end layout()

	/**
	 * Without a handed-over host the provider reads it, and resolves against it.
	 *
	 * @return void
	 */
	public function testTheHostIsReadWhenTheCallerDidNotHandItOver(): void {
		$provider = $this->makeProvider(
			[$this->layout(), $this->layout(['id' => 'pl-bouw', 'typeProperty' => 'caseType', 'typeValue' => 'bouw'])],
			[['id' => 'zaak-7', 'caseType' => 'bouw']]
		);

		$listed = $provider->list('dossiq', 'Zaak', 'zaak-7');

		self::assertSame(1, $listed['total']);
		self::assertSame('pl-bouw', $listed['items'][0]['id']);
	}//end testTheHostIsReadWhenTheCallerDidNotHandItOver()

	/**
	 * An unreadable, missing or malformed host makes the leaf answer nothing.
	 *
	 * @return void
	 */
	public function testAnUnreadableHostAnswersNothing(): void {
		$empty = ['items' => [], 'total' => 0, 'nextCursor' => null, 'appliedLayers' => [], 'withheld' => []];

		foreach ([new RuntimeException('db down'), [], ['not-an-object']] as $hostRows) {
			$provider = $this->makeProvider([$this->layout()], $hostRows);
			self::assertSame($empty, $provider->list('dossiq', 'Zaak', 'zaak-7'));
		}
	}//end testAnUnreadableHostAnswersNothing()

	/**
	 * Malformed rows and other registers are skipped when layouts are read.
	 *
	 * @return void
	 */
	public function testMalformedAndForeignLayoutRowsAreSkipped(): void {
		$provider = $this->makeProvider(['junk', $this->layout(['id' => 'pl-other', 'register' => 'elsewhere']), $this->layout()]);

		$listed = $provider->list('dossiq', 'Zaak', 'zaak-7', ['object' => ['id' => 'zaak-7']]);

		self::assertSame('pl-schema', $listed['items'][0]['id']);
	}//end testMalformedAndForeignLayoutRowsAreSkipped()

	/**
	 * findAll() renders its rows as entities, and a layout is served from one.
	 *
	 * @return void
	 */
	public function testARenderedLayoutRowIsServed(): void {
		$row = $this->createMock(originalClassName: ObjectEntityInterface::class);
		$row->method('getObject')->willReturn($this->layout());
		$provider = $this->makeProvider(layouts: [$row]);

		$listed = $provider->list('dossiq', 'Zaak', 'zaak-7', ['object' => ['id' => 'zaak-7']]);

		self::assertSame(expected: 1, actual: $listed['total']);
		self::assertSame(expected: 'pl-schema', actual: $listed['items'][0]['id']);
	}//end testARenderedLayoutRowIsServed()

	/**
	 * `get()` returns the composed layout by id and refuses any other id with a 404.
	 *
	 * @return void
	 */
	public function testGetReturnsTheAppliedLayoutAndRefusesAnyOther(): void {
		$provider = $this->makeProvider([$this->layout()], [['id' => 'zaak-7']]);

		self::assertSame('pl-schema', $provider->get('dossiq', 'Zaak', 'zaak-7', 'pl-schema')['id']);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('404 No published layout with that id applies to this object.');
		$provider->get('dossiq', 'Zaak', 'zaak-7', 'pl-missing');
	}//end testGetReturnsTheAppliedLayoutAndRefusesAnyOther()

	/**
	 * Update and delete are refused: layouts are authored in buildiq.
	 *
	 * @return void
	 */
	public function testUpdateAndDeleteAreRefused(): void {
		$provider = $this->makeProvider([]);

		try {
			$provider->update('dossiq', 'Zaak', 'zaak-7', 'pl-schema', ['tabs' => []]);
			self::fail('update must be refused');
		} catch (RuntimeException $e) {
			self::assertSame('A page layout is edited in buildiq, where the rules that validate it live.', $e->getMessage());
		}

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('A page layout is retired in buildiq, not deleted from a consuming app.');
		$provider->delete('dossiq', 'Zaak', 'zaak-7', 'pl-schema');
	}//end testUpdateAndDeleteAreRefused()

	/**
	 * Health names the leaf.
	 *
	 * @return void
	 */
	public function testHealthNamesTheLeaf(): void {
		self::assertSame(['status' => 'ok', 'leaf' => 'buildiq-page-layout'], $this->makeProvider([])->health());
	}//end testHealthNamesTheLeaf()

	/**
	 * A drift flag that cannot be saved is logged, and the page is still served on the base.
	 *
	 * @return void
	 */
	public function testAFailedDriftFlagIsLoggedAndTheBaseStillServed(): void {
		$drifted = $this->layout(
			[
				'id' => 'pl-team',
				'audience' => ['kind' => 'everyone', 'ref' => ''],
				'layoutDelta' => ['header' => ['titleField' => 'other']],
				'baseFingerprint' => 'stale',
				'typeProperty' => 'caseType',
				'typeValue' => 'bouw',
			]
		);
		$provider = $this->makeProvider([$this->layout(), $drifted]);

		$saved = [];
		$this->objectService->expects(self::once())->method('saveObject')->willReturnCallback(
			static function (mixed ...$args) use (&$saved) {
				$args = LegacyObjectArgs::positional(method: 'saveObject', args: $args);
				$saved = $args;
				throw new RuntimeException('locked');
			}
		);
		$this->logger->expects(self::once())->method('warning')->with(
			'Buildiq: a drifted screen override could not be flagged for review',
			['layout' => 'pl-team', 'exception' => 'locked']
		);

		$listed = $provider->list('dossiq', 'Zaak', 'zaak-7', ['object' => ['id' => 'zaak-7', 'caseType' => 'bouw']]);

		self::assertSame('pl-schema', $listed['items'][0]['id']);
		self::assertSame('drift', $listed['withheld'][0]['reason']);
		self::assertSame('pl-team', $saved[0]['id']);
		self::assertSame('needs-review', $saved[0]['status']);
		self::assertContains('layouts-register', $saved);
		self::assertContains('pageLayout', $saved);
	}//end testAFailedDriftFlagIsLoggedAndTheBaseStillServed()

	/**
	 * The override base composes the schema-wide layout under the type's whole layout.
	 *
	 * @return void
	 */
	public function testTheOverrideBaseComposesTheWholeLayoutsForEveryone(): void {
		$typed = $this->layout(
			['id' => 'pl-bouw', 'typeProperty' => 'caseType', 'typeValue' => 'bouw', 'header' => ['titleField' => 'kenmerk', 'fields' => [['field' => 'b']]]]
		);
		$provider = $this->makeProvider(
			[$this->layout(['footer' => 'schema-only']), $typed, $this->layout(['id' => 'pl-draft', 'status' => 'draft', 'footer' => 'draft'])]
		);

		$base = $provider->baseForOverride(['register' => 'dossiq', 'schema' => 'Zaak', 'typeProperty' => 'caseType', 'typeValue' => 'bouw']);

		self::assertSame('pl-bouw', $base['id']);
		self::assertSame('kenmerk', $base['header']['titleField']);
		self::assertSame('schema-only', $base['footer']);
	}//end testTheOverrideBaseComposesTheWholeLayoutsForEveryone()

	/**
	 * With nothing published the override base is empty.
	 *
	 * @return void
	 */
	public function testTheOverrideBaseIsEmptyWithNothingPublished(): void {
		self::assertSame([], $this->makeProvider([])->baseForOverride(['register' => 'dossiq', 'schema' => 'Zaak']));
	}//end testTheOverrideBaseIsEmptyWithNothingPublished()
}//end class
