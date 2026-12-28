<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the value one commit of files is described by.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 *
 * phpcs:disable CustomSniffs.Functions.NamedParameters
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Service\GitHub\FileCommit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * A file commit carries its repository, branch and files as given.
 */
#[CoversClass(\OCA\Buildiq\Service\GitHub\FileCommit::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\BrokerAccess::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\BrokeredRepo::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\PushTarget::class)]
class FileCommitTest extends TestCase {
	/**
	 * The repository, branch and file map are kept unchanged.
	 *
	 * @return void
	 */
	public function testItKeepsRepositoryBranchAndFiles(): void {
		$repo   = new BrokeredRepo(
			target: new PushTarget(org: 'ConductionNL', repo: 'my-app'),
			access: new BrokerAccess(credentialId: 'cred-1', actingUserId: 'alice')
		);
		$commit = new FileCommit(repo: $repo, branch: 'main', files: ['README.md' => '# my-app']);

		$this->assertSame(expected: $repo, actual: $commit->repo);
		$this->assertSame(expected: 'main', actual: $commit->branch);
		$this->assertSame(expected: ['README.md' => '# my-app'], actual: $commit->files);
	}//end testItKeepsRepositoryBranchAndFiles()
}//end class
