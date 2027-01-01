<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the wizard payload validation and its version chain.

 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\Creation;

use OCA\Buildiq\Exception\WizardCreationException;
use OCA\Buildiq\Service\Creation\CreationPayloadValidator;
use OCA\Buildiq\Service\Creation\WizardFixtures;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Service\SlugValidator;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A preset names a known chain, custom versions are normalised, and an empty name stops creation.
 */
#[CoversClass(CreationPayloadValidator::class)]
#[UsesClass(WizardCreationException::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(WizardFixtures::class)]
class CreationPayloadValidatorTest extends TestCase {
	/**
	 * A validator whose slug checks pass.
	 *
	 * @return CreationPayloadValidator
	 */
	private function validator(): CreationPayloadValidator {
		$slugs = $this->createStub(type: SlugValidator::class);
		$slugs->method('validateAppSlug')->willReturn([]);

		return new CreationPayloadValidator(
			store: new RegisterStore(
				objectService: $this->createStub(type: ObjectServiceInterface::class),
				registerMapper: $this->createStub(type: RegisterMapper::class),
				schemaMapper: $this->createStub(type: SchemaMapper::class)
			),
			slugValidator: $slugs,
			fixtures: new WizardFixtures()
		);
	}//end validator()

	/**
	 * Each preset resolves to its chain, upstream first.
	 *
	 * @return void
	 */
	public function testPresetsResolveToTheirChains(): void {
		$validator = $this->validator();

		$this->assertSame(expected: ['production'], actual: array_column($validator->resolveVersionChain(payload: ['preset' => 'single']), 'slug'));
		$this->assertSame(expected: ['development', 'production'], actual: array_column($validator->resolveVersionChain(payload: ['preset' => 'dev-prod']), 'slug'));
		$this->assertSame(
			expected: ['development', 'staging', 'production'],
			actual: array_column($validator->resolveVersionChain(payload: ['preset' => 'dev-staging-prod']), 'slug')
		);
	}//end testPresetsResolveToTheirChains()

	/**
	 * Custom versions keep only name and slug, skip entries that are not arrays, and a non-list is no chain.
	 *
	 * @return void
	 */
	public function testCustomVersionsAreNormalised(): void {
		$validator = $this->validator();

		$this->assertSame(
			expected: [['name' => 'Test', 'slug' => 'test'], ['name' => '', 'slug' => 'live']],
			actual: $validator->resolveVersionChain(payload: ['versions' => [['name' => 'Test', 'slug' => 'test', 'extra' => 1], 'junk', ['slug' => 'live']]])
		);
		$this->assertSame(expected: [], actual: $validator->resolveVersionChain(payload: ['versions' => 'nope']));
	}//end testCustomVersionsAreNormalised()

	/**
	 * An empty name is refused before anything else is checked.
	 *
	 * @return void
	 */
	public function testAnEmptyNameIsRefused(): void {
		$this->expectException(exception: WizardCreationException::class);
		$this->expectExceptionMessage(message: 'Application name must not be empty.');

		$this->validator()->validate(payload: ['name' => '', 'slug' => 'app', 'preset' => 'single']);
	}//end testAnEmptyNameIsRefused()
}//end class
