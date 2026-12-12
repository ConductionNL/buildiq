<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for GitHubPushService::pushTree() on a tree holding a linked directory
 * and a broker answering bodies that are not JSON.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCA\Buildiq\Service\GitHub\TokenScrubber;
use OCA\Buildiq\Service\GitHubPushService;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Only regular files become blobs; an undecodable answer reads as an empty payload.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(GitHubPushService::class)]
#[UsesClass(CredentialBrokerClient::class)]
#[UsesClass(PushTarget::class)]
#[UsesClass(BrokerAccess::class)]
#[UsesClass(TokenScrubber::class)]
final class GitHubPushServiceTreeCoverageTest extends TestCase {

	/**
	 * The temporary tree.
	 *
	 * @var string
	 */
	private string $tree = '';

	/**
	 * Remove the temporary tree.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ($this->tree !== '') {
			@unlink($this->tree . '/link');
			@unlink($this->tree . '/sub/a.txt');
			@rmdir($this->tree . '/sub');
			@unlink($this->tree . '/README.md');
			@rmdir($this->tree);
		}

		parent::tearDown();

	}//end tearDown()

	/**
	 * A symlinked directory is not pushed as a blob, and blob answers that are not JSON give empty shas.
	 *
	 * @return void
	 */
	public function testLinkedDirectoryIsSkippedAndNonJsonBlobAnswerGivesEmptySha(): void {
		$this->tree = sys_get_temp_dir() . '/buildiq-b8-tree-' . uniqid();
		mkdir($this->tree . '/sub', 0o755, true);
		file_put_contents($this->tree . '/README.md', '# hello');
		file_put_contents($this->tree . '/sub/a.txt', 'a');
		if (@symlink($this->tree . '/sub', $this->tree . '/link') === false) {
			$this->markTestSkipped('symlinks are not available here');
		}

		$calls = [];
		$broker = $this->createMock(CredentialBrokerService::class);
		$broker->method('request')->willReturnCallback(
			static function (...$args) use (&$calls): array {
				$calls[] = [$args[3], json_decode((string)$args[5], true)];
				if (str_ends_with($args[3], '/git/blobs') === true) {
					return ['status' => 201, 'body' => 'created'];
				}

				return ['status' => 201, 'body' => (string)json_encode(['sha' => 'sha-' . count($calls)])];
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		$sha = (new GitHubPushService(new NullLogger(), $container))->pushTree(
			new PushTarget('acme', 'app'),
			'bootstrap',
			$this->tree,
			new BrokerAccess('cred-1')
		);

		$paths = array_column($calls, 0);
		$this->assertSame(
			['/repos/acme/app/git/blobs', '/repos/acme/app/git/blobs', '/repos/acme/app/git/trees', '/repos/acme/app/git/commits', '/repos/acme/app/git/refs'],
			$paths
		);
		$this->assertSame(
			[
				['path' => 'README.md', 'mode' => '100644', 'type' => 'blob', 'sha' => ''],
				['path' => 'sub/a.txt', 'mode' => '100644', 'type' => 'blob', 'sha' => ''],
			],
			$calls[2][1]['tree']
		);
		$this->assertSame('sha-4', $sha);

	}//end testLinkedDirectoryIsSkippedAndNonJsonBlobAnswerGivesEmptySha()

}//end class
