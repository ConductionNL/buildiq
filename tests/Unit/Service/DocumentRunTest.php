<?php

/**
 * DocumentRun unit test.
 *
 * A document run names the generated PDF after the object it documents.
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

use OCA\Buildiq\Service\DocumentRun;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DocumentRun::class)]
final class DocumentRunTest extends TestCase {

	/**
	 * The generated file is named after the object it documents, and nothing is stored yet.
	 *
	 * @return void
	 */
	public function testFilenameNamesTheObject(): void {
		$run = new DocumentRun(templateId: 't1', outputModes: ['file'], schemaSlug: 'case', objectUuid: 'abc-123');

		$this->assertSame('document-abc-123.pdf', $run->filename());
		$this->assertNull($run->fileRef);
		$this->assertNull($run->downloadLink);
		$this->assertSame(['file'], $run->outputModes);
	}//end testFilenameNamesTheObject()
}//end class
