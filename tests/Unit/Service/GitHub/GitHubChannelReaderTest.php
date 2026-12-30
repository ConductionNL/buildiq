<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\RepoFile;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\GitHub\GitHubChannelReader;
use OCA\Buildiq\Service\GitHub\GitHubRepoReader;
use OCA\Buildiq\Service\GitHub\GitHubTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The app-repo-format-v2 channel files are read from one recursive tree.
 *
 * @spec openspec/changes/archive/2026-10-07-app-repo-format-v2/specs/github-app-repo-format/spec.md#requirement-a-published-repository-carries-the-app-s-whole-configuration
 */
class GitHubChannelReaderTest extends TestCase {

	/**
	 * Only blobs under a channel prefix are read; trees, other paths and paths with '..' are skipped.
	 *
	 * @return void
	 */
	public function testReadsOnlyChannelBlobs(): void {
		$inside = AppRepoParser::FLOWS_PREFIX . 'one.json';
		$tree   = [
			['type' => 'blob', 'path' => $inside],
			['type' => 'tree', 'path' => AppRepoParser::SKILLS_PREFIX . 'dir'],
			['type' => 'blob', 'path' => 'README.md'],
			['type' => 'blob', 'path' => AppRepoParser::FLOWS_PREFIX . '../secret'],
		];
		$transport = $this->createMock(GitHubTransport::class);
		$transport->expects(self::once())->method('get')
			->with(self::equalTo('/repos/o/r/git/trees/HEAD?recursive=1'))
			->willReturn(['ok' => true, 'status' => 200, 'body' => (string)json_encode(['tree' => $tree]), 'rateLimited' => false, 'brokerUsed' => false]);

		$read   = [];
		$reader = $this->createMock(GitHubRepoReader::class);
		$reader->method('decodedField')->willReturnCallback(static fn (string $json, string $key): mixed => json_decode($json, true)[$key] ?? null);
		$reader->method('fetchFileContents')->willReturnCallback(
			function (RepoFile $file) use (&$read): string {
				$read[] = $file->path;
				return 'contents of ' . $file->path;
			}
		);

		$channels = new GitHubChannelReader(transport: $transport, reader: $reader, logger: new NullLogger());
		$files    = $channels->fetchChannelFiles(source: new RepoSource(owner: 'o', repo: 'r', ref: null, credentialId: null), actingUserId: null);

		self::assertSame([$inside => 'contents of ' . $inside], $files);
		self::assertSame([$inside], $read);
	}//end testReadsOnlyChannelBlobs()

	/**
	 * An unreadable tree gives no channel files.
	 *
	 * @return void
	 */
	public function testUnreadableTreeGivesNothing(): void {
		$transport = $this->createMock(GitHubTransport::class);
		$transport->method('get')->willReturn(['ok' => false, 'status' => 404, 'body' => '', 'rateLimited' => false, 'brokerUsed' => false]);

		$channels = new GitHubChannelReader(transport: $transport, reader: $this->createMock(GitHubRepoReader::class), logger: new NullLogger());

		self::assertSame([], $channels->fetchChannelFiles(source: new RepoSource(owner: 'o', repo: 'r', ref: 'main', credentialId: null), actingUserId: null));
	}//end testUnreadableTreeGivesNothing()
}//end class
