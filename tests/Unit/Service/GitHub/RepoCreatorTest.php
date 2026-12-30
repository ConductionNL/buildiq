<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests creating, reusing and tagging a repository through the broker.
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
use OCA\Buildiq\Service\GitHub\RepoCreator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A new repo is created and tagged; a taken name is reused only when asked.
 */
#[CoversClass(RepoCreator::class)]
#[UsesClass(BrokeredGitApi::class)]
#[UsesClass(CredentialBrokerClient::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\TokenScrubber::class)]
#[UsesClass(BrokeredRepo::class)]
#[UsesClass(PushTarget::class)]
#[UsesClass(BrokerAccess::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\TokenScrubber::class)]
class RepoCreatorTest extends TestCase {
	/**
	 * The creator over a scripted broker.
	 *
	 * @param ScriptedBroker $broker The broker.
	 *
	 * @return RepoCreator
	 */
	private static function creator(ScriptedBroker $broker): RepoCreator {
		return new RepoCreator(git: new BrokeredGitApi(broker: new CredentialBrokerClient(container: $broker), logger: new NullLogger()));
	}//end creator()

	/**
	 * The repository to create.
	 *
	 * @param string $org          The org, empty for the credential user's account.
	 * @param string $credentialId The credential.
	 *
	 * @return BrokeredRepo
	 */
	private static function repo(string $org, string $credentialId='cred-1'): BrokeredRepo {
		return new BrokeredRepo(target: new PushTarget(org: $org, repo: 'app', visibility: 'public'), access: new BrokerAccess(credentialId: $credentialId));
	}//end repo()

	/**
	 * Under an org the repo is created there, public, and tagged with the discovery topic.
	 *
	 * @return void
	 */
	public function testCreatesUnderTheOrgAndTagsIt(): void {
		$broker = new ScriptedBroker(script: [
			'POST /orgs/acme/repos' => [201, ['owner' => ['login' => 'acme'], 'default_branch' => 'trunk']],
			'PUT /repos/acme/app/topics' => [200, []],
		]);

		$result = self::creator(broker: $broker)->create(repo: self::repo(org: 'acme'), reuseExisting: false);

		$this->assertSame(expected: ['owner' => 'acme', 'name' => 'app', 'branch' => 'trunk'], actual: $result);
		$this->assertSame(expected: ['POST /orgs/acme/repos', 'PUT /repos/acme/app/topics'], actual: $broker->keys());
		$this->assertSame(expected: false, actual: $broker->calls[0][1]['private']);
		$this->assertSame(expected: ['names' => ['buildiq-app']], actual: $broker->calls[1][1]);
	}//end testCreatesUnderTheOrgAndTagsIt()

	/**
	 * A taken name (422) is reused with its owner and default branch when reuse is asked, else unreachable.
	 *
	 * @return void
	 */
	public function testATakenNameIsReusedOnlyWhenAsked(): void {
		$script = [
			'POST /user/repos' => [422, ['message' => 'name already exists']],
			'GET /user' => [200, ['login' => 'alice']],
			'GET /repos/alice/app' => [200, ['default_branch' => 'develop']],
			'PUT /repos/alice/app/topics' => [200, []],
		];

		$reused = self::creator(broker: new ScriptedBroker(script: $script))->create(repo: self::repo(org: ''), reuseExisting: true);
		$refused = self::creator(broker: new ScriptedBroker(script: $script))->create(repo: self::repo(org: ''), reuseExisting: false);

		$this->assertSame(expected: ['owner' => 'alice', 'name' => 'app', 'branch' => 'develop'], actual: $reused);
		$this->assertSame(expected: ['outcome' => 'github_unreachable'], actual: $refused);
	}//end testATakenNameIsReusedOnlyWhenAsked()

	/**
	 * Without a credential the default branch is main and GitHub is not asked.
	 *
	 * @return void
	 */
	public function testDefaultBranchWithoutACredentialIsMain(): void {
		$broker = new ScriptedBroker(script: []);

		$this->assertSame(expected: 'main', actual: self::creator(broker: $broker)->defaultBranch(repo: self::repo(org: 'acme', credentialId: '')));
		$this->assertSame(expected: [], actual: $broker->calls);
	}//end testDefaultBranchWithoutACredentialIsMain()

	/**
	 * A found repo becomes a brokered repo under the given access.
	 *
	 * @return void
	 */
	public function testFoundRepo(): void {
		$access = new BrokerAccess(credentialId: 'cred-9');
		$repo = self::creator(broker: new ScriptedBroker(script: []))->found(found: ['owner' => 'acme', 'name' => 'app'], access: $access);

		$this->assertSame(expected: '/repos/acme/app', actual: $repo->target->repoPath());
		$this->assertSame(expected: $access, actual: $repo->access);
	}//end testFoundRepo()
}//end class
