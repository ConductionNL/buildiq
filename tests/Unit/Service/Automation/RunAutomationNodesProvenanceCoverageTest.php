<?php

/**
 * A run-automation target whose provenance is not a block has no flow yet.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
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

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\RunAutomationNodes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A missing or malformed provenance block is refused as "no flow yet", named after the target.
 */
#[CoversClass(RunAutomationNodes::class)]
#[UsesClass(UnsupportedAutomationCombinationException::class)]
class RunAutomationNodesProvenanceCoverageTest extends TestCase {

	/**
	 * A target of the same app with no provenance block, or a string one, is refused by its slug.
	 *
	 * @return void
	 */
	public function testATargetWithoutAProvenanceBlockHasNoFlow(): void {
		foreach ([null, 'flow-7'] as $provenance) {
			$nodes = new RunAutomationNodes(
				automation: ['id' => 'own', 'applicationSlug' => 'permits'],
				targets: ['t-1' => ['slug' => 'check-address', 'applicationSlug' => 'permits', 'provenance' => $provenance]]
			);

			try {
				$nodes->build(action: ['type' => 'run-automation', 'automation' => 't-1'], index: 0);
				self::fail('Expected a refusal.');
			} catch (UnsupportedAutomationCombinationException $e) {
				self::assertSame('The automation "check-address" has no flow yet; compile it before another automation runs it.', $e->getMessage());
			}
		}
	}//end testATargetWithoutAProvenanceBlockHasNoFlow()
}//end class
