<?php

/**
 * Coverage tests for GitHubAppSyncService: application lookup, branch
 * creation outcomes, persistence failures and companion-schema cloning on pull.
 *
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/github-app-sync/specs/github-app-sync/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\AppPushRequest;
use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\BrokeredRepo;
use OCA\Buildiq\Kernel\Values\LocalApplicationRef;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\AppRepoCodec;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\AppRepoSerializer;
use OCA\Buildiq\Service\GitHub\CredentialBrokerClient;
use OCA\Buildiq\Service\GitHub\FileCommit;
use OCA\Buildiq\Service\GitHub\TokenScrubber;
use OCA\Buildiq\Service\GitHubAppSyncService;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The GitHub sync paths the scenario tests do not reach.
 */
#[CoversClass(GitHubAppSyncService::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPusher::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPuller::class)]
#[UsesClass(AppPushRequest::class)]
#[UsesClass(BrokerAccess::class)]
#[UsesClass(BrokeredRepo::class)]
#[UsesClass(LocalApplicationRef::class)]
#[UsesClass(PushTarget::class)]
#[UsesClass(RepoSource::class)]
#[UsesClass(AppRepoCodec::class)]
#[UsesClass(RegisterStore::class)]
#[UsesClass(CredentialBrokerClient::class)]
#[UsesClass(FileCommit::class)]
#[UsesClass(TokenScrubber::class)]
#[UsesClass(ObjectRecord::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\AppTemplateCapture::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPuller::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPusher::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\AppSyncRecords::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\BrokeredGitApi::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\DraftRegisterProvisioner::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\RepoCreator::class)]
final class GitHubAppSyncServiceGapsCoverageTest extends TestCase {

	private const APP = [
		'@self' => ['id' => 'app-1'],
		'slug' => 'vergunningen',
		'githubRepo' => ['owner' => 'gemeente', 'name' => 'vergunningen'],
		'githubDefaultBranch' => 'main',
		'productionVersion' => 'v-prod',
	];

	/**
	 * Broker calls made, as "METHOD path" => body.
	 *
	 * @var list<array{0:string,1:mixed}>
	 */
	private array $calls = [];

	/**
	 * Branches that exist on the remote.
	 *
	 * @var list<string>
	 */
	private array $branches = [];

	/**
	 * Status the ref-create call answers.
	 */
	private int $refStatus = 201;

	private ObjectServiceInterface&MockObject $objects;

	private RegisterMapper&MockObject $registers;

	private SchemaMapper&MockObject $schemas;

	private LoggerInterface&MockObject $logger;

	private GitHubCatalogService&MockObject $catalog;

	private AppRepoParser&MockObject $parser;

	private AppChannelApplier&MockObject $applier;

	/**
	 * Mock the boundaries.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects   = $this->createMock(ObjectServiceInterface::class);
		$this->registers = $this->createMock(RegisterMapper::class);
		$this->schemas   = $this->createMock(SchemaMapper::class);
		$this->logger    = $this->createMock(LoggerInterface::class);
		$this->catalog   = $this->createMock(GitHubCatalogService::class);
		$this->parser    = $this->createMock(AppRepoParser::class);
		$this->applier   = $this->createMock(AppChannelApplier::class);
	}//end setUp()

	/**
	 * The service, with a broker answering from $branches and $refStatus.
	 *
	 * @return GitHubAppSyncService
	 */
	private function service(): GitHubAppSyncService {
		$broker = $this->createMock(CredentialBrokerService::class);
		$broker->method('request')->willReturnCallback(
			function (...$args): array {
				[, , $method, $path, , $encoded] = $args;
				$this->calls[] = [$method . ' ' . $path, json_decode((string)$encoded, true)];
				if ($method === 'GET' && preg_match('#/git/ref/heads/(.+)$#', $path, $m) === 1) {
					if (in_array(rawurldecode($m[1]), $this->branches, true) === false) {
						return ['status' => 404, 'body' => '{"message":"Not Found"}'];
					}

					return ['status' => 200, 'body' => '{"object":{"sha":"head-sha"}}'];
				}

				if ($method === 'POST' && str_ends_with($path, '/git/refs') === true) {
					return ['status' => $this->refStatus, 'body' => '{}'];
				}

				if ($method === 'GET' && str_contains($path, '/git/commits/') === true) {
					return ['status' => 200, 'body' => '{"tree":{"sha":"tree-1"}}'];
				}

				if ($method === 'GET' && preg_match('#^/repos/[^/]+/[^/]+$#', $path) === 1) {
					return ['status' => 200, 'body' => '{"default_branch":"trunk"}'];
				}

				return ['status' => 201, 'body' => '{"sha":"new-sha"}'];
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		$serializer = $this->createMock(AppRepoSerializer::class);
		$serializer->method('serialize')->willReturn(['manifest.json' => '{}']);

		return new GitHubAppSyncService(
			new RegisterStore(objectService: $this->objects, registerMapper: $this->registers, schemaMapper: $this->schemas),
			new AppRepoCodec(serializer: $serializer, parser: $this->parser),
			$this->catalog,
			$this->applier,
			$this->logger,
			$container
		);
	}//end service()

	/**
	 * Mappers that answer with id-carrying entities.
	 *
	 * @return void
	 */
	private function mappersFind(): void {
		$register = $this->getMockBuilder(Register::class)->onlyMethods(['getId'])->getMock();
		$register->method('getId')->willReturn(1);
		$schema = $this->getMockBuilder(Schema::class)->onlyMethods(['getId'])->getMock();
		$schema->method('getId')->willReturn(2);
		$this->registers->method('find')->willReturn($register);
		$this->schemas->method('find')->willReturn($schema);
	}//end mappersFind()

	/**
	 * Push the named version.
	 *
	 * @param GitHubAppSyncService $service     The service.
	 * @param string               $versionSlug The version slug.
	 *
	 * @return array<string,mixed>
	 */
	private static function push(GitHubAppSyncService $service, string $versionSlug): array {
		return $service->push(
			application: self::APP,
			request: new AppPushRequest(access: new BrokerAccess(credentialId: 'cred-1', actingUserId: 'anna'), versionSlug: $versionSlug, newRepo: null)
		);
	}//end push()

	/**
	 * Versions of the app (the app uuid comes from @self.id).
	 *
	 * @return void
	 */
	private function versions(): void {
		$this->objects->method('searchObjects')->willReturn([
			['uuid' => 'v-prod', 'application' => 'app-1', 'slug' => 'production'],
			['uuid' => 'v-fees', 'application' => 'app-1', 'slug' => 'fees', 'githubBranch' => 'fees'],
			['uuid' => 'v-alien', 'application' => 'app-2', 'slug' => 'alien'],
		]);
	}//end versions()

	/**
	 * The Application is found by exact slug across the rows the search answers.
	 *
	 * @return void
	 */
	public function testLoadApplicationBySlug(): void {
		$this->mappersFind();
		$this->objects->expects($this->exactly(2))
			->method('searchObjects')
			->with(['@self' => ['register' => 1, 'schema' => 2], 'slug' => 'crm'])
			->willReturnOnConsecutiveCalls(
				[['slug' => 'crm-old'], ['slug' => 'crm', 'uuid' => 'a-1']],
				[['slug' => 'other']]
			);
		$service = $this->service();

		self::assertSame(['slug' => 'crm', 'uuid' => 'a-1'], $service->loadApplicationBySlug(slug: 'crm'));
		self::assertNull($service->loadApplicationBySlug(slug: 'crm'));
	}//end testLoadApplicationBySlug()

	/**
	 * A failing lookup is logged and reads as absent.
	 *
	 * @return void
	 */
	public function testLoadApplicationBySlugFailure(): void {
		$this->registers->method('find')->willThrowException(new RuntimeException('no register'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq GitHub sync: application lookup failed: no register');

		self::assertNull($this->service()->loadApplicationBySlug(slug: 'crm'));
	}//end testLoadApplicationBySlugFailure()

	/**
	 * A version branch that cannot be created reports GitHub's answer and commits nothing.
	 *
	 * @return void
	 */
	public function testBranchCreationFailureOutcomes(): void {
		$this->mappersFind();
		$this->versions();
		$this->objects->expects($this->never())->method('saveObject');
		$this->branches = ['main'];

		$this->refStatus = 403;
		self::assertSame(['outcome' => 'github_forbidden'], self::push(service: $this->service(), versionSlug: 'fees'));
		self::assertContains(['POST /repos/gemeente/vergunningen/git/refs', ['ref' => 'refs/heads/fees', 'sha' => 'head-sha']], $this->calls);

		$this->refStatus = 500;
		self::assertSame(['outcome' => 'github_unreachable'], self::push(service: $this->service(), versionSlug: 'fees'));
	}//end testBranchCreationFailureOutcomes()

	/**
	 * In an empty repository the first commit creates the branch: no ref is created up front.
	 *
	 * @return void
	 */
	public function testEmptyRepositoryCommitsWithoutCreatingBranch(): void {
		$this->mappersFind();
		$this->versions();
		$this->branches = [];
		// Both provenance writes (version commitSha, Application lastPushedSha) fail and only warn.
		$this->objects->expects($this->exactly(2))->method('saveObject')
			->willThrowException(new RuntimeException('read-only'));
		$this->logger->expects($this->atLeastOnce())->method('warning');

		$result = self::push(service: $this->service(), versionSlug: 'fees');

		self::assertSame('ok', $result['outcome']);
		self::assertSame('fees', $result['branch']);
		// The only ref created is the one the first commit makes, pointing at that commit.
		$refCreates = array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === 'POST /repos/gemeente/vergunningen/git/refs'));
		self::assertCount(1, $refCreates);
		self::assertSame('new-sha', $refCreates[0][1]['sha']);
	}//end testEmptyRepositoryCommitsWithoutCreatingBranch()

	/**
	 * A failing version lookup leaves no version to push.
	 *
	 * @return void
	 */
	public function testVersionLookupFailureIsVersionNotFound(): void {
		$this->mappersFind();
		$this->objects->method('searchObjects')->willThrowException(new RuntimeException('db'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq GitHub sync: version lookup failed: db');

		self::assertSame(['outcome' => 'version_not_found'], self::push(service: $this->service(), versionSlug: 'fees'));
	}//end testVersionLookupFailureIsVersionNotFound()

	/**
	 * link reports the remote default branch even when persisting the linkage fails.
	 *
	 * @return void
	 */
	public function testLinkSurvivesSaveFailure(): void {
		$this->objects->method('saveObject')->willThrowException(new RuntimeException('locked'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq GitHub sync: could not persist linkage: locked');

		$result = $this->service()->link(
			application: ['uuid' => 'app-1'],
			repo: new BrokeredRepo(target: new PushTarget(org: 'gemeente', repo: 'vergunningen'), access: new BrokerAccess(credentialId: 'cred-1', actingUserId: 'anna'))
		);

		self::assertSame(['githubRepo' => ['owner' => 'gemeente', 'name' => 'vergunningen'], 'githubDefaultBranch' => 'trunk'], $result);
	}//end testLinkSurvivesSaveFailure()

	/**
	 * Pull the app with the given template; returns the saved version payload.
	 *
	 * @param array<string,mixed> $template The parsed template.
	 *
	 * @return array{0:array<string,mixed>,1:array<string,mixed>} [saved payload, result]
	 */
	private function pull(array $template): array {
		$this->catalog->method('fetchRepoFiles')->willReturn(['manifest.json' => '{}']);
		$this->catalog->method('resolveCommitSha')->willReturn(null);
		$this->parser->method('parse')->willReturn($template);
		$this->applier->method('apply')->willReturn([]);
		$saved = [];
		$this->objects->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved): ObjectEntityInterface {
				$saved = $args['object'] ?? $args[0];
				$entity = $this->createMock(ObjectEntityInterface::class);
				$entity->method('jsonSerialize')->willReturn(['uuid' => 'new-v']);
				return $entity;
			}
		);

		$result = $this->service()->pull(application: ['uuid' => 'app-1', 'slug' => 'crm', 'githubRepo' => ['owner' => 'o', 'name' => 'n']], ref: 'main', credentialId: null, actingUserId: 'anna');

		return [$saved, $result];
	}//end pull()

	/**
	 * Companion schemas are cloned under namespaced slugs into a new draft register,
	 * and the manifest's schema references are rewritten to them.
	 *
	 * @return void
	 */
	public function testPullClonesCompanionSchemasIntoNewRegister(): void {
		$this->registers->method('find')->willThrowException(new RuntimeException('not found'));
		$register = new Register();
		$register->setSchemas([7]);
		$this->registers->expects($this->once())->method('createFromArray')
			->with($this->callback(static fn (array $r): bool => str_starts_with($r['slug'], 'openbuild-crm-pull-')
				&& $r['title'] === 'Buildiq — crm (pulled draft)' && $r['schemas'] === []))
			->willReturn($register);

		$created = [];
		$this->schemas->method('createFromArray')->willReturnCallback(
			static function (array $blob) use (&$created): Schema {
				$created[] = $blob;
				if (str_ends_with($blob['slug'], '-broken') === true) {
					throw new RuntimeException('invalid schema');
				}

				$schema = new Schema();
				$schema->setId(count($created) + 40);
				return $schema;
			}
		);
		$this->registers->expects($this->once())->method('update')
			->with($this->callback(static fn (Register $r): bool => $r->getSchemas() === [7, 41]))
			->willReturnArgument(0);
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq GitHub pull: could not clone schema "broken": invalid schema');

		[$saved, $result] = $this->pull([
			'manifest' => ['pages' => [['schema' => 'person', 'config' => ['relatedSchema' => 'broken', 'schema' => 'external']]]],
			'companionSchemas' => [
				['slug' => 'person', 'properties' => ['friend' => ['relatedSchema' => 'person']], 'version' => '2.0.0'],
				['slug' => 'broken'],
				['title' => 'no slug'],
				'junk',
			],
		]);

		$prefix = 'crm-' . $result['versionSlug'] . '-';
		self::assertSame('ok', $result['outcome']);
		self::assertSame(
			[
				['slug' => $prefix . 'person', 'properties' => ['friend' => ['relatedSchema' => $prefix . 'person']], 'version' => '2.0.0'],
				['slug' => $prefix . 'broken', 'version' => '0.1.0'],
			],
			$created
		);
		self::assertSame(
			['pages' => [['schema' => $prefix . 'person', 'config' => ['relatedSchema' => $prefix . 'broken', 'schema' => 'external']]]],
			$saved['manifest']
		);
	}//end testPullClonesCompanionSchemasIntoNewRegister()

	/**
	 * A register that cannot be provisioned clones nothing but still rewrites; a failing attach is logged.
	 *
	 * @return void
	 */
	public function testPullRegisterProvisionFailureStillRewrites(): void {
		$this->registers->method('find')->willThrowException(new RuntimeException('not found'));
		$this->registers->method('createFromArray')->willThrowException(new RuntimeException('no rights'));
		$this->schemas->expects($this->never())->method('createFromArray');
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq GitHub pull: could not provision draft register: no rights');

		[$saved, $result] = $this->pull([
			'manifest' => ['schema' => 'person'],
			'companionSchemas' => [['slug' => 'person']],
		]);

		self::assertSame(['schema' => 'crm-' . $result['versionSlug'] . '-person'], $saved['manifest']);
	}//end testPullRegisterProvisionFailureStillRewrites()

	/**
	 * An existing draft register is reused; an attach failure is logged and the pull still succeeds.
	 *
	 * @return void
	 */
	public function testPullAttachFailureIsLogged(): void {
		$register = new Register();
		$this->registers->method('find')->willReturn($register);
		$this->registers->expects($this->never())->method('createFromArray');
		$schema = new Schema();
		$schema->setId(9);
		$this->schemas->method('createFromArray')->willReturn($schema);
		$this->registers->method('update')->willThrowException(new RuntimeException('conflict'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq GitHub pull: could not attach schemas to draft register: conflict');

		[, $result] = $this->pull(['manifest' => [], 'companionSchemas' => [['slug' => 'person']]]);

		self::assertSame('ok', $result['outcome']);
	}//end testPullAttachFailureIsLogged()

	/**
	 * A manifest that is not an array is drafted as an empty one.
	 *
	 * @return void
	 */
	public function testPullNonArrayManifestDraftsEmpty(): void {
		$this->registers->method('find')->willReturn(new Register());
		$this->registers->expects($this->never())->method('update');

		[$saved] = $this->pull(['manifest' => 'not-a-manifest']);

		self::assertSame([], $saved['manifest']);
	}//end testPullNonArrayManifestDraftsEmpty()
}//end class
