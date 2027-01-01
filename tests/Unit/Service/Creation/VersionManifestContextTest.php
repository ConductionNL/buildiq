<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests writing a version's register and schema context into its manifest.

 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Creation;

use OCA\Buildiq\Service\Creation\VersionManifestContext;
use OCA\Buildiq\Support\PageRegisterBinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The register token becomes the version's register; non-page entries stay as they are.
 */
#[CoversClass(VersionManifestContext::class)]
#[UsesClass(PageRegisterBinding::class)]
class VersionManifestContextTest extends TestCase {
	/**
	 * The `{registerSlug}` token in a page's config becomes the version's register; other values stay.
	 *
	 * @return void
	 */
	public function testTheRegisterTokenBecomesTheVersionsRegister(): void {
		$manifest = ['pages' => [['id' => 'p', 'config' => ['register' => '{registerSlug}', 'schema' => 'meeting']]]];

		$result = (new VersionManifestContext())->substituteRegisterSlug(manifest: $manifest, registerSlug: 'openbuild-app-production');

		$this->assertSame(expected: 'openbuild-app-production', actual: $result['pages'][0]['config']['register']);
		$this->assertSame(expected: 'meeting', actual: $result['pages'][0]['config']['schema']);
	}//end testTheRegisterTokenBecomesTheVersionsRegister()

	/**
	 * A manifest without pages, or with pages that are not a list of arrays, is returned unchanged.
	 *
	 * @return void
	 */
	public function testWhatIsNotAPageIsLeftAlone(): void {
		$context = new VersionManifestContext();

		$this->assertSame(expected: ['menu' => []], actual: $context->substituteVersionContext(manifest: ['menu' => []], registerSlug: 'r', schemaSlugPrefix: 'p-'));
		$this->assertSame(expected: ['pages' => 'x'], actual: $context->substituteVersionContext(manifest: ['pages' => 'x'], registerSlug: 'r', schemaSlugPrefix: 'p-'));
	}//end testWhatIsNotAPageIsLeftAlone()
}//end class
