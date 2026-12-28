<?php

/**
 * Tests for RuleEvaluationOptions: the flags an evaluation mode and PII setting stand for.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Kernel
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Kernel;

use OCA\Buildiq\Kernel\Values\EvaluationMode;
use OCA\Buildiq\Kernel\Values\PiiMasking;
use OCA\Buildiq\Kernel\Values\RuleEvaluationOptions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins that a live run acts, that a dry run and a preview both suppress actions, that only a
 * preview skips the log, and that PII is masked unless the caller asks for the raw payload.
 */
#[CoversClass(\OCA\Buildiq\Kernel\Values\RuleEvaluationOptions::class)]
class RuleEvaluationOptionsTest extends TestCase {

	/**
	 * The defaults are a live run with PII masked and no pinned version.
	 *
	 * @return void
	 */
	public function testDefaultsAreALiveMaskedRun(): void {
		$options = new RuleEvaluationOptions();

		$this->assertNull($options->version);
		$this->assertFalse($options->dryRun);
		$this->assertFalse($options->preview);
		$this->assertTrue($options->maskPii);
		$this->assertSame('', $options->callerApp);
	}//end testDefaultsAreALiveMaskedRun()

	/**
	 * A dry run suppresses actions but is still logged.
	 *
	 * @return void
	 */
	public function testDryRunSuppressesActionsButStaysLogged(): void {
		$options = new RuleEvaluationOptions(mode: EvaluationMode::DryRun);

		$this->assertTrue($options->dryRun);
		$this->assertFalse($options->preview);
	}//end testDryRunSuppressesActionsButStaysLogged()

	/**
	 * A preview suppresses actions and skips the log.
	 *
	 * @return void
	 */
	public function testPreviewIsADryRunThatIsNotLogged(): void {
		$options = new RuleEvaluationOptions(mode: EvaluationMode::Preview);

		$this->assertTrue($options->dryRun);
		$this->assertTrue($options->preview);
	}//end testPreviewIsADryRunThatIsNotLogged()

	/**
	 * The raw setting turns masking off, and the pinned version and caller travel with it.
	 *
	 * @return void
	 */
	public function testRawPiiAndPinnedVersion(): void {
		$options = new RuleEvaluationOptions(version: '2.0.0', pii: PiiMasking::Raw, callerApp: 'pipelinq');

		$this->assertFalse($options->maskPii);
		$this->assertSame('2.0.0', $options->version);
		$this->assertSame('pipelinq', $options->callerApp);
	}//end testRawPiiAndPinnedVersion()
}//end class
