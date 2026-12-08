<?php

/**
 * Buildiq ChannelApplyReport tests
 *
 * The report's job is to make a dropped item impossible to hide, so these tests
 * are mostly about the failure direction: an unbalanced report MUST throw, and a
 * wholesale channel skip MUST keep its declared count rather than collapsing to
 * zero. A report that only ever gets asserted on the happy path would not have
 * caught the silent 64-skill cap this programme already shipped once.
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
 *
 * @spec openspec/specs/app-channel-application/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ChannelApplyReport;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests for the channel apply report.
 */
class ChannelApplyReportTest extends TestCase {
	/**
	 * A balanced channel renders.
	 *
	 * @return void
	 */
	public function testBalancedChannelRenders(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'connectors', declared: 3);
		$report->recordCreated(channel: 'connectors', item: 'source/a');
		$report->recordSkipped(channel: 'connectors', item: 'source/b', reason: ChannelApplyReport::REASON_EXISTS);
		$report->recordFailed(channel: 'connectors', item: 'source/c', reason: 'boom');

		$out = $report->toArray();

		self::assertSame(3, $out['channels']['connectors']['declared']);
		self::assertSame(1, $out['channels']['connectors']['created']);
		self::assertSame(1, $out['channels']['connectors']['skipped']);
		self::assertSame(1, $out['channels']['connectors']['failed']);

	}//end testBalancedChannelRenders()

	/**
	 * An item that was declared but never accounted for MUST throw rather than
	 * render a plausible-looking report. This is the whole point of the class.
	 *
	 * @return void
	 */
	public function testDroppedItemThrowsRatherThanRendering(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'connectors', declared: 2);
		$report->recordCreated(channel: 'connectors', item: 'source/a');
		// 'source/b' is never recorded — exactly what a silent drop looks like.
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessageMatches('/does not balance/');

		$report->toArray();

	}//end testDroppedItemThrowsRatherThanRendering()

	/**
	 * Skipping a whole channel keeps the declared count. Reporting `declared: 0`
	 * because the handler was missing is the same lie as dropping the items.
	 *
	 * @return void
	 */
	public function testSkippedChannelKeepsItsDeclaredCount(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'skills', declared: 94);
		$report->skipChannel(channel: 'skills', reason: 'hermiq-unavailable');

		$out = $report->toArray();

		self::assertSame(94, $out['channels']['skills']['declared']);
		self::assertSame(94, $out['channels']['skills']['skipped']);
		self::assertSame(0, $out['channels']['skills']['created']);
		self::assertSame('skipped', $out['channels']['skills']['status']);
		self::assertSame('hermiq-unavailable', $out['channels']['skills']['reason']);

	}//end testSkippedChannelKeepsItsDeclaredCount()

	/**
	 * Truncated items stay inside the balance identity AND are separately
	 * visible, so hitting a bound can never read as "there was nothing more".
	 *
	 * @return void
	 */
	public function testTruncationIsCountedAndStaysBalanced(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'automations', declared: 3);
		$report->recordCreated(channel: 'automations', item: 'a');
		$report->recordTruncated(channel: 'automations', item: 'b');
		$report->recordTruncated(channel: 'automations', item: 'c');

		$out = $report->toArray();

		self::assertSame(2, $out['channels']['automations']['truncated']);
		self::assertSame(2, $out['channels']['automations']['skipped']);
		self::assertSame(
			$out['channels']['automations']['declared'],
			($out['channels']['automations']['created'] + $out['channels']['automations']['skipped'] + $out['channels']['automations']['failed'])
		);

	}//end testTruncationIsCountedAndStaysBalanced()

	/**
	 * Credential gaps are collected per credential, de-duplicated per connector.
	 *
	 * @return void
	 */
	public function testNeedsCredentialsAreCollected(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'connectors', declared: 0);
		$report->needsCredential(credential: 'doffin', connector: 'source/a');
		$report->needsCredential(credential: 'doffin', connector: 'source/a');
		$report->needsCredential(credential: 'doffin', connector: 'source/b');

		$out = $report->toArray();

		self::assertSame(['source/a', 'source/b'], $out['needsCredentials']['doffin']);

	}//end testNeedsCredentialsAreCollected()

	/**
	 * Flows waiting for a runAs are listed once each, sorted, and empty by default.
	 *
	 * @return void
	 */
	public function testNeedsRunAsIsListedOncePerFlow(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'flows', declared: 4);
		$report->recordCreated(channel: 'flows', item: 'flows/sequencer', needs: ChannelApplyReport::NEEDS_RUN_AS);
		$report->recordCreated(channel: 'flows', item: 'flows/dispatch', needs: ChannelApplyReport::NEEDS_RUN_AS);
		$report->recordCreated(channel: 'flows', item: 'flows/sequencer', needs: ChannelApplyReport::NEEDS_RUN_AS);
		$report->recordCreated(channel: 'flows', item: 'flows/plain');

		$out = $report->toArray();

		self::assertSame(expected: ['flows/dispatch', 'flows/sequencer'], actual: $out['needsRunAs']);
		self::assertSame(expected: [], actual: (new ChannelApplyReport())->toArray()['needsRunAs']);

	}//end testNeedsRunAsIsListedOncePerFlow()

	/**
	 * A recorded warning renders verbatim at the top level, distinct from
	 * `needsCredentials` — a warning is about the credential used for the
	 * REQUEST ITSELF lacking a scope, not a data-level `credentialRef`.
	 *
	 * @return void
	 */
	public function testWarningsRenderAtTheTopLevel(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'skills', declared: 3);
		$report->skipChannel(channel: 'skills', reason: 'credential-missing-hermiq-scope');
		$report->addWarning(
			code: 'credential-missing-hermiq-scope',
			channel: 'skills',
			message: 'This repository declares 3 skill(s) but the credential lacks hermiq scope.'
		);

		$out = $report->toArray();

		self::assertCount(1, $out['warnings']);
		self::assertSame('credential-missing-hermiq-scope', $out['warnings'][0]['code']);
		self::assertSame('skills', $out['warnings'][0]['channel']);
		self::assertStringContainsString('hermiq scope', $out['warnings'][0]['message']);

	}//end testWarningsRenderAtTheTopLevel()

	/**
	 * A report with no warnings still renders an empty (not missing) list, so
	 * a caller never has to guess whether the key is present.
	 *
	 * @return void
	 */
	public function testNoWarningsRendersEmptyList(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'connectors', declared: 0);

		$out = $report->toArray();

		self::assertSame([], $out['warnings']);

	}//end testNoWarningsRendersEmptyList()

	/**
	 * Skipping a channel that was never declared declares it with nothing in it.
	 *
	 * @return void
	 */
	public function testSkippingAnUndeclaredChannelDeclaresIt(): void {
		$report = new ChannelApplyReport();
		$report->skipChannel(channel: 'skills', reason: 'hermiq-unavailable');

		$out = $report->toArray();

		self::assertSame(0, $out['channels']['skills']['declared']);
		self::assertSame('skipped', $out['channels']['skills']['status']);
		self::assertSame('hermiq-unavailable', $out['channels']['skills']['reason']);
	}//end testSkippingAnUndeclaredChannelDeclaresIt()

	/**
	 * Recording an item on an undeclared channel declares it with zero items and
	 * counts the item, so the report refuses to balance rather than drop it.
	 *
	 * @return void
	 */
	public function testRecordingOnAnUndeclaredChannelCountsTheItem(): void {
		$report = new ChannelApplyReport();
		$report->recordFailed(channel: 'extra', item: 'x1', reason: 'boom');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('declared 0 but accounted for 1 (created 0, skipped 0, failed 1)');
		$report->toArray();
	}//end testRecordingOnAnUndeclaredChannelCountsTheItem()
}//end class
