<?php

/**
 * Unit tests for SlugValidator.
 *
 * Covers spec `buildiq-app-creation-wizard` REQ-OBWIZ-005 and
 * REQ-OBWIZ-006:
 *   - Valid app + version slugs
 *   - Leading-underscore rejection
 *   - Invalid-character rejection
 *   - Too-short rejection (single character)
 *   - Duplicate-slug detection in chain (no dup, single dup, multiple dups)
 *   - Edge cases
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

use OCA\Buildiq\Service\SlugValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SlugValidator.
 */
class SlugValidatorTest extends TestCase {
	private SlugValidator $validator;

	/**
	 * Set up the SUT.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->validator = new SlugValidator();
	}//end setUp()

	// -------------------------------------------------------------------------
	// validateAppSlug
	// -------------------------------------------------------------------------

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function validAppSlugReturnsEmptyArray(): void {
		self::assertSame([], $this->validator->validateAppSlug('my-cool-app'));
		self::assertSame([], $this->validator->validateAppSlug('helloworld'));
		self::assertSame([], $this->validator->validateAppSlug('ab'));
		self::assertSame([], $this->validator->validateAppSlug('a1-b2-c3'));
	}//end validAppSlugReturnsEmptyArray()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function emptyAppSlugReturnsSlugEmptyError(): void {
		$result = $this->validator->validateAppSlug('');
		self::assertSame('slug_empty', $result['code']);
	}//end emptyAppSlugReturnsSlugEmptyError()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function singleCharAppSlugIsRejected(): void {
		// Pattern requires minimum 2 chars: [a-z0-9][a-z0-9-]*[a-z0-9]
		$result = $this->validator->validateAppSlug('a');
		self::assertNotEmpty($result);
		self::assertArrayHasKey('code', $result);
	}//end singleCharAppSlugIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function appSlugWithInvalidCharsIsRejected(): void {
		$result = $this->validator->validateAppSlug('my app!');
		self::assertSame('slug_invalid', $result['code']);
	}//end appSlugWithInvalidCharsIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function appSlugWithUppercaseIsRejected(): void {
		$result = $this->validator->validateAppSlug('MyApp');
		self::assertNotEmpty($result);
	}//end appSlugWithUppercaseIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function appSlugStartingWithHyphenIsRejected(): void {
		$result = $this->validator->validateAppSlug('-my-app');
		self::assertNotEmpty($result);
	}//end appSlugStartingWithHyphenIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function appSlugEndingWithHyphenIsRejected(): void {
		$result = $this->validator->validateAppSlug('my-app-');
		self::assertNotEmpty($result);
	}//end appSlugEndingWithHyphenIsRejected()

	/**
	 * An app slug ending in `-dark` is reserved — it collides with the
	 * dark-variant icon route /icons/{slug}-dark.svg.
	 *
	 *
	 * @return void
	 */
	#[Test]
	public function appSlugEndingInDarkIsReserved(): void {
		$result = $this->validator->validateAppSlug('my-app-dark');
		self::assertSame('slug_reserved_dark_suffix', $result['code']);
		self::assertStringContainsString('-dark', $result['message']);
	}//end appSlugEndingInDarkIsReserved()

	/**
	 * Only the exact `-dark` SUFFIX is reserved: 'dark' elsewhere in the slug
	 * (or as a hyphenless substring) is fine.
	 *
	 *
	 * @return void
	 */
	#[Test]
	public function appSlugWithDarkNotAsSuffixIsAllowed(): void {
		self::assertSame([], $this->validator->validateAppSlug('dark-mode'));
		self::assertSame([], $this->validator->validateAppSlug('mydark'));
		self::assertSame([], $this->validator->validateAppSlug('dark'));
		self::assertSame([], $this->validator->validateAppSlug('dark-theme-app'));
	}//end appSlugWithDarkNotAsSuffixIsAllowed()

	// -------------------------------------------------------------------------
	// validateVersionSlug
	// -------------------------------------------------------------------------

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function validVersionSlugReturnsEmptyArray(): void {
		self::assertSame([], $this->validator->validateVersionSlug('production'));
		self::assertSame([], $this->validator->validateVersionSlug('development'));
		self::assertSame([], $this->validator->validateVersionSlug('dev-staging'));
	}//end validVersionSlugReturnsEmptyArray()

	/**
	 * The `-dark` reservation is APP-slug-specific: version slugs never appear
	 * in icon routes, so a `-dark`-suffixed version slug stays valid.
	 *
	 *
	 * @return void
	 */
	#[Test]
	public function versionSlugEndingInDarkIsAllowed(): void {
		self::assertSame([], $this->validator->validateVersionSlug('v1-dark'));
	}//end versionSlugEndingInDarkIsAllowed()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function leadingUnderscoreVersionSlugIsRejected(): void {
		$result = $this->validator->validateVersionSlug('_internal');
		self::assertSame('slug_leading_underscore', $result['code']);
		self::assertStringContainsString('reserved for buildiq system use', $result['message']);
	}//end leadingUnderscoreVersionSlugIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function singleUnderscoreVersionSlugIsRejected(): void {
		$result = $this->validator->validateVersionSlug('_');
		self::assertSame('slug_leading_underscore', $result['code']);
	}//end singleUnderscoreVersionSlugIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function invalidCharsVersionSlugIsRejected(): void {
		$result = $this->validator->validateVersionSlug('my version!');
		self::assertSame('slug_invalid', $result['code']);
	}//end invalidCharsVersionSlugIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function singleCharVersionSlugIsRejected(): void {
		$result = $this->validator->validateVersionSlug('a');
		self::assertNotEmpty($result);
	}//end singleCharVersionSlugIsRejected()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function emptyVersionSlugReturnsSlugEmptyError(): void {
		$result = $this->validator->validateVersionSlug('');
		self::assertSame('slug_empty', $result['code']);
	}//end emptyVersionSlugReturnsSlugEmptyError()

	// -------------------------------------------------------------------------
	// validateChainSlugs
	// -------------------------------------------------------------------------

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function uniqueChainSlugsReturnEmptyArray(): void {
		self::assertSame([], $this->validator->validateChainSlugs(['development', 'staging', 'production']));
	}//end uniqueChainSlugsReturnEmptyArray()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function singleItemChainReturnsEmptyArray(): void {
		self::assertSame([], $this->validator->validateChainSlugs(['production']));
	}//end singleItemChainReturnsEmptyArray()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function duplicateChainSlugReturnsErrorWithRows(): void {
		$result = $this->validator->validateChainSlugs(['staging', 'production', 'staging']);
		self::assertSame('duplicate_version_slug', $result['code']);
		self::assertSame('staging', $result['slug']);
		self::assertContains(0, $result['rows']);
		self::assertContains(2, $result['rows']);
	}//end duplicateChainSlugReturnsErrorWithRows()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function firstDuplicateIsReportedWhenMultipleDuplicatesExist(): void {
		$result = $this->validator->validateChainSlugs(['staging', 'production', 'staging', 'production']);
		self::assertSame('duplicate_version_slug', $result['code']);
		// The first duplicate slug found is reported.
		self::assertContains($result['slug'], ['staging', 'production']);
	}//end firstDuplicateIsReportedWhenMultipleDuplicatesExist()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function duplicateCheckIsCaseInsensitive(): void {
		// Slugs are normalised to lowercase — 'Staging' and 'staging' collide.
		$result = $this->validator->validateChainSlugs(['Staging', 'staging']);
		self::assertSame('duplicate_version_slug', $result['code']);
		self::assertSame('staging', $result['slug']);
	}//end duplicateCheckIsCaseInsensitive()

	/**
	 *
	 * @return void
	 */
	#[Test]
	public function emptyChainReturnsEmptyArray(): void {
		self::assertSame([], $this->validator->validateChainSlugs([]));
	}//end emptyChainReturnsEmptyArray()
}//end class
