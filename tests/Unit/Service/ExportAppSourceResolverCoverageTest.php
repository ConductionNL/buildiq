<?php

/**
 * Coverage tests for ExportAppSourceResolver.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ExportAppSourceResolver;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\Buildiq\Support\SlugSearch;
use OCA\OpenRegister\Contract\ObjectEntityInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Contract\RegisterSlugResolution;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for {@see ExportAppSourceResolver}.
 */
#[CoversClass(ExportAppSourceResolver::class)]
#[UsesClass(ObjectRecord::class)]
#[UsesClass(SlugSearch::class)]
final class ExportAppSourceResolverCoverageTest extends TestCase {

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var RegisterSlugResolverInterface&MockObject
	 */
	private RegisterSlugResolverInterface&MockObject $slugs;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Set up doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->slugs   = $this->createMock(RegisterSlugResolverInterface::class);
		$this->logger  = $this->createMock(LoggerInterface::class);
	}//end setUp()

	/**
	 * The resolver.
	 *
	 * @return ExportAppSourceResolver
	 */
	private function resolver(): ExportAppSourceResolver {
		return new ExportAppSourceResolver(objectService: $this->objects, slugResolver: $this->slugs, logger: $this->logger);
	}//end resolver()

	/**
	 * Resolve buildiq's register to this slug, or to none.
	 *
	 * @param string|null $slug The slug.
	 *
	 * @return void
	 */
	private function register(?string $slug): void {
		$state = RegisterSlugResolution::RESOLVED;
		if ($slug === null) {
			$state = RegisterSlugResolution::ABSENT;
		}

		$this->slugs->method('resolve')->with('buildiq')->willReturn(
			new RegisterSlugResolution('buildiq', $slug, $state, ['buildiq'], $slug === null ? [] : [$slug])
		);
	}//end register()

	/**
	 * The application as an entity.
	 *
	 * @param array<string,mixed> $data The fields.
	 *
	 * @return ObjectEntityInterface
	 */
	private function entity(array $data): ObjectEntityInterface {
		$entity = $this->createMock(ObjectEntityInterface::class);
		$entity->method('jsonSerialize')->willReturn($data);
		return $entity;
	}//end entity()

	/**
	 * A failing, missing or empty application resolves to nothing.
	 *
	 * @return void
	 */
	public function testUnloadableApplications(): void {
		$this->objects->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('gone')),
			null,
			$this->entity([])
		);
		$this->objects->expects($this->never())->method('searchObjectsBySlug');
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq export: could not load application app-1: gone');

		$resolver = $this->resolver();
		$this->assertNull($resolver->resolveSource(applicationUuid: 'app-1', semver: '1.0.0'));
		$this->assertNull($resolver->resolveSource(applicationUuid: 'app-1', semver: '1.0.0'));
		$this->assertNull($resolver->resolveSource(applicationUuid: 'app-1', semver: '1.0.0'));
	}//end testUnloadableApplications()

	/**
	 * Without buildiq's register on the instance, or when the listing fails, the app comes with no version.
	 *
	 * @return void
	 */
	public function testNoRegisterOrFailingListingGivesNoVersion(): void {
		$this->objects->method('find')->willReturn($this->entity(['id' => 'app-1']));
		$this->register(slug: null);
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq export: Buildiq\'s own register is not on this instance.');

		$this->assertSame(['application' => ['id' => 'app-1'], 'version' => []], $this->resolver()->resolveSource('app-1', '1.0.0'));

		$this->setUp();
		$this->objects->method('find')->willReturn($this->entity(['id' => 'app-1']));
		$this->register(slug: 'buildiq-2');
		$this->objects->method('searchObjectsBySlug')->willThrowException(new RuntimeException('list down'));
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq export: could not list application versions: list down');

		$this->assertSame([], $this->resolver()->resolveSource('app-1', '1.0.0')['version']);
	}//end testNoRegisterOrFailingListingGivesNoVersion()

	/**
	 * With no slug or semver match, the production version (by `@self.id`) is picked; other apps' versions never are.
	 *
	 * @return void
	 */
	public function testFallsBackToTheProductionVersion(): void {
		$this->objects->method('find')->willReturn($this->entity(['id' => 'app-1', 'productionVersion' => 'v-prod']));
		$this->register(slug: 'buildiq');
		$this->objects->method('searchObjectsBySlug')
			->with('buildiq', 'applicationVersion', ['_limit' => 1000], false, false)
			->willReturn(
				[
					['uuid' => 'v-dev', 'slug' => 'dev', 'semver' => '2.0.0', 'application' => 'app-1'],
					['@self' => ['id' => 'v-prod'], 'slug' => 'prod', 'semver' => '1.0.0', 'application' => 'app-1'],
					['id' => 'v-other', 'slug' => 'x', 'semver' => '9.9.9', 'application' => 'app-2'],
				]
			);

		$resolver = $this->resolver();

		$this->assertSame('prod', $resolver->resolveSource('app-1', '9.9.9')['version']['slug']);
		$this->assertSame('dev', $resolver->resolveSource('app-1', '2.0.0')['version']['slug']);
		$this->assertSame('dev', $resolver->resolveSource('app-1', '1.0.0', 'dev')['version']['slug']);
	}//end testFallsBackToTheProductionVersion()

	/**
	 * A blank version slug or semver on the job matches no version: the production version answers instead.
	 *
	 * @return void
	 */
	public function testABlankSlugOrSemverMatchesNoVersion(): void {
		$this->objects->method('find')->willReturn($this->entity(['id' => 'app-1', 'productionVersion' => 'v-prod']));
		$this->register(slug: 'buildiq');
		$this->objects->method('searchObjectsBySlug')
			->with('buildiq', 'applicationVersion', ['_limit' => 1000], false, false)
			->willReturn(
				[
					['uuid' => 'v-a', 'semver' => '1.0.0', 'application' => 'app-1'],
					['@self' => ['id' => 'v-prod'], 'slug' => 'prod', 'semver' => '2.0.0', 'application' => 'app-1'],
					['uuid' => 'v-c', 'slug' => 'c', 'application' => 'app-1'],
				]
			);

		$resolver = $this->resolver();

		$this->assertSame('prod', $resolver->resolveSource('app-1', '2.0.0')['version']['slug']);
		$this->assertSame('prod', $resolver->resolveSource('app-1', '', 'zzz')['version']['slug']);
	}//end testABlankSlugOrSemverMatchesNoVersion()
}//end class
