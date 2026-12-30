<?php

/**
 * Buildiq Version Request Params
 *
 * Reads the request parameters of the application versions endpoints: the
 * body without the route, and the release request with its notes and an
 * owner override.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Support\ReleaseOverride;
use OCA\Buildiq\Support\ReleaseRequest;
use OCP\IRequest;
use OCP\IUser;

/**
 * The request parameters of the application versions endpoints.
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-14
 */
final class VersionRequestParams {
	/**
	 * Constructor.
	 *
	 * @param IRequest $request The current request.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IRequest $request,
	) {
	}//end __construct()

	/**
	 * Read the JSON / form payload from the current request.
	 *
	 * @return array<string,mixed>
	 */
	public function collectPayload(): array {
		$params = $this->request->getParams();
		unset($params['_route']);
		return $params;
	}//end collectPayload()

	/**
	 * The release as the caller asked for it: who, their notes and their override.
	 *
	 * The caller is an owner (release() checks it first), so an override is theirs to give.
	 *
	 * @param IUser $user The releasing owner.
	 *
	 * @return ReleaseRequest
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is a pure value-object factory.
	 */
	public function releaseRequest(IUser $user): ReleaseRequest {
		return new ReleaseRequest(
			publishedBy: $user->getUID(),
			notes: $this->releaseNotes(),
			override: $this->ownerOverride(userId: $user->getUID())
		);
	}//end releaseRequest()

	/**
	 * The release override the request asks for, given by an owner.
	 *
	 * @param string $userId The owner's user id.
	 *
	 * @return ReleaseOverride|null Null when the request carries no override
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ReleaseOverride::fromRequest() is a pure value-object factory.
	 */
	private function ownerOverride(string $userId): ?ReleaseOverride {
		return ReleaseOverride::fromRequest(param: $this->request->getParam('override'), userId: $userId, byOwner: true);
	}//end ownerOverride()

	/**
	 * The release notes the caller sent with a release, or null.
	 *
	 * @return string|null The notes as a string, or null when none (or not a string) were sent
	 *
	 * @spec openspec/specs/openbuild-runtime/spec.md#requirement-versionhistoryvue-lists-snapshots-for-an-application
	 */
	private function releaseNotes(): ?string {
		$notes = $this->request->getParam('notes');
		if (is_string($notes) === false) {
			return null;
		}

		return $notes;
	}//end releaseNotes()
}//end class
