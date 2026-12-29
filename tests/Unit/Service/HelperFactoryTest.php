<?php

/**
 * HelperFactory unit test.
 *
 * The helper factory builds the concrete helper behind each contract, a new one
 * on every call.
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

use OCA\Buildiq\Service\AppTemplateCapture;
use OCA\Buildiq\Service\CompanionSchemaCollector;
use OCA\Buildiq\Service\GitHub\SyncRequestParams;
use OCA\Buildiq\Service\HelperFactory;
use OCA\Buildiq\Service\RegistrationFormPresenter;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(HelperFactory::class)]
#[UsesClass(AppTemplateCapture::class)]
#[UsesClass(CompanionSchemaCollector::class)]
#[UsesClass(SyncRequestParams::class)]
#[UsesClass(RegistrationFormPresenter::class)]
final class HelperFactoryTest extends TestCase {

	/**
	 * Each factory method builds the concrete helper behind its contract.
	 *
	 * @return void
	 */
	public function testEachMethodBuildsItsHelper(): void {
		$factory = new HelperFactory();

		$this->assertInstanceOf(
			CompanionSchemaCollector::class,
			$factory->companionSchemaCollector(
				registerMapper: $this->createMock(RegisterMapper::class),
				schemaMapper: $this->createMock(SchemaMapper::class),
				logger: $this->createMock(LoggerInterface::class)
			)
		);
		$this->assertInstanceOf(AppTemplateCapture::class, $factory->appTemplateCapture());
		$this->assertInstanceOf(SyncRequestParams::class, $factory->syncRequestParams(request: $this->createMock(IRequest::class)));
		$this->assertInstanceOf(RegistrationFormPresenter::class, $factory->registrationFormPresenter());
	}//end testEachMethodBuildsItsHelper()

	/**
	 * Every call builds a new helper, so no state is shared between callers.
	 *
	 * @return void
	 */
	public function testEveryCallBuildsANewHelper(): void {
		$factory = new HelperFactory();

		$this->assertNotSame($factory->appTemplateCapture(), $factory->appTemplateCapture());
		$this->assertNotSame($factory->registrationFormPresenter(), $factory->registrationFormPresenter());
	}//end testEveryCallBuildsANewHelper()
}//end class
