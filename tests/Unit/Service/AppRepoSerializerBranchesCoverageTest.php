<?php

/**
 * Fallback branches of AppRepoSerializer: connector lookups that fail, automations
 * that cannot be read, icon references and the descriptor's optional keys.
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

use OCA\Buildiq\Service\AppRepoPayloadSafety;
use OCA\Buildiq\Service\AppRepoSerializer;
use OCA\Buildiq\Service\AutomationChannelCollector;
use OCA\Buildiq\Service\ConnectorChannelCollector;
use OCA\Buildiq\Service\ConnectorExportRun;
use OCA\Buildiq\Service\ConnectorReference;
use OCA\Buildiq\Service\LocatedConnector;
use OCA\Buildiq\Service\RepoDescriptor;
use OCA\Buildiq\Service\TemplateRepoSerializer;
use OCA\Buildiq\Tests\Unit\Support\FakeSlugResolver;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Branches of AppRepoSerializer the round-trip tests do not reach.
 */
#[CoversClass(AppRepoSerializer::class)]
#[UsesClass(AppRepoPayloadSafety::class)]
#[UsesClass(ConnectorExportRun::class)]
#[UsesClass(ConnectorReference::class)]
#[UsesClass(LocatedConnector::class)]
#[UsesClass(RepoDescriptor::class)]
#[UsesClass(TemplateRepoSerializer::class)]
class AppRepoSerializerBranchesCoverageTest extends TestCase {

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Shared doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->logger = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The serializer under test.
	 *
	 * @param ObjectServiceInterface|null $objects The object service, if any.
	 * @param array<int,string>           $present The registers present on the instance.
	 *
	 * @return AppRepoSerializer
	 */
	private function serializer(?ObjectServiceInterface $objects, array $present = ['integriq', 'buildiq']): AppRepoSerializer {
		$schemaMapper = $this->createMock(SchemaMapper::class);
		return new AppRepoSerializer(
			$this->createMock(RegisterMapper::class),
			$schemaMapper,
			$this->logger,
			new TemplateRepoSerializer($schemaMapper, $this->logger),
			new FakeSlugResolver($present),
			$objects
		);
	}//end serializer()

	/**
	 * The connector collector under test, built the way the serializer builds its default one.
	 *
	 * @param ObjectServiceInterface|null $objects The object service, if any.
	 * @param array<int,string>           $present The registers present on the instance.
	 *
	 * @return ConnectorChannelCollector
	 */
	private function collector(?ObjectServiceInterface $objects, array $present = ['integriq', 'buildiq']): ConnectorChannelCollector {
		return new ConnectorChannelCollector($this->logger, new FakeSlugResolver($present), $objects);
	}//end collector()

	/**
	 * The automation collector under test.
	 *
	 * @param ObjectServiceInterface|null $objects The object service, if any.
	 *
	 * @return AutomationChannelCollector
	 */
	private function automations(?ObjectServiceInterface $objects): AutomationChannelCollector {
		return new AutomationChannelCollector($this->logger, new FakeSlugResolver(['integriq', 'buildiq']), $objects);
	}//end automations()

	/**
	 * Call a private method of an object.
	 *
	 * @param AppRepoSerializer $serializer The serializer.
	 * @param string            $method     The method name.
	 * @param mixed             ...$args    The named arguments.
	 *
	 * @return mixed
	 */
	private static function call(object $serializer, string $method, mixed ...$args): mixed {
		return (new ReflectionMethod($serializer::class, $method))->invoke($serializer, ...$args);
	}//end call()

	/**
	 * A connector cannot be found without an object service, without the connector register,
	 * or when the lookup throws; each named failure is logged.
	 *
	 * @return void
	 */
	public function testFindConnectorFailures(): void {
		self::assertNull(self::call($this->collector(null), 'findConnector', kind: 'source', uuid: 'u-1'));

		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('find')->willThrowException(new RuntimeException('db down'));
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
			$warnings[] = $message;
		});

		self::assertNull(self::call($this->collector($objects, present: []), 'findConnector', kind: 'source', uuid: 'u-1'));
		self::assertNull(self::call($this->collector($objects), 'findConnector', kind: 'source', uuid: 'u-1'));

		self::assertCount(2, $warnings);
		self::assertStringContainsString('the connector register is not on this instance', $warnings[0]);
		self::assertStringContainsString('"source/u-1"', $warnings[0]);
		self::assertStringContainsString('could not be resolved: db down', $warnings[1]);
	}//end testFindConnectorFailures()

	/**
	 * An object without its own uuid is identified by the reference's uuid.
	 *
	 * @return void
	 */
	public function testLocateConnectorFallsBackToTheReferenceUuid(): void {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('getUuid')->willReturn(null);
		$entity->method('getObject')->willReturn(['slug' => 'src']);
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('find')->willReturn($entity);

		$located = self::call($this->collector($objects), 'locateConnector', reference: new ConnectorReference(kind: 'source', uuid: 'ref-uuid'));

		self::assertInstanceOf(LocatedConnector::class, $located);
		self::assertSame('ref-uuid', $located->identity);
		self::assertSame(['slug' => 'src'], $located->object);
	}//end testLocateConnectorFallsBackToTheReferenceUuid()

	/**
	 * A run whose channel is full follows no further references.
	 *
	 * @return void
	 */
	public function testFullChannelFollowsNoReferences(): void {
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->expects(self::never())->method('find');
		$run = new ConnectorExportRun();
		$run->files = array_fill(0, 256, 'x');
		$located = new LocatedConnector(
			reference: new ConnectorReference(kind: 'synchronization', uuid: 's-1'),
			object: ['sourceId' => 'src-1', 'sourceTargetMapping' => 'map-1'],
			identity: 's-1'
		);

		self::assertSame(0, self::call($this->collector($objects), 'collectDirectReferences', run: $run, located: $located));
	}//end testFullChannelFollowsNoReferences()

	/**
	 * Unreadable automations are none; an entity's object and an array are kept, anything else
	 * and an unsafe slug are left out.
	 *
	 * @return void
	 */
	public function testCollectAutomations(): void {
		$failing = $this->createMock(ObjectServiceInterface::class);
		$failing->method('findAll')->willThrowException(new RuntimeException('nope'));
		$this->logger->expects(self::once())->method('debug')->with(self::stringContains('automations for "my-app" not resolvable: nope'));
		self::assertSame([], self::call($this->automations($failing), 'collect', slug: 'my-app'));

		$entity = new class {
			/**
			 * The object payload.
			 *
			 * @return array<string,mixed>
			 */
			public function getObject(): array {
				return ['slug' => 'from-entity', 'n' => 1];
			}//end getObject()
		};
		$objects = $this->createMock(ObjectServiceInterface::class);
		$objects->method('findAll')->willReturn([$entity, ['slug' => 'from-array'], 'junk', ['slug' => '../escape']]);

		self::assertSame(
			['from-entity' => ['slug' => 'from-entity', 'n' => 1], 'from-array' => ['slug' => 'from-array']],
			self::call($this->automations($objects), 'collect', slug: 'my-app')
		);
	}//end testCollectAutomations()

	/**
	 * The descriptor carries icons, a hybrid's baseRef and falls back on the manifest's category.
	 *
	 * @return void
	 */
	public function testDescriptorOptionalKeys(): void {
		$serializer = $this->serializer(null);
		$descriptor = self::call(
			$serializer,
			'buildDescriptor',
			application: [
				'slug' => 'a',
				'appType' => 'hybrid',
				'baseRef' => ['repo' => 'x/y', 'ref' => 'main'],
				'icon' => ['ref' => 'logo.svg'],
				'iconDark' => ['ref' => 'img/dark.svg'],
			],
			version: ['semver' => '1.2.3'],
			manifest: ['category' => 'finance']
		);

		self::assertSame(['ref' => 'img/logo.svg'], $descriptor['icon']);
		self::assertSame(['ref' => 'img/dark.svg'], $descriptor['iconDark']);
		self::assertSame(['repo' => 'x/y', 'ref' => 'main'], $descriptor['baseRef']);
		self::assertSame('finance', $descriptor['category']);
		self::assertSame('1.2.3', $descriptor['version']);
		self::assertSame('a', $descriptor['name']);
	}//end testDescriptorOptionalKeys()

	/**
	 * Icon references: none, empty, already scoped, a bare filename, and a foreign path.
	 *
	 * @return void
	 */
	public function testIconRef(): void {
		$serializer = $this->serializer(null);
		$ref = static fn (mixed $icon): ?string => self::call($serializer, 'iconRef', icon: $icon, fallback: 'img/icon.svg');

		self::assertNull($ref(null));
		self::assertNull($ref(['ref' => '  ']));
		self::assertSame('img/a.svg', $ref(['ref' => 'img/a.svg']));
		self::assertSame('img/a.svg', $ref(['ref' => 'a.svg']));
		self::assertSame('img/icon.svg', $ref(['ref' => 'assets/a.svg']));
	}//end testIconRef()

	/**
	 * A payload that cannot be encoded becomes an empty object, with a warning.
	 *
	 * @return void
	 */
	public function testEncodeFailureIsAnEmptyObject(): void {
		$this->logger->expects(self::once())->method('warning')->with('Buildiq AppRepoSerializer: JSON encode failed for a repo file.');

		self::assertSame("{}\n", self::call($this->serializer(null), 'encode', data: ['bad' => "\xB1\x31"]));
	}//end testEncodeFailureIsAnEmptyObject()
}//end class
