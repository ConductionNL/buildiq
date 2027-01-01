<?php

/**
 * ConnectorExportRun unit test.
 *
 * A connector export run summarises the files it wrote and how many connectors
 * were declared, resolved, stripped of secrets and missing.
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

use OCA\Buildiq\Service\ConnectorExportRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConnectorExportRun::class)]
final class ConnectorExportRunTest extends TestCase {

	/**
	 * A fresh run reports no files and zero counts.
	 *
	 * @return void
	 */
	public function testAFreshRunSummarisesToZero(): void {
		$this->assertSame(
			['files' => [], 'declaredCount' => 0, 'resolvedCount' => 0, 'strippedCount' => 0, 'missingCount' => 0],
			(new ConnectorExportRun())->summary()
		);
	}//end testAFreshRunSummarisesToZero()

	/**
	 * The summary reports the files and each counter under its own key, and leaves the seen set out.
	 *
	 * @return void
	 */
	public function testTheSummaryReportsEachCounter(): void {
		$run = new ConnectorExportRun();
		$run->files = ['connectors/crm.json' => '{}'];
		$run->seen = ['source/crm' => true];
		$run->declared = 4;
		$run->resolved = 3;
		$run->stripped = 2;
		$run->missing = 1;

		$this->assertSame(
			[
				'files' => ['connectors/crm.json' => '{}'],
				'declaredCount' => 4,
				'resolvedCount' => 3,
				'strippedCount' => 2,
				'missingCount' => 1,
			],
			$run->summary()
		);
	}//end testTheSummaryReportsEachCounter()
}//end class
