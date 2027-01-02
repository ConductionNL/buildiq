<?php

/**
 * Buildiq app repo local channels test.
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

use OCA\Buildiq\Service\AppRepoLocalChannels;
use OCA\Buildiq\Service\AppRepoPayloadSafety;
use OCA\Buildiq\Tests\Unit\Support\FakeSlugResolver;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The channels an app repo takes from the app's own registers.
 */
class AppRepoLocalChannelsTest extends TestCase {

	/**
	 * Local channels over mocked mappers and a logger.
	 *
	 * @param LoggerInterface $logger The logger the channels report to.
	 *
	 * @return AppRepoLocalChannels
	 */
	private function channels(LoggerInterface $logger): AppRepoLocalChannels {
		$registerMapper = $this->createMock(RegisterMapper::class);
		$registerMapper->method('find')->willThrowException(new \RuntimeException('no register'));

		return new AppRepoLocalChannels(
			$registerMapper,
			$this->createMock(SchemaMapper::class),
			$logger,
			new FakeSlugResolver(['integriq']),
			new AppRepoPayloadSafety(),
		);
	}//end channels()

	/**
	 * An application without registers or automation store yields the three keys, all empty.
	 *
	 * @return void
	 */
	public function testAnApplicationWithoutChannelsYieldsThreeEmptyChannels(): void {
		$result = $this->channels($this->createMock(LoggerInterface::class))->collect(application: ['slug' => 'demo'], slug: 'demo');

		self::assertSame(['companions', 'dataRegisters', 'automations'], array_keys($result));
		self::assertSame([], $result['dataRegisters']);
		self::assertSame([], $result['automations']);
	}//end testAnApplicationWithoutChannelsYieldsThreeEmptyChannels()

	/**
	 * A data-register binding with an unsafe slug is refused and logged, so it never reaches the repo.
	 *
	 * @return void
	 */
	public function testAnUnsafeDataRegisterSlugIsRefusedAndLogged(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::atLeastOnce())->method('warning')->with(self::stringContains('unsafe data-register slug'));

		$result = $this->channels($logger)->collect(application: ['slug' => 'demo', 'dataRegisters' => [['register' => '../etc']]], slug: 'demo');

		self::assertSame([], $result['dataRegisters']);
	}//end testAnUnsafeDataRegisterSlugIsRefusedAndLogged()
}//end class
