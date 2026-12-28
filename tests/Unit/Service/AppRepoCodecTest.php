<?php

/**
 * Unit tests for AppRepoCodec: the pair of serializer and parser it carries.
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
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppRepoCodec;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\AppRepoSerializer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for AppRepoCodec.
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */
#[CoversClass(\OCA\Buildiq\Service\AppRepoCodec::class)]
class AppRepoCodecTest extends TestCase {

	/**
	 * The codec exposes exactly the serializer and parser it was built with.
	 *
	 * @return void
	 */
	public function testItCarriesTheSerializerAndParser(): void {
		$serializer = $this->createMock(AppRepoSerializer::class);
		$parser = $this->createMock(AppRepoParser::class);

		$codec = new AppRepoCodec($serializer, $parser);

		$this->assertSame($serializer, $codec->serializer);
		$this->assertSame($parser, $codec->parser);
	}//end testItCarriesTheSerializerAndParser()
}//end class
