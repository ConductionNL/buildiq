<?php

/**
 * Tests for PageFramingPolicy: the embed origins and device policy of a built app's page.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Dashboard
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

namespace OCA\Buildiq\Tests\Unit\Service\Dashboard;

use OCA\Buildiq\Kernel\Contracts\ManifestResolverServiceInterface;
use OCA\Buildiq\Service\Dashboard\PageFramingPolicy;
use OCA\Buildiq\Service\EmbedOrigins;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins that an app is framed only when the request asks for an embed and the framing pieces are
 * wired, and that without published apps the default feature policy stays.
 */
#[CoversClass(\OCA\Buildiq\Service\Dashboard\PageFramingPolicy::class)]
#[UsesClass(\OCA\Buildiq\Service\EmbedOrigins::class)]
class PageFramingPolicyTest extends TestCase {

	/**
	 * A request without `embed=1` is never framed, whatever the app allows.
	 *
	 * @return void
	 */
	public function testNoEmbedRequestAllowsNoOrigins(): void {
		$resolver = $this->createMock(ManifestResolverServiceInterface::class);
		$resolver->expects($this->never())->method('findApplication');
		$policy = new PageFramingPolicy(manifestResolver: $resolver, embedOrigins: new EmbedOrigins());

		$this->assertSame([], $policy->embedOriginsFor(slug: 'demo', embedRequested: false));
	}//end testNoEmbedRequestAllowsNoOrigins()

	/**
	 * Without a resolver or origin list an embed request is served as before, with no framing.
	 *
	 * @return void
	 */
	public function testUnwiredPolicyAllowsNoOrigins(): void {
		$policy = new PageFramingPolicy();

		$this->assertSame([], $policy->embedOriginsFor(slug: 'demo', embedRequested: true));
	}//end testUnwiredPolicyAllowsNoOrigins()

	/**
	 * Without published apps the feature policy stays Nextcloud's default.
	 *
	 * @return void
	 */
	public function testUnwiredPolicyKeepsTheDefaultFeaturePolicy(): void {
		$policy = new PageFramingPolicy();

		$this->assertNull($policy->deviceFeaturePolicy(slug: 'demo'));
	}//end testUnwiredPolicyKeepsTheDefaultFeaturePolicy()
}//end class
