<?php

/**
 * Buildiq VersionMergeRunner
 *
 * Previews and applies the merge of one version into another
 * (lifecycle-git-branches, REQ-BQGB-003 / REQ-BQGB-004). The target must be
 * a draft and not the production version. A preview returns the merged state,
 * the conflicts and the target's manifest hash; an apply refuses a target whose
 * hash moved since, an unchosen conflict and an unconfirmed breaking schema
 * change, and then writes the schemas, the manifest (through the save hook, so
 * the semver moves as with any edit) and the target's new `branchBase`.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Branch
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/tasks.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Branch;

use InvalidArgumentException;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Kernel\Contracts\VersionMergeRunnerInterface;
use OCA\Buildiq\Service\VersionMergeService;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * Runs a version merge: preview first, write once.
 *
 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-merge-only-writes-a-draft-that-has-not-moved-req-bqgb-004
 */
class VersionMergeRunner implements VersionMergeRunnerInterface {

	/**
	 * Constructor.
	 *
	 * @param VersionMergeService    $merger   The three-way merge.
	 * @param VersionSchemaWriter    $schemas  Saves the merged schemas.
	 * @param VersionBranchService   $branches Builds the new `branchBase`; holds the state reader and version service.
	 * @param ObjectServiceInterface $objects  Saves the target version.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly VersionMergeService $merger,
		private readonly VersionSchemaWriter $schemas,
		public readonly VersionBranchService $branches,
		private readonly ObjectServiceInterface $objects,
	) {
	}//end __construct()

	/**
	 * A new draft version branched from the source version.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param array<string,mixed> $source      The version to branch from.
	 * @param string              $name        The new version's slug.
	 *
	 * @return array<string,mixed> The new version.
	 *
	 * @throws VersionBranchRefused When the name is not a valid slug (400) or its register is taken (409).
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-starts-a-branch-from-a-version-req-bqgb-001
	 */
	#[\Override]
	public function startBranch(array $application, array $source, string $name): array {
		return $this->branches->start(application: $application, source: $source, name: $name);
	}//end startBranch()

	/**
	 * The merge of the source version into the target version, written nowhere.
	 *
	 * @param array<string,mixed> $application The Application (`productionVersion`).
	 * @param array<string,mixed> $source      The version merged in.
	 * @param array<string,mixed> $target      The version merged into.
	 *
	 * @return array<string,mixed> `manifest`, `schemas`, `conflicts`, `breaking` and the target's `targetHash`.
	 *
	 * @throws VersionBranchRefused When the target cannot take a merge or the pair has no common base.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	#[\Override]
	public function previewMerge(array $application, array $source, array $target): array {
		return $this->preview(application: $application, request: new VersionMergeRequest(source: $source, target: $target));
	}//end previewMerge()

	/**
	 * Apply the merge of the source version into the target version and write the target.
	 *
	 * @param array<string,mixed> $application The Application (`productionVersion`).
	 * @param array<string,mixed> $source      The version merged in.
	 * @param array<string,mixed> $target      The version merged into.
	 * @param array<string,mixed> $resolution  `choices`, the previewed `targetHash` and `acknowledgeBreaking`.
	 *
	 * @return array<string,mixed> The saved target version.
	 *
	 * @throws VersionBranchRefused When anything would make the write wrong; nothing is written then.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-merge-only-writes-a-draft-that-has-not-moved-req-bqgb-004
	 */
	#[\Override]
	public function applyMerge(array $application, array $source, array $target, array $resolution): array {
		return $this->apply(
			application: $application,
			request: new VersionMergeRequest(source: $source, target: $target, resolution: $resolution)
		);
	}//end applyMerge()

	/**
	 * The merge of the request's source into its target, written nowhere.
	 *
	 * @param array<string,mixed> $application The Application (`productionVersion`).
	 * @param VersionMergeRequest $request     The two versions.
	 *
	 * @return array<string,mixed> `manifest`, `schemas`, `conflicts`, `breaking` and the target's `targetHash`.
	 *
	 * @throws VersionBranchRefused When the target cannot take a merge or the pair has no common base.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-maker-merges-a-branch-and-picks-a-side-per-conflict-req-bqgb-003
	 */
	public function preview(array $application, VersionMergeRequest $request): array {
		$states = $this->states(application: $application, request: $request);
		$merged = $this->merger->merge(base: $states['base'], source: $states['source'], target: $states['target']);

		return $merged + [
			'breaking' => $this->schemas->breakingChanges(current: $states['target']['schemas'], merged: $merged['schemas']),
			'targetHash' => $this->hashOf(version: $request->target),
		];
	}//end preview()

	/**
	 * Apply the merge with the request's choices and write the target.
	 *
	 * @param array<string,mixed> $application The Application (`productionVersion`).
	 * @param VersionMergeRequest $request     The versions, choices, previewed hash and confirmation.
	 *
	 * @return array<string,mixed> The saved target version.
	 *
	 * @throws VersionBranchRefused When anything would make the write wrong; nothing is written then.
	 *
	 * @spec openspec/changes/archive/2026-11-24-lifecycle-git-branches/specs/app-version-branches/spec.md#requirement-a-merge-only-writes-a-draft-that-has-not-moved-req-bqgb-004
	 */
	public function apply(array $application, VersionMergeRequest $request): array {
		$states = $this->states(application: $application, request: $request);
		if ($request->targetHash() !== $this->hashOf(version: $request->target)) {
			throw new VersionBranchRefused(errorCode: 'target_changed', detail: 'The target version changed after the preview. Preview the merge again.');
		}

		try {
			$merged = $this->merger->apply(base: $states['base'], source: $states['source'], target: $states['target'], choices: $request->choices());
		} catch (InvalidArgumentException $e) {
			throw new VersionBranchRefused(errorCode: 'unresolved_conflicts', detail: $e->getMessage());
		}

		$breaking = $this->schemas->breakingChanges(current: $states['target']['schemas'], merged: $merged['schemas']);
		if ($breaking !== [] && $request->acknowledgeBreaking() === false) {
			throw new VersionBranchRefused(errorCode: 'breaking_change', detail: 'The merge makes a breaking schema change: ' . implode(' ', $breaking));
		}

		$this->schemas->write(version: $request->target, schemas: $merged['schemas']);

		return $this->saveTarget(
			request: $request,
			changes: [
				'manifest' => $merged['manifest'],
				'branchBase' => $this->branches->baseOf(source: $request->source, snapshot: $states['source']),
			]
		);
	}//end apply()

	/**
	 * Save the target's merged manifest and its new `branchBase`.
	 *
	 * @param VersionMergeRequest                                                   $request The merge.
	 * @param array{manifest: array<string,mixed>, branchBase: array<string,mixed>} $changes The neutral merged manifest and the new `branchBase`.
	 *
	 * @return array<string,mixed>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function saveTarget(VersionMergeRequest $request, array $changes): array {
		$current = $request->target;
		$next    = $current;
		unset($next['@self']);
		$next['manifest']   = $this->branches->state->restore(manifest: $changes['manifest'], version: $current);
		$next['branchBase'] = $changes['branchBase'];
		$uuid = (string)($current['id'] ?? $current['uuid'] ?? '');

		return ObjectRecord::toArray(
			object: $this->objects->saveObject(
				object: $this->branches->versions->onSave(current: $current, next: $next),
				options: $this->versionSaveOptions(uuid: $uuid)
			)
		);
	}//end saveTarget()

	/**
	 * The save options that address one ApplicationVersion by uuid.
	 *
	 * @param string $uuid The version's uuid.
	 *
	 * @return ObjectSaveOptions
	 */
	private function versionSaveOptions(string $uuid): ObjectSaveOptions {
		return new ObjectSaveOptions(
			target: new ObjectFindTarget(
				register: ApplicationVersionServiceInterface::REGISTER_SLUG,
				schema: ApplicationVersionServiceInterface::APPLICATION_VERSION_SCHEMA
			),
			uuid: $uuid
		);
	}//end versionSaveOptions()

	/**
	 * The base, source and target states of an allowed merge.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param VersionMergeRequest $request     The two versions.
	 *
	 * @return array{base: array<string,mixed>, source: array<string,mixed>, target: array<string,mixed>}
	 *
	 * @throws VersionBranchRefused When the target is production or not a draft, or there is no common base.
	 */
	private function states(array $application, VersionMergeRequest $request): array {
		self::guardTarget(application: $application, target: $request->target);
		try {
			$base = $this->merger->baseFor(source: $request->source, target: $request->target);
		} catch (InvalidArgumentException $e) {
			throw new VersionBranchRefused(errorCode: 'no_common_base', detail: $e->getMessage(), status: 422);
		}

		return [
			'base' => $base,
			'source' => $this->branches->state->read(version: $request->source),
			'target' => $this->branches->state->read(version: $request->target),
		];
	}//end states()

	/**
	 * Refuse a target that is the production version or not a draft.
	 *
	 * @param array<string,mixed> $application The Application.
	 * @param array<string,mixed> $target      The target version.
	 *
	 * @return void
	 *
	 * @throws VersionBranchRefused When the target cannot take a merge.
	 */
	private static function guardTarget(array $application, array $target): void {
		if (self::isProduction(application: $application, version: $target) === true) {
			throw new VersionBranchRefused(
				errorCode: 'target_is_production',
				detail: 'The production version changes through release and promotion only.',
				status: 422
			);
		}

		if ((string)($target['status'] ?? 'draft') !== 'draft') {
			throw new VersionBranchRefused(errorCode: 'target_not_draft', detail: 'Only a draft version takes a merge.', status: 422);
		}
	}//end guardTarget()

	/**
	 * Whether the version is the application's production version.
	 *
	 * @param array<string, mixed> $application The application.
	 * @param array<string, mixed> $version     The version.
	 *
	 * @return bool
	 */
	private static function isProduction(array $application, array $version): bool {
		$uuid = (string)($version['id'] ?? $version['uuid'] ?? '');
		return $uuid !== '' && $uuid === (string)($application['productionVersion'] ?? '');
	}//end isProduction()

	/**
	 * The hash of a version's manifest as stored.
	 *
	 * @param array<string,mixed> $version The version.
	 *
	 * @return string
	 */
	private function hashOf(array $version): string {
		$manifest = [];
		if (is_array($version['manifest'] ?? null) === true) {
			$manifest = $version['manifest'];
		}

		return $this->branches->versions->hashManifest(manifest: $manifest);
	}//end hashOf()
}//end class
