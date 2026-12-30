<?php

/**
 * What GitHubAppSyncService::pull() hands the channel applier.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\AppChannelApplier;
use OCA\Buildiq\Service\AppRepoCodec;
use OCA\Buildiq\Service\AppRepoParser;
use OCA\Buildiq\Service\AppRepoSerializer;
use OCA\Buildiq\Service\GitHubAppSyncService;
use OCA\Buildiq\Service\GitHubCatalogService;
use OCA\Buildiq\Service\RegisterStore;
use OCA\Buildiq\Kernel\Values\RepoSource;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Pins the repo coordinates, ref, credential, acting user and local
 * application a pull passes to the channel applier, and that the pull's
 * result carries the applier's report and warnings.
 */
#[CoversClass(\OCA\Buildiq\Service\GitHubAppSyncService::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPusher::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPuller::class)]
#[UsesClass(\OCA\Buildiq\Service\GitHub\CredentialBrokerClient::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\LocalApplicationRef::class)]
#[UsesClass(\OCA\Buildiq\Kernel\Values\RepoSource::class)]
#[UsesClass(\OCA\Buildiq\Support\ObjectRecord::class)]
#[UsesClass(\OCA\Buildiq\Service\AppRepoCodec::class)]
#[UsesClass(\OCA\Buildiq\Service\RegisterStore::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\AppTemplateCapture::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPuller::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\AppRepoPusher::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\AppSyncRecords::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\BrokeredGitApi::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\DraftRegisterProvisioner::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\OCA\Buildiq\Service\GitHub\RepoCreator::class)]
class GitHubAppSyncPullChannelsTest extends TestCase {

	/**
	 * What the catalogue was asked to fetch: [kind, source, acting user].
	 *
	 * @var array<int,array{0:string,1:RepoSource,2:?string}>
	 */
	private array $fetches = [];

	/**
	 * The service writes and reads repositories with the codec it was given.
	 *
	 * @return void
	 */
	public function testTheCodecIsWhatTheServiceWritesAndReadsWith(): void {
		$serializer = $this->createMock(AppRepoSerializer::class);
		$parser = $this->createMock(AppRepoParser::class);
		$service = new GitHubAppSyncService(
			store: new RegisterStore(
				objectService: $this->createMock(ObjectServiceInterface::class),
				registerMapper: $this->createMock(RegisterMapper::class),
				schemaMapper: $this->createMock(SchemaMapper::class)
			),
			codec: new AppRepoCodec(serializer: $serializer, parser: $parser),
			catalogService: $this->createMock(GitHubCatalogService::class),
			channelApplier: $this->createMock(AppChannelApplier::class),
			logger: new NullLogger(),
			container: $this->createMock(ContainerInterface::class)
		);

		$pusher = (new \ReflectionProperty($service, 'pusher'))->getValue($service);
		$puller = (new \ReflectionProperty($service, 'puller'))->getValue($service);
		$this->assertSame($serializer, (new \ReflectionProperty($pusher, 'serializer'))->getValue($pusher));
		$this->assertSame($parser, (new \ReflectionProperty($puller, 'parser'))->getValue($puller));
	}//end testTheCodecIsWhatTheServiceWritesAndReadsWith()

	/**
	 * The applier receives the pulled template, the linked repo, the ref,
	 * the credential, the acting user and this instance's application.
	 *
	 * @spec app-channel-application#pulling-a-v2-repo-applies-its-channels
	 *
	 * @return void
	 */
	public function testPullHandsTheLinkedRepoAndLocalApplicationToTheApplier(): void {
		$cases = [
			'all set' => ['main', 'cred-1', 'alice', ['uuid' => 'app-uuid', 'slug' => 'local-app']],
			'no credential, no user' => ['v1.0', null, null, ['id' => 'app-id', 'slug' => 'other']],
			'empty credential' => ['dev', '', 'bob', ['uuid' => 'u2']],
		];
		foreach ($cases as $name => [$ref, $credentialId, $actingUserId, $app]) {
			$captured = null;
			$this->fetches = [];
			$service = $this->service(captured: $captured);
			$application = $app + ['githubRepo' => ['owner' => 'Conduction', 'name' => 'example-app']];

			$result = $service->pull(application: $application, ref: $ref, credentialId: $credentialId, actingUserId: $actingUserId);

			self::assertSame(
				[
					'template' => ['manifest' => ['pages' => []], 'version' => '1.2.3'],
					'owner' => 'Conduction',
					'repo' => 'example-app',
					'ref' => $ref,
					'actingUserId' => $actingUserId,
					'credentialId' => $credentialId,
					'applicationUuid' => (string)($app['uuid'] ?? $app['id']),
					'applicationSlug' => (string)($app['slug'] ?? ''),
				],
				$captured,
				$name
			);
			$source = new RepoSource(owner: 'Conduction', repo: 'example-app', ref: $ref, credentialId: $credentialId);
			self::assertEquals([['files', $source, $actingUserId], ['commit', $source, $actingUserId]], $this->fetches, $name);
			self::assertSame(['report' => true, 'warnings' => ['w1']], $result['channels'], $name);
			self::assertSame(['w1'], $result['warnings'], $name);
		}
	}//end testPullHandsTheLinkedRepoAndLocalApplicationToTheApplier()

	/**
	 * The service with doubles for every collaborator; the applier records its arguments by name.
	 *
	 * @param mixed $captured Receives the applier's arguments.
	 *
	 * @return GitHubAppSyncService The service.
	 */
	private function service(mixed &$captured): GitHubAppSyncService {
		$catalog = $this->createMock(GitHubCatalogService::class);
		$catalog->method('fetchRepoFiles')->willReturnCallback(
			function (RepoSource $source, ?string $actingUserId): array {
				$this->fetches[] = ['files', $source, $actingUserId];
				return ['manifest.json' => '{}'];
			}
		);
		$catalog->method('resolveCommitSha')->willReturnCallback(
			function (RepoSource $source, ?string $actingUserId): string {
				$this->fetches[] = ['commit', $source, $actingUserId];
				return 'abc123';
			}
		);

		$parser = $this->createMock(AppRepoParser::class);
		$parser->method('parse')->willReturn(['manifest' => ['pages' => []], 'version' => '1.2.3']);

		$registers = $this->createMock(RegisterMapper::class);
		$registers->method('find')->willThrowException(new RuntimeException('none'));
		$registers->method('createFromArray')->willThrowException(new RuntimeException('no create'));

		$objects = $this->createMock(ObjectServiceInterface::class);
		$saved = $this->createMock(ObjectEntityInterface::class);
		$saved->method('jsonSerialize')->willReturn(['uuid' => 'version-uuid']);
		$saved->method('getObject')->willReturn(['uuid' => 'version-uuid']);
		$objects->method('saveObject')->willReturn($saved);

		$applier = $this->createMock(AppChannelApplier::class);
		$applier->method('apply')->willReturnCallback(
			static function (...$args) use (&$captured): array {
				$captured = self::applyArguments(args: $args);
				return ['report' => true, 'warnings' => ['w1']];
			}
		);

		return new GitHubAppSyncService(
			store: new RegisterStore(
				objectService: $objects,
				registerMapper: $registers,
				schemaMapper: $this->createMock(SchemaMapper::class)
			),
			codec: new AppRepoCodec(
				serializer: $this->createMock(AppRepoSerializer::class),
				parser: $parser
			),
			catalogService: $catalog,
			channelApplier: $applier,
			logger: new NullLogger(),
			container: $this->createMock(ContainerInterface::class)
		);
	}//end service()

	/**
	 * The applier's arguments by name.
	 *
	 * @param array<int,mixed> $args The arguments as passed.
	 *
	 * @return array<string,mixed> The arguments by name.
	 */
	private static function applyArguments(array $args): array {
		[$template, $source, $actingUserId, $local] = array_pad($args, 4, null);

		// apply() reads an empty owner or repo exactly like a missing one.
		return [
			'template' => $template,
			'owner' => in_array($source?->owner, [null, ''], true) ? null : $source->owner,
			'repo' => in_array($source?->repo, [null, ''], true) ? null : $source->repo,
			'ref' => $source?->ref,
			'actingUserId' => $actingUserId,
			'credentialId' => $source?->credentialId,
			'applicationUuid' => $local?->uuid,
			'applicationSlug' => $local?->slug,
		];
	}//end applyArguments()
}//end class
