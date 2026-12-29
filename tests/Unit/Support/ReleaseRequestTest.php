<?php

/**
 * ReleaseRequest unit test.
 *
 * A release request stamps the version with a UTC publish time and adds the
 * trimmed publisher and notes when given, cutting notes at 2000 characters.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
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

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Support\ReleaseRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReleaseRequest::class)]
final class ReleaseRequestTest extends TestCase {

	/**
	 * The release stamps a UTC publish time and keeps the trimmed publisher and notes.
	 *
	 * @return void
	 */
	public function testApplyStampsTimeAndKeepsPublisherAndNotes(): void {
		$before = gmdate('Y-m-d\TH:i:s\Z');

		$data = (new ReleaseRequest(publishedBy: '  sanne ', notes: "\n Fixed the form. "))->applyTo(versionData: ['version' => '1.2.0']);

		$after = gmdate('Y-m-d\TH:i:s\Z');
		$this->assertSame('1.2.0', $data['version']);
		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $data['publishedAt']);
		$this->assertGreaterThanOrEqual($before, $data['publishedAt']);
		$this->assertLessThanOrEqual($after, $data['publishedAt']);
		$this->assertSame('sanne', $data['publishedBy']);
		$this->assertSame('Fixed the form.', $data['notes']);
	}//end testApplyStampsTimeAndKeepsPublisherAndNotes()

	/**
	 * Blank publisher and notes are left out, and existing values are not overwritten by them.
	 *
	 * @return void
	 */
	public function testBlankPublisherAndNotesAreLeftOut(): void {
		$data = (new ReleaseRequest(publishedBy: '   ', notes: null))->applyTo(
			versionData: ['publishedBy' => 'earlier', 'notes' => 'kept']
		);

		$this->assertSame('earlier', $data['publishedBy']);
		$this->assertSame('kept', $data['notes']);
		$this->assertArrayHasKey('publishedAt', $data);
		$this->assertArrayNotHasKey('publishedBy', (new ReleaseRequest())->applyTo(versionData: []));
		$this->assertArrayNotHasKey('notes', (new ReleaseRequest())->applyTo(versionData: []));
	}//end testBlankPublisherAndNotesAreLeftOut()

	/**
	 * Notes longer than the limit are cut at the limit, counting characters, not bytes.
	 *
	 * @return void
	 */
	public function testLongNotesAreCutAtTheLimit(): void {
		$notes = str_repeat('é', ReleaseRequest::NOTES_MAX_LENGTH + 10);

		$data = (new ReleaseRequest(notes: $notes))->applyTo(versionData: []);

		$this->assertSame(ReleaseRequest::NOTES_MAX_LENGTH, mb_strlen($data['notes']));
		$this->assertSame(str_repeat('é', ReleaseRequest::NOTES_MAX_LENGTH), $data['notes']);
	}//end testLongNotesAreCutAtTheLimit()
}//end class
