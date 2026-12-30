<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the schema reference rewrite of a pulled draft.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Service\GitHub\DraftRegisterProvisioner;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Only `schema` and `relatedSchema` values in the map are rewritten, at any depth.
 */
#[CoversClass(DraftRegisterProvisioner::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\AppTemplateCapture::class)]
class DraftRegisterProvisionerTest extends TestCase {
	/**
	 * Mapped schema references are rewritten; other keys and unmapped values stay.
	 *
	 * @return void
	 */
	public function testRewritesMappedSchemaReferencesOnly(): void {
		$provisioner = new DraftRegisterProvisioner(
			registerMapper: $this->createStub(type: RegisterMapper::class),
			schemaMapper: $this->createStub(type: SchemaMapper::class),
			logger: new NullLogger()
		);
		$manifest = [
			'pages' => [
				['schema' => 'meeting', 'title' => 'meeting'],
				['config' => ['relatedSchema' => 'motion', 'schema' => 'other']],
			],
			'schema' => 'meeting',
		];

		$rewritten = $provisioner->rewriteSchemaRefs(node: $manifest, map: ['meeting' => 'app-v1-meeting', 'motion' => 'app-v1-motion']);

		$this->assertSame(
			expected: [
				'pages' => [
					['schema' => 'app-v1-meeting', 'title' => 'meeting'],
					['config' => ['relatedSchema' => 'app-v1-motion', 'schema' => 'other']],
				],
				'schema' => 'app-v1-meeting',
			],
			actual: $rewritten
		);
		$this->assertSame(expected: 'plain', actual: $provisioner->rewriteSchemaRefs(node: 'plain', map: ['plain' => 'x']));
	}//end testRewritesMappedSchemaReferencesOnly()

	/**
	 * A template without companion schemas finds the draft register, clones nothing and attaches nothing.
	 *
	 * @return void
	 */
	public function testNoCompanionsMeansAnEmptyMap(): void {
		$registers = $this->createMock(type: RegisterMapper::class);
		$registers->expects($this->once())->method('find')->willReturn($this->createStub(type: Register::class));
		$registers->expects($this->never())->method('update');
		$provisioner = new DraftRegisterProvisioner(registerMapper: $registers, schemaMapper: $this->createStub(type: SchemaMapper::class), logger: new NullLogger());

		$map = $provisioner->reconcileCompanionSchemas(template: ['manifest' => []], appSlug: 'app', versionSlug: 'v1', registerSlug: 'reg');

		$this->assertSame(expected: [], actual: $map);
	}//end testNoCompanionsMeansAnEmptyMap()
}//end class
