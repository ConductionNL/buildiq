<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ServerBundleWriter;
use OCP\App\IAppManager;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see ServerBundleWriter::requirements()}.
 *
 * The deploy/ tree it writes is asserted through the export in ExportServiceTest.
 */
final class ServerBundleWriterTest extends TestCase {
	/**
	 * REQ-BQSD-001, REQ-BQSD-004: the requirements come from the app template's
	 * info.xml and the installed OpenRegister, not from fixed numbers.
	 *
	 * @return void

	 * @spec openspec/specs/standalone-server-bundle/spec.md#scenario-the-dialog-says-what-the-server-needs
	 */
	public function testRequirementsReadTheTemplateAndTheInstalledOpenRegister(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->with('openregister')->willReturn('1.14.2');

		$xml = simplexml_load_string((string)file_get_contents(dirname(__DIR__, 3) . '/lib/Resources/template/appinfo/info.xml'));
		self::assertNotFalse($xml);

		$requirements = (new ServerBundleWriter($appManager))->requirements();

		self::assertSame((string)$xml->dependencies->nextcloud['min-version'], $requirements['nextcloud']);
		self::assertSame((string)$xml->dependencies->php['min-version'], $requirements['php']);
		self::assertNotSame('', $requirements['nextcloud']);
		self::assertSame('1.14.2', $requirements['openregister']);
		self::assertSame('PostgreSQL 16', $requirements['database']);
	}//end testRequirementsReadTheTemplateAndTheInstalledOpenRegister()

	/**
	 * REQ-BQSD-001: the template is still read when Nextcloud's external entity
	 * loader refuses every file, as lib/base.php sets it up.
	 *
	 * @return void
	 */
	public function testRequirementsSurviveANullExternalEntityLoader(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.14.2');

		$previous = libxml_get_external_entity_loader();
		libxml_set_external_entity_loader(static fn () => null);
		try {
			$requirements = (new ServerBundleWriter($appManager))->requirements();
		} finally {
			libxml_set_external_entity_loader($previous);
		}

		self::assertNotSame('', $requirements['nextcloud']);
		self::assertNotSame('', $requirements['php']);
	}//end testRequirementsSurviveANullExternalEntityLoader()

	/**
	 * A resources folder without a deploy template refuses to write a bundle.
	 *
	 * @return void
	 */
	public function testAMissingDeployTemplateIsRefused(): void {
		$missing = sys_get_temp_dir() . '/buildiq-no-resources-' . bin2hex(random_bytes(4));
		$writer  = new ServerBundleWriter($this->createMock(IAppManager::class), $missing);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Deploy template is missing: ' . $missing . '/deploy');

		$writer->write(sys_get_temp_dir());
	}//end testAMissingDeployTemplateIsRefused()
}//end class
