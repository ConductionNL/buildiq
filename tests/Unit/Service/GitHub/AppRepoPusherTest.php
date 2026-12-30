<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the push half of the GitHub round-trip.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\AppPushRequest;
use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Service\AppRepoSerializer;
use OCA\Buildiq\Service\GitHub\AppRepoPusher;
use OCA\Buildiq\Service\GitHub\AppSyncRecords;
use OCA\Buildiq\Service\GitHub\BrokeredGitApi;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCA\Buildiq\Service\GitHub\FileCommit;
use OCA\Buildiq\Service\GitHub\RepoCreator;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A push commits the serialised version onto the linked repo's head and stamps the sha.
 */
#[CoversClass(AppRepoPusher::class)]
#[UsesClass(AppSyncRecords::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(BrokeredGitApi::class)]
#[UsesClass(CredentialBrokerClient::class)]
#[UsesClass(RepoCreator::class)]
#[UsesClass(FileCommit::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(AppPushRequest::class)]
#[UsesClass(BrokeredRepo::class)]
#[UsesClass(BrokerAccess::class)]
#[UsesClass(PushTarget::class)]
class AppRepoPusherTest extends TestCase {
	/**
	 * A pusher with one production version v1 of app-1, a serializer that yields one file, and the given broker.
	 *
	 * @param ScriptedBroker         $broker  The broker.
	 * @param ObjectServiceInterface $objects The object service.
	 *
	 * @return AppRepoPusher
	 */
	private function pusher(ScriptedBroker $broker, ObjectServiceInterface $objects): AppRepoPusher {
		$objects->method('searchObjects')->willReturn([['id' => 'v1', 'slug' => 'one', 'application' => 'app-1']]);
		$registers = $this->createStub(type: RegisterMapper::class);
		$registers->method('find')->willReturn($this->createStub(type: Register::class));
		$schemas = $this->createStub(type: SchemaMapper::class);
		$schemas->method('find')->willReturn($this->createStub(type: Schema::class));
		$serializer = $this->createStub(type: AppRepoSerializer::class);
		$serializer->method('serialize')->willReturn(['manifest.json' => '{}']);

		return new AppRepoPusher(
			serializer: $serializer,
			records: new AppSyncRecords(store: new RegisterStore(objectService: $objects, registerMapper: $registers, schemaMapper: $schemas), logger: new NullLogger()),
			logger: new NullLogger(),
			container: $broker
		);
	}//end pusher()

	/**
	 * The production version is committed onto the linked repo's default branch, then its sha is stamped.
	 *
	 * @return void
	 */
	public function testPushCommitsOnTheHeadAndStampsTheSha(): void {
		$broker = new ScriptedBroker(script: [
			'GET /repos/acme/app/git/ref/heads/main' => [200, ['object' => ['sha' => 'c1']]],
			'GET /repos/acme/app/git/commits/c1' => [200, ['tree' => ['sha' => 't1']]],
			'POST /repos/acme/app/git/blobs' => [201, ['sha' => 'b1']],
			'POST /repos/acme/app/git/trees' => [201, ['sha' => 't2']],
			'POST /repos/acme/app/git/commits' => [201, ['sha' => 'c2']],
			'PATCH /repos/acme/app/git/refs/heads/main' => [200, []],
		]);
		$objects = $this->createMock(type: ObjectServiceInterface::class);
		$objects->expects($this->exactly(2))->method('saveObject');
		$application = ['id' => 'app-1', 'productionVersion' => 'v1', 'githubRepo' => ['owner' => 'acme', 'name' => 'app']];

		$result = $this->pusher(broker: $broker, objects: $objects)->push(
			application: $application,
			request: new AppPushRequest(access: new BrokerAccess(credentialId: 'cred-1'))
		);

		$this->assertSame(
			expected: ['outcome' => 'ok', 'repoUrl' => 'https://github.com/acme/app', 'commitSha' => 'c2', 'branch' => 'main'],
			actual: $result
		);
	}//end testPushCommitsOnTheHeadAndStampsTheSha()

	/**
	 * An unknown version and an unlinked app stop before GitHub is asked.
	 *
	 * @return void
	 */
	public function testPushStopsWithoutVersionOrLink(): void {
		$broker = new ScriptedBroker(script: []);
		$pusher = $this->pusher(broker: $broker, objects: $this->createStub(type: ObjectServiceInterface::class));
		$access = new BrokerAccess(credentialId: 'cred-1');

		$missing = $pusher->push(application: ['id' => 'app-1'], request: new AppPushRequest(access: $access, versionSlug: 'nope'));
		$unlinked = $pusher->push(application: ['id' => 'app-1'], request: new AppPushRequest(access: $access));

		$this->assertSame(expected: ['outcome' => 'version_not_found'], actual: $missing);
		$this->assertSame(expected: ['outcome' => 'not_linked'], actual: $unlinked);
		$this->assertSame(expected: [], actual: $broker->calls);
	}//end testPushStopsWithoutVersionOrLink()

	/**
	 * A template without a slug is refused before any repository is created.
	 *
	 * @return void
	 */
	public function testPublishRefusesATemplateWithoutSlug(): void {
		$broker = new ScriptedBroker(script: []);
		$repo = new BrokeredRepo(target: new PushTarget(org: 'acme', repo: ''), access: new BrokerAccess(credentialId: 'cred-1'));

		$result = $this->pusher(broker: $broker, objects: $this->createStub(type: ObjectServiceInterface::class))->publishTemplate(template: ['slug' => ' '], repo: $repo);

		$this->assertSame(expected: ['outcome' => 'template_invalid'], actual: $result);
		$this->assertSame(expected: [], actual: $broker->calls);
	}//end testPublishRefusesATemplateWithoutSlug()
}//end class
