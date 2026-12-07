<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for ManifestBaseResolver on malformed deltas, template manifests and
 * relations stored as objects.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ManifestBaseResolver;
use OCA\Buildiq\Service\ManifestDeltaMerger;
use OCA\Buildiq\Service\ManifestDeltaShape;
use OCA\Buildiq\Service\RegisterRecordLookup;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A non-object delta merges as empty, a template without a manifest is no base, and
 * expanded relations still resolve the app's production version.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(ManifestBaseResolver::class)]
#[UsesClass(ManifestDeltaMerger::class)]
#[UsesClass(ManifestDeltaShape::class)]
final class ManifestBaseResolverShapesCoverageTest extends TestCase {

	/**
	 * Record lookup mock.
	 *
	 * @var RegisterRecordLookup&MockObject
	 */
	private RegisterRecordLookup&MockObject $records;

	/**
	 * Wire the lookup.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->records = $this->createMock(RegisterRecordLookup::class);

	}//end setUp()

	/**
	 * The resolver under test.
	 *
	 * @return ManifestBaseResolver
	 */
	private function resolver(): ManifestBaseResolver {
		return new ManifestBaseResolver(records: $this->records, logger: new NullLogger());

	}//end resolver()

	/**
	 * A delta that is not an object is treated as no change to the template's manifest.
	 *
	 * @return void
	 */
	public function testNonArrayDeltaMergesAsEmpty(): void {
		$this->records->method('bySlugOrUuid')->with('application-template', 'intake')
			->willReturn(['manifest' => ['pages' => ['home' => ['title' => 'Home']]]]);

		$result = $this->resolver()->resolveVersion(
			['manifest' => ['stored' => true], 'baseRef' => ['kind' => 'template', 'id' => 'intake'], 'manifestDelta' => 'oops']
		);

		$this->assertTrue($result['merged']);
		$this->assertSame(['pages' => ['home' => ['title' => 'Home']]], $result['manifest']);

	}//end testNonArrayDeltaMergesAsEmpty()

	/**
	 * A template without a manifest is no base: the stored manifest is served with a note.
	 *
	 * @return void
	 */
	public function testTemplateWithoutManifestServesStoredBlob(): void {
		$this->records->method('bySlugOrUuid')->willReturn(['slug' => 'intake', 'manifest' => 'not-a-manifest']);

		$result = $this->resolver()->resolveVersion(
			['manifest' => ['stored' => true], 'baseRef' => ['kind' => 'template', 'id' => 'intake']]
		);

		$this->assertFalse($result['merged']);
		$this->assertSame(['stored' => true], $result['manifest']);
		$this->assertSame(['base template:intake could not be read'], $result['diagnostics']);

	}//end testTemplateWithoutManifestServesStoredBlob()

	/**
	 * An app whose production version and the version's application are expanded objects still resolves.
	 *
	 * @return void
	 */
	public function testExpandedRelationsResolveProductionVersion(): void {
		$this->records->method('bySlugOrUuid')->with('built-app', 'permits')
			->willReturn(['uuid' => 'app-1', 'productionVersion' => ['uuid' => 'ver-9']]);
		$this->records->expects($this->once())->method('byUuid')->with('applicationVersion', 'ver-9')
			->willReturn(['application' => ['uuid' => 'app-1'], 'manifest' => ['menu' => ['a' => 1]]]);

		$result = $this->resolver()->resolveVersion(
			['baseRef' => ['kind' => 'buildiq-app', 'id' => 'permits'], 'manifestDelta' => ['menu' => ['b' => 2]]]
		);

		$this->assertTrue($result['merged']);
		$this->assertSame(['menu' => ['a' => 1, 'b' => 2]], $result['manifest']);

	}//end testExpandedRelationsResolveProductionVersion()

	/**
	 * A production version whose expanded application relation names another app is no base.
	 *
	 * @return void
	 */
	public function testExpandedRelationToAnotherAppIsNoBase(): void {
		$this->records->method('bySlugOrUuid')->willReturn(['uuid' => 'app-1', 'productionVersion' => ['id' => 'ver-9']]);
		$this->records->expects($this->once())->method('byUuid')->with('applicationVersion', 'ver-9')
			->willReturn(['application' => ['id' => 'app-2'], 'manifest' => ['menu' => []]]);

		$result = $this->resolver()->resolveVersion(
			['manifest' => ['stored' => true], 'baseRef' => ['kind' => 'buildiq-app', 'id' => 'permits']]
		);

		$this->assertFalse($result['merged']);
		$this->assertSame(['stored' => true], $result['manifest']);

	}//end testExpandedRelationToAnotherAppIsNoBase()

}//end class
