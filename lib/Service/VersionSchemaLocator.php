<?php

/**
 * Buildiq VersionSchemaLocator
 *
 * Finds an application version's schemas that its register no longer lists, so
 * deleting the app with its data removes them too.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/application-detail-ui/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Locates detached version schemas by their namespaced slug.
 *
 * @spec openspec/specs/application-detail-ui/spec.md
 */
class VersionSchemaLocator {
	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Register lookup
	 * @param SchemaMapper $schemaMapper Schema lookup
	 * @param LoggerInterface $logger PSR logger
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Find this app's version schemas that no register lists any more.
	 *
	 * Each version owns schemas named `{app}-{version}-{name}`. An earlier
	 * promotion bug handed the target register the source's schema ids, which
	 * left the target's own schemas attached to no register at all. Walking the
	 * registers' schema lists cannot see those, so "delete all data" left them
	 * behind. This derives every `{name}` the app's registers hold, and looks up
	 * `{app}-{version}-{name}` for every version, so a detached schema is still
	 * found and cleaned up with its version.
	 *
	 * @param string $appSlug The application slug.
	 * @param array<int,array<string,mixed>> $versions The app's version rows.
	 *
	 * @return array<string,array<int,string>> Version slug => schema ids its register does not list.
	 *
	 * @spec openspec/specs/application-detail-ui/spec.md
	 */
	public function findDetachedSchemaIds(string $appSlug, array $versions): array {
		[$versionSlugs, $listed] = $this->listedSchemas(versions: $versions);
		if ($appSlug === '' || $versionSlugs === [] || $listed === []) {
			return [];
		}

		$candidates = $this->candidateSlugs(
			appSlug: $appSlug,
			scope: ['versionSlugs' => $versionSlugs, 'schemaIds' => array_keys($listed)]
		);
		$found      = $this->foundIds(appSlug: $appSlug, candidates: $candidates);

		return $this->unlistedByVersion(found: $found, candidates: $candidates, listed: $listed);
	}//end findDetachedSchemaIds()

	/**
	 * Every `{app}-{version}-{name}` slug a listed schema name could have under
	 * each version, lower-cased, with the version it belongs to.
	 *
	 * @param string $appSlug The application slug.
	 * @param array{versionSlugs: array<int,string>, schemaIds: array<int,int|string>} $scope The version slugs and the listed schema ids.
	 *
	 * @return array<string,string> Lower-cased slug => version slug.
	 */
	private function candidateSlugs(string $appSlug, array $scope): array {
		$candidates = [];
		$names = $this->schemaNames(appSlug: $appSlug, versionSlugs: $scope['versionSlugs'], schemaIds: $scope['schemaIds']);
		foreach ($names as $name) {
			foreach ($scope['versionSlugs'] as $versionSlug) {
				$candidates[strtolower($appSlug . '-' . $versionSlug . '-' . $name)] = $versionSlug;
			}
		}

		return $candidates;
	}//end candidateSlugs()

	/**
	 * The schema ids found by the candidate slugs; none when there are no
	 * candidates or the lookup fails (logged).
	 *
	 * @param string $appSlug The application slug.
	 * @param array<string,string> $candidates Lower-cased slug => version slug.
	 *
	 * @return array<string,mixed> Lower-cased slug => ids.
	 */
	private function foundIds(string $appSlug, array $candidates): array {
		if ($candidates === []) {
			return [];
		}

		try {
			return $this->schemaMapper->findIdsBySlugs(array_keys($candidates));
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: could not look up detached version schemas of {slug}: {message}',
				['slug' => $appSlug, 'message' => $e->getMessage()]
			);
			return [];
		}
	}//end foundIds()

	/**
	 * Group the found schema ids no register lists by their version.
	 *
	 * @param array<string,mixed> $found Lower-cased slug => ids.
	 * @param array<string,string> $candidates Lower-cased slug => version slug.
	 * @param array<string,bool> $listed Schema ids the registers list.
	 *
	 * @return array<string,array<int,string>> Version slug => schema ids.
	 */
	private function unlistedByVersion(array $found, array $candidates, array $listed): array {
		$detached = [];
		foreach ($found as $slug => $ids) {
			$versionSlug = ($candidates[strtolower((string)$slug)] ?? null);
			foreach ((array)$ids as $id) {
				if ($versionSlug !== null && isset($listed[(string)$id]) === false) {
					$detached[$versionSlug][] = (string)$id;
				}
			}
		}

		return $detached;
	}//end unlistedByVersion()

	/**
	 * The app's version slugs and every schema id their registers list.
	 *
	 * @param array<int,array<string,mixed>> $versions The app's version rows.
	 *
	 * @return array{0: array<int,string>, 1: array<string,bool>} Version slugs, listed schema ids.
	 */
	private function listedSchemas(array $versions): array {
		$versionSlugs = [];
		$listed = [];
		foreach ($versions as $version) {
			[$versionSlug, $registerSlug] = self::slugsOf(version: $version);
			if ($versionSlug === '' || $registerSlug === '') {
				continue;
			}

			$versionSlugs[] = $versionSlug;
			$listed += $this->schemaIdsListedBy(registerSlug: $registerSlug);
		}

		return [$versionSlugs, $listed];
	}//end listedSchemas()

	/**
	 * A version's own slug and its register slug, each an empty string when absent.
	 *
	 * @param array<string, mixed> $version The version record.
	 *
	 * @return array{0: string, 1: string}
	 */
	private static function slugsOf(array $version): array {
		return [(string)($version['slug'] ?? ''), (string)($version['register'] ?? '')];
	}//end slugsOf()

	/**
	 * The schema ids a register lists, as keys; none when the register cannot be read.
	 *
	 * @param string $registerSlug The register.
	 *
	 * @return array<string,bool>
	 */
	private function schemaIdsListedBy(string $registerSlug): array {
		try {
			$register = $this->registerMapper->find($registerSlug, _multitenancy: false);
		} catch (Throwable $e) {
			return [];
		}

		$listed = [];
		foreach (($register->getSchemas() ?? []) as $schemaId) {
			$listed[(string)$schemaId] = true;
		}

		return $listed;
	}//end schemaIdsListedBy()

	/**
	 * The `{name}` parts of the listed schemas named `{app}-{version}-{name}`.
	 *
	 * @param string $appSlug The application slug.
	 * @param array<int,string> $versionSlugs The app's version slugs.
	 * @param array<int,int|string> $schemaIds The listed schema ids.
	 *
	 * @return array<int,string> Unique names.
	 */
	private function schemaNames(string $appSlug, array $versionSlugs, array $schemaIds): array {
		$names = [];
		foreach ($schemaIds as $schemaId) {
			$slug = $this->slugOf(schemaId: $schemaId);
			if ($slug === null) {
				continue;
			}

			foreach ($versionSlugs as $versionSlug) {
				$name = $this->nameAfterPrefix(slug: $slug, prefix: $appSlug . '-' . $versionSlug . '-');
				if ($name !== null) {
					$names[$name] = true;
				}
			}
		}

		return array_keys($names);
	}//end schemaNames()

	/**
	 * A schema's slug, or null when the schema cannot be read.
	 *
	 * @param int|string $schemaId The schema id.
	 *
	 * @return string|null
	 */
	private function slugOf(int|string $schemaId): ?string {
		try {
			return (string)$this->schemaMapper->find(id: $schemaId, _rbac: false, _multitenancy: false)->getSlug();
		} catch (Throwable $e) {
			return null;
		}
	}//end slugOf()

	/**
	 * What follows the prefix in a slug, or null when the slug lacks the prefix or ends with it.
	 *
	 * @param string $slug   The schema slug.
	 * @param string $prefix The `{app}-{version}-` prefix.
	 *
	 * @return string|null
	 */
	private function nameAfterPrefix(string $slug, string $prefix): ?string {
		if (str_starts_with($slug, $prefix) === true && strlen($slug) > strlen($prefix)) {
			return substr($slug, strlen($prefix));
		}

		return null;
	}//end nameAfterPrefix()
}//end class
