<?php

/**
 * Buildiq TemplateSeedService
 *
 * Shared, idempotent seeding of the four Conduction-curated
 * ApplicationTemplate records. Extracted from SeedApplicationTemplates so the
 * exact same create-missing-never-overwrite logic backs BOTH the install-time
 * repair step (SeedApplicationTemplates) AND the admin-facing first-time-setup
 * action endpoint (SetupController::seedTemplates) — ADR-042. Seeding by slug
 * is idempotent: a slug that already exists is counted as skipped, never
 * overwritten.
 *
 * `seed()` is non-throwing: hard failures (missing fixtures directory, missing
 * or invalid fixture, validation failure, OR write failure) are collected into
 * the returned `errors` array rather than raised, so the HTTP endpoint can
 * report a partial result. The repair-step wrapper re-raises on any collected
 * error to preserve its loud-fail contract (REQ-OBTC-009).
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
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-11
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\TemplateSeedServiceInterface;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\App\IAppManager;
use OCP\AppFramework\Db\DoesNotExistException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Seed Conduction-curated ApplicationTemplate records (idempotent, shared).
 *
 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-11
 */
class TemplateSeedService implements TemplateSeedServiceInterface {

	/**
	 * The four seeded template slugs (one fixture per slug).
	 *
	 * @var array<int,string>
	 */
	public const TEMPLATE_SLUGS = [
		'permit-tracker',
		'stakeholder-consultation',
		'employee-onboarding',
		'incident-reporter',
	];

	/**
	 * The allowed categories per REQ-OBTC-009.
	 *
	 * @var array<int,string>
	 */
	private const ALLOWED_CATEGORIES = [
		'government-services',
		'internal-operations',
		'citizen-engagement',
		'field-work',
	];

	/**
	 * Constructor for TemplateSeedService.
	 *
	 * @param LoggerInterface $logger The logger
	 * @param IAppManager $appManager The app manager (for the fixtures path)
	 * @param ObjectServiceInterface $objectService OpenRegister object service (hard dep via info.xml)
	 *
	 * @return void
	 */
	public function __construct(
		private LoggerInterface $logger,
		private IAppManager $appManager,
		private ObjectServiceInterface $objectService,
	) {
	}//end __construct()

	/**
	 * Seed each bundled ApplicationTemplate fixture. A slug that is not present
	 * is created; an already-seeded slug is re-written in place only when the
	 * bundled fixture carries a newer `version` (semver) — so curated template
	 * improvements propagate to upgraded installs instead of being frozen at
	 * the first-seeded version. Admin-created rows (isSeeded !== true) are never
	 * touched. A slug at or below the stored version is skipped (idempotent).
	 *
	 * Per-run counts and collected errors. `seeded` counts new rows, `updated` counts in-place version
	 * upgrades, `skipped` counts up-to-date/admin rows. `deferred` is set when the register/schema is not
	 * provisioned yet (install ordering) — the caller re-runs on the next repair rather than failing the
	 * install. It was returned but never declared, so SeedApplicationTemplates' check for it read as statically
	 * impossible.
	 *
	 * @return array{seeded:int,updated:int,skipped:int,errors:array<int,string>,deferred?:bool}
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-11
	 */
	#[\Override]
	public function seed(): array {
		$counts = ['seeded' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];

		$fixturesDir = $this->appManager->getAppPath('buildiq') . '/lib/Settings/templates';
		if (is_dir($fixturesDir) === false) {
			$counts['errors'][] = 'Template fixtures directory missing: ' . $fixturesDir;
			return $counts;
		}

		foreach (self::TEMPLATE_SLUGS as $slug) {
			$outcome = $this->seedOne(fixturesDir: $fixturesDir, slug: $slug);
			if ($outcome['result'] === 'deferred') {
				return array_merge($counts, ['errors' => [], 'deferred' => true]);
			}

			$counts = $this->tallied(counts: $counts, outcome: $outcome);
		}

		return $counts;
	}//end seed()

	/**
	 * The counts with one template's outcome added: an error is listed, a known result is counted.
	 *
	 * @param array<string, mixed> $counts The counts so far.
	 * @param array<string, mixed> $outcome The outcome of seeding one template.
	 *
	 * @return array<string, mixed> The counts with the outcome added.
	 */
	private function tallied(array $counts, array $outcome): array {
		if ($outcome['result'] === 'error') {
			$counts['errors'][] = $outcome['error'];
			return $counts;
		}

		if (in_array($outcome['result'], ['seeded', 'updated', 'skipped'], true) === true) {
			++$counts[$outcome['result']];
		}

		return $counts;
	}//end tallied()

	/**
	 * Seed one bundled template: create it, upgrade it in place, or leave it.
	 *
	 * @param string $fixturesDir The directory holding the bundled fixtures.
	 * @param string $slug        The template slug.
	 *
	 * @return array{result: string, error: string} `seeded`, `updated`, `skipped`, `deferred` or `error` (with its message).
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-11
	 */
	private function seedOne(string $fixturesDir, string $slug): array {
		[$data, $fixtureError] = $this->loadFixture(fixturesDir: $fixturesDir, slug: $slug);
		if ($fixtureError !== null) {
			return ['result' => 'error', 'error' => $fixtureError];
		}

		// Upsert semantics: a brand-new slug is created; an already-seeded
		// slug is re-written in place ONLY when the bundled fixture carries a
		// newer version, so curated template improvements reach upgraded
		// installs instead of being frozen at their first-seeded version.
		$existing = $this->findBySlug(slug: $slug);
		$existingUuid = null;
		if ($existing !== null) {
			$existingUuid = $this->updateTargetUuid(fixture: $data, existing: $existing, slug: $slug);
			if ($existingUuid === null) {
				return ['result' => 'skipped', 'error' => ''];
			}
		}

		return $this->writeOne(slug: $slug, data: $data, uuid: $existingUuid);
	}//end seedOne()

	/**
	 * Write one template, new when there is no uuid and in place when there is.
	 *
	 * @param string               $slug The template slug.
	 * @param array<string, mixed> $data The fixture.
	 * @param string|null          $uuid The stored row to rewrite, or null for a new row.
	 *
	 * @return array{result: string, error: string} `seeded`, `updated`, `deferred` or `error` (with its message).
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-11
	 */
	private function writeOne(string $slug, array $data, ?string $uuid): array {
		try {
			$this->saveTemplate(data: $data, uuid: $uuid);
		} catch (DoesNotExistException $e) {
			// Not provisioned yet: defer the whole batch (see saveTemplate()).
			$this->logger->warning(
				'Buildiq: register/application-template schema not available yet — deferring template seeding',
				['slug' => $slug, 'exception' => $e->getMessage()]
			);
			return ['result' => 'deferred', 'error' => ''];
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: failed to seed template',
				['slug' => $slug, 'exception' => $e->getMessage()]
			);
			return ['result' => 'error', 'error' => 'Failed to seed template "' . $slug . '": ' . $e->getMessage()];
		}//end try

		if ($uuid === null) {
			return ['result' => 'seeded', 'error' => ''];
		}

		return ['result' => 'updated', 'error' => ''];
	}//end writeOne()

	/**
	 * Write one template row in system context.
	 *
	 * Seeding runs as a system/anonymous or admin user which cannot satisfy the
	 * ApplicationTemplate schema's create:[admin] guard from the repair context,
	 * so the write bypasses OpenRegister RBAC and multitenancy, matching the
	 * repair step. Passing the existing uuid updates the stored row in place;
	 * a null uuid creates a new row.
	 *
	 * A DoesNotExistException means the buildiq register / application-template
	 * schema is not provisioned yet: the configuration import (InitializeSettings)
	 * has not completed on this pass (e.g. install ordering). The caller defers
	 * seeding rather than failing the install, and a later
	 * `occ maintenance:repair` (or the admin re-import) seeds again. It returns
	 * rather than continues on purpose: every slug targets the SAME hardcoded
	 * register+schema, so a missing schema fails identically for all of them,
	 * and the `deferred` flag tells the caller to re-run rather than report
	 * "seeding complete". If fixtures ever target heterogeneous schemas, a
	 * per-slug `continue` that still surfaces `deferred` would be needed.
	 *
	 * @param array<string,mixed> $data The fixture data.
	 * @param string|null         $uuid The stored row to update, or null to create.
	 *
	 * @return void
	 *
	 * @throws DoesNotExistException When the register or schema is not provisioned yet.
	 */
	private function saveTemplate(array $data, ?string $uuid): void {
		$this->objectService->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'buildiq', schema: 'application-template'),
				uuid: $uuid
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end saveTemplate()

	/**
	 * Read and validate one bundled fixture.
	 *
	 * @param string $fixturesDir The fixtures directory.
	 * @param string $slug        The template slug.
	 *
	 * @return array{0: array<string,mixed>, 1: null}|array{0: null, 1: string} The fixture data, or the error that rejects it.
	 */
	private function loadFixture(string $fixturesDir, string $slug): array {
		$fixturePath = $fixturesDir . '/' . $slug . '.json';
		if (is_file($fixturePath) === false) {
			return [null, 'Missing template fixture: ' . $fixturePath];
		}

		$raw = file_get_contents($fixturePath);
		$data = json_decode($raw, true);
		if (is_array($data) === false) {
			return [null, 'Invalid JSON in template fixture: ' . $fixturePath];
		}

		$validationError = $this->validateFixture(data: $data, slug: $slug);
		if ($validationError !== null) {
			return [null, $validationError];
		}

		return [$data, null];
	}//end loadFixture()

	/**
	 * The uuid of a stored template row the bundled fixture should overwrite in
	 * place, or null when the row is left alone: the fixture is not newer (or
	 * the row is admin-created), or the row's uuid cannot be resolved (logged;
	 * skipping avoids creating a duplicate-slug row).
	 *
	 * @param array<string,mixed> $fixture  The bundled fixture.
	 * @param array<string,mixed> $existing The stored row with the same slug.
	 * @param string              $slug     The template slug.
	 *
	 * @return string|null The uuid to update, or null to skip.
	 */
	private function updateTargetUuid(array $fixture, array $existing, string $slug): ?string {
		if ($this->fixtureIsNewer(fixture: $fixture, stored: $existing) === false) {
			return null;
		}

		$existingUuid = (string)($existing['id'] ?? ($existing['uuid'] ?? ($existing['@self']['id'] ?? '')));
		if ($existingUuid === '') {
			$this->logger->warning(
				'Buildiq: cannot resolve uuid for existing template — skipping update',
				['slug' => $slug]
			);
			return null;
		}

		return $existingUuid;
	}//end updateTargetUuid()

	/**
	 * Decide whether a bundled fixture should overwrite the stored template row.
	 *
	 * True only when the stored row is one we seeded (isSeeded) AND the fixture
	 * version is strictly newer than the stored version. A stored row with no
	 * version predates versioning and is treated as older, so the first
	 * versioned fixture upgrades it. A fixture with no version is never
	 * propagated (nothing to compare — leave the existing row untouched).
	 *
	 * @param array<string,mixed> $fixture The bundled fixture data.
	 * @param array<string,mixed> $stored The existing stored template row.
	 *
	 * @return bool True when the stored row should be updated from the fixture.
	 */
	private function fixtureIsNewer(array $fixture, array $stored): bool {
		// Never clobber a template an admin created themselves.
		if (($stored['isSeeded'] ?? false) !== true) {
			return false;
		}

		$fixtureVersion = (string)($fixture['version'] ?? '');
		if ($fixtureVersion === '') {
			return false;
		}

		$storedVersion = (string)($stored['version'] ?? '');
		if ($storedVersion === '') {
			return true;
		}

		return version_compare($fixtureVersion, $storedVersion, '>');
	}//end fixtureIsNewer()

	/**
	 * Count how many of the bundled template slugs already exist in OpenRegister.
	 * Used by the first-time-setup status endpoint to decide whether the seed
	 * step is already satisfied (side-effect-free, unlike {@see seed()}).
	 *
	 * @return int Number of the four bundled slugs currently present (0-4).
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-4.2
	 */
	public function countSeeded(): int {
		$present = 0;
		foreach (self::TEMPLATE_SLUGS as $slug) {
			if ($this->findBySlug(slug: $slug) !== null) {
				++$present;
			}
		}

		return $present;
	}//end countSeeded()

	/**
	 * Validate a fixture has the minimum required fields per REQ-OBTC-009.
	 *
	 * @param array<string,mixed> $data The decoded fixture
	 * @param string $slug The slug for error messages
	 *
	 * @return string|null A human-readable error message, or null when valid.
	 *
	 * @spec openspec/changes/archive/2026-11-28-openbuild-first-time-setup/tasks.md#task-11
	 */
	private function validateFixture(array $data, string $slug): ?string {
		$missing = self::missingField(data: $data);
		if ($missing !== null) {
			return 'Template "' . $slug . '" missing required field: ' . $missing;
		}

		if (($data['slug'] ?? '') !== $slug) {
			return 'Template fixture filename "' . $slug . '.json" does not match its slug "' . ($data['slug'] ?? '') . '".';
		}

		if (is_array($data['manifest']) === false || isset($data['manifest']['pages']) === false) {
			return 'Template "' . $slug . '" manifest is missing pages.';
		}

		if (in_array($data['category'], self::ALLOWED_CATEGORIES, true) === false) {
			return 'Template "' . $slug . '" has unknown category: ' . $data['category'];
		}

		return null;
	}//end validateFixture()

	/**
	 * The first required fixture field that is absent or empty, or null.
	 *
	 * @param array<string,mixed> $data The decoded fixture.
	 *
	 * @return string|null
	 */
	private static function missingField(array $data): ?string {
		foreach (['slug', 'title', 'description', 'useCase', 'category', 'manifest', 'version'] as $key) {
			if (isset($data[$key]) === false || $data[$key] === '') {
				return $key;
			}
		}

		return null;
	}//end missingField()

	/**
	 * Find an existing template by slug.
	 *
	 * @param string $slug The slug to look up
	 *
	 * @return array<string,mixed>|null The existing record or null when absent.
	 */
	private function findBySlug(string $slug): ?array {
		try {
			$results = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => 'buildiq',
						'schema' => 'application-template',
						'slug' => $slug,
					],
					'limit' => 1,
				]
			);

			if (count($results) === 0) {
				return null;
			}

			return self::asRecord(entry: reset($results));
		} catch (Throwable $e) {
			$this->logger->warning(
				'Buildiq: template lookup failed — treating as absent',
				['slug' => $slug, 'exception' => $e->getMessage()]
			);
			return null;
		}//end try
	}//end findBySlug()

	/**
	 * A lookup result as a plain record, or null when it is neither an array nor serialisable.
	 *
	 * @param mixed $entry The first result.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function asRecord(mixed $entry): ?array {
		if (is_array($entry) === true) {
			return $entry;
		}

		if (is_object($entry) === true && method_exists($entry, 'jsonSerialize') === true) {
			return self::arrayOrNull(value: $entry->jsonSerialize());
		}

		return null;
	}//end asRecord()

	/**
	 * The value when it is an array, otherwise null.
	 *
	 * @param mixed $value Any value.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function arrayOrNull(mixed $value): ?array {
		if (is_array($value) === true) {
			return $value;
		}

		return null;
	}//end arrayOrNull()
}//end class
