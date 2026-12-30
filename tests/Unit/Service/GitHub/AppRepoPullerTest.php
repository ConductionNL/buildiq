<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Tests the pull half of the GitHub round-trip.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service\GitHub;

use OCA\Buildiq\Kernel\Values\LocalApplicationRef;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\GitHub\AppRepoPuller;
use OCA\Buildiq\Service\GitHub\AppSyncRecords;
use OCA\Buildiq\Service\GitHub\DraftRegisterProvisioner;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A pull creates a new draft version from the repo, never touching a published one.
 */
#[CoversClass(AppRepoPuller::class)]
#[UsesClass(AppSyncRecords::class)]
#[UsesClass(DraftRegisterProvisioner::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(RepoSource::class)]
#[UsesClass(LocalApplicationRef::class)]
#[UsesClass(ObjectRecord::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\AppTemplateCapture::class)]
class AppRepoPullerTest extends TestCase {
	/**
	 * A puller over the given catalogue and object service.
	 *
	 * @param GitHubCatalogService   $catalog The repo fetch.
	 * @param ObjectServiceInterface $objects The object service.
	 * @param AppRepoParser          $parser  The parser.
	 *
	 * @return AppRepoPuller
	 */
	private function puller(GitHubCatalogService $catalog, ObjectServiceInterface $objects, AppRepoParser $parser): AppRepoPuller {
		$registers = $this->createStub(type: RegisterMapper::class);
		$registers->method('find')->willReturn($this->createStub(type: Register::class));
		$store = new RegisterStore(objectService: $objects, registerMapper: $registers, schemaMapper: $this->createStub(type: SchemaMapper::class));
		$channels = $this->createStub(type: AppChannelApplier::class);
		$channels->method('apply')->willReturn(['warnings' => ['connector skipped']]);

		return new AppRepoPuller(
			catalogService: $catalog,
			parser: $parser,
			channelApplier: $channels,
			records: new AppSyncRecords(store: $store, logger: new NullLogger()),
			store: $store,
			logger: new NullLogger()
		);
	}//end puller()

	/**
	 * An empty fetch is unreachable and nothing is parsed or saved.
	 *
	 * @return void
	 */
	public function testAnEmptyRepoIsUnreachable(): void {
		$catalog = $this->createStub(type: GitHubCatalogService::class);
		$catalog->method('fetchRepoFiles')->willReturn([]);
		$parser = $this->createMock(type: AppRepoParser::class);
		$parser->expects($this->never())->method('parse');
		$objects = $this->createMock(type: ObjectServiceInterface::class);
		$objects->expects($this->never())->method('saveObject');

		$result = $this->puller(catalog: $catalog, objects: $objects, parser: $parser)->pull(
			application: ['id' => 'app-1', 'slug' => 'app'],
			request: [
				'linked' => ['owner' => 'acme', 'name' => 'app', 'branch' => 'main'],
				'ref' => 'main',
				'credentialId' => null,
				'actingUserId' => 'alice',
			]
		);

		$this->assertSame(expected: ['outcome' => 'github_unreachable'], actual: $result);
	}//end testAnEmptyRepoIsUnreachable()

	/**
	 * A parsed repo becomes a draft version of this app with the pulled sha, its own register and the channel warnings.
	 *
	 * @return void
	 */
	public function testAPulledRepoBecomesADraft(): void {
		$catalog = $this->createStub(type: GitHubCatalogService::class);
		$catalog->method('fetchRepoFiles')->willReturn(['manifest.json' => '{}']);
		$catalog->method('resolveCommitSha')->willReturn('sha-9');
		$parser = $this->createStub(type: AppRepoParser::class);
		$parser->method('parse')->willReturn(['manifest' => ['pages' => []], 'version' => 'not-semver']);
		$saved = [];
		$objects = $this->createStub(type: ObjectServiceInterface::class);
		$entity = $this->createStub(type: ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn(['id' => 'draft-1']);
		$objects->method('saveObject')->willReturnCallback(static function (...$args) use (&$saved, $entity): ObjectEntityInterface {
			$saved[] = $args[0];
			return $entity;
		});

		$result = $this->puller(catalog: $catalog, objects: $objects, parser: $parser)->pull(
			application: ['id' => 'app-1', 'slug' => 'app'],
			request: [
				'linked' => ['owner' => 'acme', 'name' => 'app', 'branch' => 'main'],
				'ref' => 'main',
				'credentialId' => 'cred-1',
				'actingUserId' => 'alice',
			]
		);

		$this->assertSame(expected: 'ok', actual: $result['outcome']);
		$this->assertSame(expected: 'draft-1', actual: $result['versionUuid']);
		$this->assertSame(expected: 'sha-9', actual: $result['commitSha']);
		$this->assertSame(expected: 'draft', actual: $result['status']);
		$this->assertSame(expected: ['connector skipped'], actual: $result['warnings']);
		$this->assertStringStartsWith(prefix: 'pull-', string: $result['versionSlug']);
		$this->assertStringEndsWith(suffix: 'app-' . $result['versionSlug'], string: $result['register']);
		$this->assertSame(expected: 'app-1', actual: $saved[0]['application']);
		$this->assertSame(expected: '0.1.0', actual: $saved[0]['semver']);
		$this->assertSame(expected: 'main', actual: $saved[0]['sourceRef']);
	}//end testAPulledRepoBecomesADraft()
}//end class
