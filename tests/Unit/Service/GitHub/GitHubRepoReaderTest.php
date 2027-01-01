<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\RepoFile;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\GitHub\GitHubRepoReader;
use OCA\Buildiq\Service\GitHub\GitHubTransport;
use PHPUnit\Framework\TestCase;

/**
 * Reading files, commits and the root file set of an app repository.
 *
 * @spec openspec/changes/archive/2026-11-20-github-shop-catalogue/specs/github-shop-catalogue/spec.md
 */
class GitHubRepoReaderTest extends TestCase {

	/**
	 * A reader whose transport answers each path from the map (a miss is a 404).
	 *
	 * @param array<string,string> $bodies Path to response body.
	 * @param array<int,string> $asked Receives every path asked for.
	 *
	 * @return GitHubRepoReader
	 */
	private function reader(array $bodies, array &$asked = []): GitHubRepoReader {
		$transport = $this->createMock(GitHubTransport::class);
		$transport->method('get')->willReturnCallback(
			function (string $path) use ($bodies, &$asked): array {
				$asked[] = $path;
				$found    = array_key_exists($path, $bodies);
				return ['ok' => $found, 'status' => ($found === true ? 200 : 404), 'body' => ($bodies[$path] ?? ''), 'rateLimited' => false, 'brokerUsed' => false];
			}
		);

		return new GitHubRepoReader(transport: $transport);
	}//end reader()

	/**
	 * Owner, repo and ref are checked against their patterns.
	 *
	 * @return void
	 */
	public function testValidRepo(): void {
		$reader = $this->reader(bodies: []);

		self::assertTrue($reader->validRepo(source: new RepoSource(owner: 'Conduction', repo: 'app.x', ref: 'feature/1', credentialId: null)));
		self::assertTrue($reader->validRepo(source: new RepoSource(owner: 'o', repo: 'r', ref: null, credentialId: null)));
		self::assertFalse($reader->validRepo(source: new RepoSource(owner: 'o/x', repo: 'r', ref: null, credentialId: null)));
		self::assertFalse($reader->validRepo(source: new RepoSource(owner: 'o', repo: 'r', ref: 'a b', credentialId: null)));
	}//end testValidRepo()

	/**
	 * Only a JSON object decodes; a list or invalid JSON is null.
	 *
	 * @return void
	 */
	public function testDecodeObject(): void {
		$reader = $this->reader(bodies: []);

		self::assertSame(['a' => 1], $reader->decodeObject(json: '{"a":1}'));
		self::assertNull($reader->decodeObject(json: '[1,2]'));
		self::assertNull($reader->decodeObject(json: 'nope'));
		self::assertSame(1, $reader->decodedField(json: '{"a":1}', key: 'a'));
	}//end testDecodeObject()

	/**
	 * A base64 file is decoded and the ref is passed on the contents path.
	 *
	 * @return void
	 */
	public function testFetchFileContentsDecodesBase64(): void {
		$asked  = [];
		$path   = '/repos/o/r/contents/dir/a%20b.json?ref=main';
		$reader = $this->reader(bodies: [$path => (string)json_encode(['content' => base64_encode('hello'), 'encoding' => 'base64'])], asked: $asked);

		$file = new RepoFile(source: new RepoSource(owner: 'o', repo: 'r', ref: 'main', credentialId: null), path: 'dir/a b.json');
		self::assertSame('hello', $reader->fetchFileContents(file: $file, actingUserId: null));
		self::assertSame([$path], $asked);
	}//end testFetchFileContentsDecodesBase64()

	/**
	 * The commit SHA of a ref is read from the commits answer; an empty ref is unresolvable.
	 *
	 * @return void
	 */
	public function testResolveCommitSha(): void {
		$reader = $this->reader(bodies: ['/repos/o/r/commits/v1' => '{"sha":"abc123"}']);

		self::assertSame('abc123', $reader->resolveCommitSha(source: new RepoSource(owner: 'o', repo: 'r', ref: 'v1', credentialId: null), actingUserId: null));
		self::assertNull($reader->resolveCommitSha(source: new RepoSource(owner: 'o', repo: 'r', ref: '', credentialId: null), actingUserId: null));
	}//end testResolveCommitSha()

	/**
	 * The root file set holds the descriptor and the JSON files under schemas/, and an invalid repo reads nothing.
	 *
	 * @return void
	 */
	public function testFetchRepoFilesReadsDescriptorAndSchemas(): void {
		$b64    = static fn (string $text): string => (string)json_encode(['content' => base64_encode($text), 'encoding' => 'base64']);
		$reader = $this->reader(
			bodies: [
				'/repos/o/r/contents/openbuild-app.json' => $b64('{"slug":"x"}'),
				'/repos/o/r/contents/schemas' => (string)json_encode([['name' => 'a.json', 'type' => 'file'], ['name' => 'notes.md', 'type' => 'file'], ['name' => 'sub', 'type' => 'dir']]),
				'/repos/o/r/contents/schemas/a.json' => $b64('{}'),
			]
		);

		$files = $reader->fetchRepoFiles(source: new RepoSource(owner: 'o', repo: 'r', ref: null, credentialId: null), actingUserId: null);
		self::assertSame(['openbuild-app.json' => '{"slug":"x"}', 'schemas/a.json' => '{}'], $files);
		self::assertSame([], $reader->fetchRepoFiles(source: new RepoSource(owner: 'o/x', repo: 'r', ref: null, credentialId: null), actingUserId: null));
	}//end testFetchRepoFilesReadsDescriptorAndSchemas()

	/**
	 * The root descriptor is read and decoded; a missing file or a non-object is null.
	 *
	 * @return void
	 */
	public function testReadDescriptorDecodesTheRootDescriptor(): void {
		$b64    = static fn (string $text): string => (string)json_encode(['content' => base64_encode($text), 'encoding' => 'base64']);
		$source = new RepoSource(owner: 'o', repo: 'r', ref: null, credentialId: null);

		$reader = $this->reader(bodies: ['/repos/o/r/contents/openbuild-app.json' => $b64('{"slug":"x"}')]);
		self::assertSame(['slug' => 'x'], $reader->readDescriptor(source: $source, actingUserId: null));

		$list = $this->reader(bodies: ['/repos/o/r/contents/openbuild-app.json' => $b64('[1,2]')]);
		self::assertNull($list->readDescriptor(source: $source, actingUserId: null));

		self::assertNull($this->reader(bodies: [])->readDescriptor(source: $source, actingUserId: null));
	}//end testReadDescriptorDecodesTheRootDescriptor()
}//end class
