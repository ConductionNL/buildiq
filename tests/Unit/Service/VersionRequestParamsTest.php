<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests reading the versions endpoints' request parameters.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\VersionRequestParams;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\Buildiq\Support\ReleaseRequest;
use OCP\IRequest;
use OCP\IUser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The payload drops the route; release notes must be a string.
 */
#[CoversClass(VersionRequestParams::class)]
#[UsesClass(ReleaseRequest::class)]
#[UsesClass(ReleaseOverride::class)]
class VersionRequestParamsTest extends TestCase {
	/**
	 * The body is every parameter except `_route`.
	 *
	 * @return void
	 */
	public function testThePayloadDropsTheRoute(): void {
		$request = $this->createStub(type: IRequest::class);
		$request->method('getParams')->willReturn(['_route' => 'buildiq.versions.create', 'name' => 'Staging']);

		$this->assertSame(expected: ['name' => 'Staging'], actual: (new VersionRequestParams(request: $request))->collectPayload());
	}//end testThePayloadDropsTheRoute()

	/**
	 * The release is published by the caller; notes that are not a string are dropped.
	 *
	 * @return void
	 */
	public function testTheReleaseRequest(): void {
		$user = $this->createStub(type: IUser::class);
		$user->method('getUID')->willReturn('alice');
		$withNotes = $this->createStub(type: IRequest::class);
		$withNotes->method('getParam')->willReturnCallback(static fn (string $key): mixed => ($key === 'notes' ? 'First release' : null));
		$badNotes = $this->createStub(type: IRequest::class);
		$badNotes->method('getParam')->willReturnCallback(static fn (string $key): mixed => ($key === 'notes' ? ['x'] : null));

		$release = (new VersionRequestParams(request: $withNotes))->releaseRequest(user: $user);

		$this->assertSame(expected: 'alice', actual: $release->publishedBy);
		$this->assertSame(expected: 'First release', actual: $release->notes);
		$this->assertNull(actual: (new VersionRequestParams(request: $badNotes))->releaseRequest(user: $user)->notes);
	}//end testTheReleaseRequest()
}//end class
