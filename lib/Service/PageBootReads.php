<?php

/**
 * PageBootReads
 *
 * Answers the shell's boot reads (setup status, walkthrough preferences)
 * while the page renders, so the page carries them as initial state and the
 * browser does not ask for them in its first request burst.
 *
 * @category  Service
 * @package   OCA\Buildiq\Service
 * @author    Conduction b.v. <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git_id>
 * @link      https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/specs/first-time-setup/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Controller\SetupController;
use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\PageBootReadsInterface;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * The page's boot reads, answered server-side.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 * @author   Conduction b.v. <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/buildiq
 *
 * @spec openspec/specs/first-time-setup/spec.md
 */
final class PageBootReads implements PageBootReadsInterface {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container Resolves the setup controller only for an admin's page.
	 * @param IConfig $config Per-user preference store.
	 * @param IGroupManager $groups Tells an admin from anyone else.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly IConfig $config,
		private readonly IGroupManager $groups,
	) {
	}//end __construct()

	/**
	 * The setup status this user would read from `GET /api/setup/status`.
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/first-time-setup/spec.md
	 */
	#[\Override]
	public function setupStatus(IUser $user): ?array {
		if ($this->groups->isAdmin($user->getUID()) === false) {
			return ['forbidden' => true];
		}

		try {
			return $this->container->get(SetupController::class)->report();
		} catch (Throwable) {
			return null;
		}
	}//end setupStatus()

	/**
	 * The walkthrough's last-seen version and progress for this user.
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return array{seen: ?string, progress: ?string}
	 *
	 * @spec openspec/specs/openbuild-walkthrough-editor/spec.md
	 */
	#[\Override]
	public function walkthroughPreferences(IUser $user): array {
		return [
			'seen'     => $this->preference(user: $user, key: self::WALKTHROUGH_KEY),
			'progress' => $this->preference(user: $user, key: self::WALKTHROUGH_KEY . '-progress'),
		];
	}//end walkthroughPreferences()

	/**
	 * Every stored preference of the user, `{values: {<stored key>: <value>}}`.
	 *
	 * @param IUser $user The signed-in user.
	 *
	 * @return array{values: object}
	 *
	 * @spec openspec/specs/frontend-foundation/spec.md
	 */
	#[\Override]
	public function userPreferences(IUser $user): array {
		$values = [];
		foreach ($this->config->getUserKeys($user->getUID(), AppIdentity::APP_ID) as $stored) {
			if (str_starts_with($stored, 'pref_') === false) {
				continue;
			}

			$value = $this->config->getUserValue($user->getUID(), AppIdentity::APP_ID, $stored, '');
			$key   = substr($stored, 5);
			if ($key !== '' && $value !== '') {
				$values[$key] = $value;
			}
		}

		return ['values' => (object) $values];
	}//end userPreferences()

	/**
	 * One stored preference, read exactly as PreferencesController reads it.
	 *
	 * @param IUser $user The signed-in user.
	 * @param string $key The preference key.
	 *
	 * @return string|null The stored value, or null when unset.
	 */
	private function preference(IUser $user, string $key): ?string {
		$safeKey = substr((string)preg_replace('/[^a-z0-9-]/', '', strtolower($key)), 0, 59);
		$value   = $this->config->getUserValue($user->getUID(), AppIdentity::APP_ID, 'pref_' . $safeKey, '');
		if ($value === '') {
			return null;
		}

		return $value;
	}//end preference()
}//end class
