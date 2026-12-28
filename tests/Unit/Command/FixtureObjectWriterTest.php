<?php

/**
 * FixtureObjectWriterTest
 *
 * @category  Test
 * @package   OCA\Buildiq\Tests\Unit\Command
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Command;

use OCA\Buildiq\Command\FixtureObjectWriter;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see FixtureObjectWriter}. The UUID shape is pinned in SeedHelloWorldFixtureUuidTest.
 */
class FixtureObjectWriterTest extends TestCase {
	/**
	 * An object is saved as the system, in the given register and schema, under the given uuid.
	 *
	 * @return void
	 */
	public function testAnObjectIsSavedAsTheSystemUnderItsTarget(): void {
		$saved         = $this->createMock(ObjectEntityInterface::class);
		$objectService = $this->createMock(ObjectServiceInterface::class);
		$objectService->expects($this->once())
			->method('saveObject')
			->with(
				['slug' => 'hello-world'],
				$this->callback(
					static fn (ObjectSaveOptions $options): bool => $options->target->register === 'buildiq'
						&& $options->target->schema === 'application'
						&& $options->uuid === 'abc'
				),
				false,
				false
			)
			->willReturn($saved);

		$writer = new FixtureObjectWriter($objectService);

		$this->assertSame($saved, $writer->create(register: 'buildiq', schema: 'application', data: ['slug' => 'hello-world'], uuid: 'abc'));
	}//end testAnObjectIsSavedAsTheSystemUnderItsTarget()
}//end class
