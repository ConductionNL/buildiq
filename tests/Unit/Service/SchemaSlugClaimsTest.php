<?php

/**
 * SchemaSlugClaims unit test.
 *
 * Each schema slug may be declared by one file of an app repository; a second
 * file declaring the same slug is refused with schema_slug_duplicate naming both.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\\Buildiq\\Tests\\Unit\\Service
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

use OCA\Buildiq\Exception\AppRepoParseException;
use OCA\Buildiq\Service\SchemaSlugClaims;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SchemaSlugClaims::class)]
#[UsesClass(AppRepoParseException::class)]
final class SchemaSlugClaimsTest extends TestCase {

	/**
	 * Different slugs, and the same path for different slugs, are all accepted.
	 *
	 * @return void
	 */
	public function testDistinctSlugsAreAccepted(): void {
		$claims = new SchemaSlugClaims();

		$claims->claim(slug: 'case', path: 'schemas/case.json');
		$claims->claim(slug: 'task', path: 'schemas/task.json');
		$claims->claim(slug: 'note', path: 'schemas/case.json');

		$this->addToAssertionCount(1);
	}//end testDistinctSlugsAreAccepted()

	/**
	 * A second file declaring a claimed slug is refused, naming both files.
	 *
	 * @return void
	 */
	public function testASecondDeclarationOfASlugIsRefused(): void {
		$claims = new SchemaSlugClaims();
		$claims->claim(slug: 'case', path: 'schemas/case.json');

		try {
			$claims->claim(slug: 'case', path: 'register.d/extra.json');
			$this->fail('A duplicate slug must be refused.');
		} catch (AppRepoParseException $e) {
			$this->assertSame('schema_slug_duplicate', $e->getErrorCode());
			$this->assertSame('register.d/extra.json', $e->getFilePath());
			$this->assertSame(
				'schema slug "case" is declared by both schemas/case.json and register.d/extra.json.',
				$e->getMessage()
			);
		}
	}//end testASecondDeclarationOfASlugIsRefused()

	/**
	 * Claims belong to one instance: a fresh one accepts a slug another instance holds.
	 *
	 * @return void
	 */
	public function testClaimsAreKeptPerInstance(): void {
		(new SchemaSlugClaims())->claim(slug: 'case', path: 'a.json');
		(new SchemaSlugClaims())->claim(slug: 'case', path: 'b.json');

		$this->addToAssertionCount(1);
	}//end testClaimsAreKeptPerInstance()
}//end class
