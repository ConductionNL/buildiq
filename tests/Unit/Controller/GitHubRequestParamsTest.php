<?php

/**
 * Unit tests for GitHubRequestParams.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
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

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\GitHubRequestParams;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see GitHubRequestParams}.
 */
final class GitHubRequestParamsTest extends TestCase {

	/**
	 * A request answering the given value for every parameter.
	 *
	 * @param mixed $value The parameter value.
	 *
	 * @return IRequest
	 */
	private function requestWith(mixed $value): IRequest {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturn($value);
		return $request;

	}//end requestWith()

	/**
	 * Only a string is a search query; anything else is no query.
	 *
	 * @return void
	 */
	public function testSearchQueryKeepsStringsOnly(): void {
		self::assertSame('subsidie', (new GitHubRequestParams(request: $this->requestWith('subsidie')))->searchQuery());
		self::assertSame('', (new GitHubRequestParams(request: $this->requestWith('')))->searchQuery());
		self::assertNull((new GitHubRequestParams(request: $this->requestWith(null)))->searchQuery());
		self::assertNull((new GitHubRequestParams(request: $this->requestWith(['a'])))->searchQuery());

	}//end testSearchQueryKeepsStringsOnly()

	/**
	 * An empty or non-string credential is no credential.
	 *
	 * @return void
	 */
	public function testCredentialIdDropsEmptyAndNonStrings(): void {
		self::assertSame('cred-1', (new GitHubRequestParams(request: $this->requestWith('cred-1')))->credentialId());
		self::assertNull((new GitHubRequestParams(request: $this->requestWith('')))->credentialId());
		self::assertNull((new GitHubRequestParams(request: $this->requestWith(null)))->credentialId());
		self::assertNull((new GitHubRequestParams(request: $this->requestWith(42)))->credentialId());

	}//end testCredentialIdDropsEmptyAndNonStrings()
}//end class
