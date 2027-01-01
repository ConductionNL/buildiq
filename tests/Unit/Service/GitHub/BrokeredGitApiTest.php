<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the brokered GitHub calls: one JSON call, the branch head and the blob, tree, commit and ref steps.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Service\GitHub\BrokeredGitApi;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCA\Buildiq\Service\GitHub\FileCommit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Every call goes through the broker; a push parents on the head and never forces.
 */
#[CoversClass(BrokeredGitApi::class)]
#[UsesClass(CredentialBrokerClient::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\TokenScrubber::class)]
#[UsesClass(FileCommit::class)]
#[UsesClass(BrokeredRepo::class)]
#[UsesClass(PushTarget::class)]
#[UsesClass(BrokerAccess::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\TokenScrubber::class)]
class BrokeredGitApiTest extends TestCase {
	/**
	 * The repository acme/app under credential cred-1.
	 *
	 * @return BrokeredRepo
	 */
	private static function repo(): BrokeredRepo {
		return new BrokeredRepo(target: new PushTarget(org: 'acme', repo: 'app'), access: new BrokerAccess(credentialId: 'cred-1', actingUserId: 'alice'));
	}//end repo()

	/**
	 * The API over a scripted broker.
	 *
	 * @param ScriptedBroker $broker The broker.
	 *
	 * @return BrokeredGitApi
	 */
	private static function api(ScriptedBroker $broker): BrokeredGitApi {
		return new BrokeredGitApi(broker: new CredentialBrokerClient(container: $broker), logger: new NullLogger());
	}//end api()

	/**
	 * A 2xx answer is ok with its decoded body; any other status is not ok and not denied.
	 *
	 * @return void
	 */
	public function testJsonReportsStatusAndBody(): void {
		$broker = new ScriptedBroker(script: ['GET /repos/acme/app' => [200, ['default_branch' => 'trunk']]]);
		$api = self::api(broker: $broker);

		$found = $api->json(request: ['method' => 'GET', 'path' => '/repos/acme/app', 'body' => null], access: self::repo()->access);
		$missing = $api->json(request: ['method' => 'GET', 'path' => '/repos/acme/gone', 'body' => null], access: self::repo()->access);

		$this->assertSame(expected: ['ok' => true, 'denied' => false, 'status' => 200, 'data' => ['default_branch' => 'trunk']], actual: $found);
		$this->assertSame(expected: false, actual: $missing['ok']);
		$this->assertSame(expected: false, actual: $missing['denied']);
		$this->assertSame(expected: 404, actual: $missing['status']);
	}//end testJsonReportsStatusAndBody()

	/**
	 * A broker that throws is reported as denied, never as a crash.
	 *
	 * @return void
	 */
	public function testAThrowingBrokerIsDenied(): void {
		$container = $this->createStub(type: ContainerInterface::class);
		$container->method('get')->willThrowException(new RuntimeException('credential revoked'));
		$api = new BrokeredGitApi(broker: new CredentialBrokerClient(container: $container), logger: new NullLogger());

		$result = $api->json(request: ['method' => 'GET', 'path' => '/user', 'body' => null], access: self::repo()->access);

		$this->assertSame(expected: ['ok' => false, 'denied' => true, 'status' => 0, 'data' => []], actual: $result);
	}//end testAThrowingBrokerIsDenied()

	/**
	 * Denied, forbidden (403) and any other failure map to their own outcomes.
	 *
	 * @return void
	 */
	public function testFailureOutcomes(): void {
		$api = self::api(broker: new ScriptedBroker(script: []));

		$this->assertSame(expected: 'broker_denied', actual: $api->failureOutcome(result: ['ok' => false, 'denied' => true, 'status' => 0, 'data' => []]));
		$this->assertSame(expected: 'github_forbidden', actual: $api->failureOutcome(result: ['ok' => false, 'denied' => false, 'status' => 403, 'data' => []]));
		$this->assertSame(expected: 'github_unreachable', actual: $api->failureOutcome(result: ['ok' => false, 'denied' => false, 'status' => 500, 'data' => []]));
	}//end testFailureOutcomes()

	/**
	 * The head is the ref's commit and that commit's tree; a missing branch has no head.
	 *
	 * @return void
	 */
	public function testResolveHead(): void {
		$broker = new ScriptedBroker(script: [
			'GET /repos/acme/app/git/ref/heads/main' => [200, ['object' => ['sha' => 'c1']]],
			'GET /repos/acme/app/git/commits/c1' => [200, ['tree' => ['sha' => 't1']]],
		]);
		$api = self::api(broker: $broker);

		$this->assertSame(expected: ['commitSha' => 'c1', 'treeSha' => 't1'], actual: $api->resolveHead(repo: self::repo(), branch: 'main'));
		$this->assertNull(actual: $api->resolveHead(repo: self::repo(), branch: 'feature'));
	}//end testResolveHead()

	/**
	 * On an existing head the tree builds on its tree, the commit parents on it and the ref moves without force.
	 *
	 * @return void
	 */
	public function testCommitTreeOnAHeadMovesTheRefWithoutForce(): void {
		$broker = new ScriptedBroker(script: [
			'POST /repos/acme/app/git/blobs' => [201, ['sha' => 'b1']],
			'POST /repos/acme/app/git/trees' => [201, ['sha' => 't2']],
			'POST /repos/acme/app/git/commits' => [201, ['sha' => 'c2']],
			'PATCH /repos/acme/app/git/refs/heads/main' => [200, []],
		]);

		$result = self::api(broker: $broker)->commitTree(
			commit: new FileCommit(repo: self::repo(), branch: 'main', files: ['README.md' => 'hi']),
			head: ['commitSha' => 'c1', 'treeSha' => 't1']
		);

		$this->assertSame(expected: ['outcome' => 'ok', 'commitSha' => 'c2'], actual: $result);
		$this->assertSame(expected: ['content' => base64_encode('hi'), 'encoding' => 'base64'], actual: $broker->calls[0][1]);
		$this->assertSame(expected: 't1', actual: $broker->calls[1][1]['base_tree']);
		$this->assertSame(expected: ['c1'], actual: $broker->calls[2][1]['parents']);
		$this->assertSame(expected: ['sha' => 'c2', 'force' => false], actual: $broker->calls[3][1]);
	}//end testCommitTreeOnAHeadMovesTheRefWithoutForce()

	/**
	 * On an empty branch the commit has no parent and the branch ref is created.
	 *
	 * @return void
	 */
	public function testCommitTreeOnAnEmptyBranchCreatesTheRef(): void {
		$broker = new ScriptedBroker(script: [
			'POST /repos/acme/app/git/blobs' => [201, ['sha' => 'b1']],
			'POST /repos/acme/app/git/trees' => [201, ['sha' => 't2']],
			'POST /repos/acme/app/git/commits' => [201, ['sha' => 'c2']],
			'POST /repos/acme/app/git/refs' => [201, []],
		]);

		$result = self::api(broker: $broker)->commitTree(commit: new FileCommit(repo: self::repo(), branch: 'main', files: ['a' => 'x']), head: null);

		$this->assertSame(expected: 'ok', actual: $result['outcome']);
		$this->assertArrayNotHasKey(key: 'base_tree', array: $broker->calls[1][1]);
		$this->assertArrayNotHasKey(key: 'parents', array: $broker->calls[2][1]);
		$this->assertSame(expected: ['ref' => 'refs/heads/main', 'sha' => 'c2'], actual: $broker->calls[3][1]);
	}//end testCommitTreeOnAnEmptyBranchCreatesTheRef()

	/**
	 * A 422 on the ref move is a moved head (push_conflict); a failed blob stops before any tree.
	 *
	 * @return void
	 */
	public function testConflictAndBlobFailure(): void {
		$moved = new ScriptedBroker(script: [
			'POST /repos/acme/app/git/blobs' => [201, ['sha' => 'b1']],
			'POST /repos/acme/app/git/trees' => [201, ['sha' => 't2']],
			'POST /repos/acme/app/git/commits' => [201, ['sha' => 'c2']],
			'PATCH /repos/acme/app/git/refs/heads/main' => [422, ['message' => 'Update is not a fast forward']],
		]);
		$head = ['commitSha' => 'c1', 'treeSha' => 't1'];
		$commit = new FileCommit(repo: self::repo(), branch: 'main', files: ['a' => 'x']);

		$this->assertSame(expected: ['outcome' => 'push_conflict'], actual: self::api(broker: $moved)->commitTree(commit: $commit, head: $head));

		$down = new ScriptedBroker(script: ['POST /repos/acme/app/git/blobs' => [500, []]]);
		$this->assertSame(expected: ['outcome' => 'github_unreachable'], actual: self::api(broker: $down)->commitTree(commit: $commit, head: $head));
		$this->assertSame(expected: ['POST /repos/acme/app/git/blobs'], actual: $down->keys());
	}//end testConflictAndBlobFailure()
}//end class
