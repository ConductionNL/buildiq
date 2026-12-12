<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for PageLayoutValidator's audience, override and self-uniqueness rules.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use InvalidArgumentException;
use OCA\Buildiq\Service\PageLayoutBodyRules;
use OCA\Buildiq\Service\PageLayoutValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Unknown audience kinds and fingerprint-less overrides are refused; a layout never collides with itself.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(PageLayoutValidator::class)]
#[UsesClass(PageLayoutBodyRules::class)]
final class PageLayoutValidatorAudienceCoverageTest extends TestCase {

	/**
	 * A published layout for one tuple.
	 *
	 * @param string $id The layout id.
	 *
	 * @return array<string, mixed>
	 */
	private static function layout(string $id): array {
		return [
			'id' => $id,
			'status' => 'published',
			'targetApp' => 'zaakiq',
			'register' => 'zaken',
			'schema' => 'zaak',
			'typeProperty' => 'zaaktype',
			'typeValue' => 'bezwaar',
		];

	}//end layout()

	/**
	 * An audience kind the resolver does not know is refused, naming the known kinds.
	 *
	 * @return void
	 */
	public function testUnknownAudienceKindIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Unknown audience kind "department"; expected one of everyone, group, team, portal, user, organisation.');

		(new PageLayoutValidator())->validate(layout: ['audience' => ['kind' => 'department']]);

	}//end testUnknownAudienceKindIsRefused()

	/**
	 * An override carrying a delta but no base fingerprint is refused.
	 *
	 * @return void
	 */
	public function testOverrideWithoutFingerprintIsRefused(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('without a baseFingerprint');

		(new PageLayoutValidator())->validate(layout: ['layoutDelta' => ['tabs' => []]]);

	}//end testOverrideWithoutFingerprintIsRefused()

	/**
	 * Re-saving a published layout does not collide with its own stored copy, but does with another.
	 *
	 * @return void
	 */
	public function testPublishedLayoutDoesNotCollideWithItself(): void {
		$validator = new PageLayoutValidator();

		$this->assertSame([], $validator->validate(layout: self::layout('l1'), existing: [self::layout('l1')]));

		$this->expectException(InvalidArgumentException::class);
		$validator->validate(layout: self::layout('l1'), existing: [self::layout('l1'), self::layout('l2')]);

	}//end testPublishedLayoutDoesNotCollideWithItself()

}//end class
