<?php

/**
 * Buildiq PromotionFailureRecorder
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Promotion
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

namespace OCA\Buildiq\Service\Promotion;

use OCA\Buildiq\Exception\PromotionFailedException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The on-failure flow of a promotion: log it, archive the target, and raise a
 * {@see PromotionFailedException} (spec REQ-OBVP-009).
 *
 * @spec openspec/specs/version-promotion/spec.md#requirement-on-failure-target-flips-to-archived-and-endpoint-returns-500
 */
class PromotionFailureRecorder {
	/**
	 * Status string applied to a target after a failed promotion (spec REQ-OBVP-009).
	 */
	private const STATUS_ARCHIVED = 'archived';

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger PSR logger
	 * @param VersionRecordStore $store Loads and saves the target version
	 *
	 * @return void
	 */
	public function __construct(
		private readonly LoggerInterface $logger,
		private readonly VersionRecordStore $store,
	) {
	}//end __construct()

	/**
	 * Record a failed promotion and raise it; a failure already raised as a
	 * {@see PromotionFailedException} was recorded once and passes through.
	 *
	 * @param string $targetUuid Target version uuid
	 * @param string $strategy The strategy that was running
	 * @param Throwable $error What went wrong
	 *
	 * @return never
	 *
	 * @throws PromotionFailedException Always
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-59
	 */
	public function fail(string $targetUuid, string $strategy, Throwable $error): never {
		if ($error instanceof PromotionFailedException) {
			throw $error;
		}

		$message = $error->getMessage();
		$this->logger->error(
			'Buildiq: promotion failed (strategy ' . $strategy . ', target ' . $targetUuid . '): ' . $message,
			['exception' => $error]
		);

		try {
			$current = $this->store->loadVersion(uuid: $targetUuid);
			$current['status'] = self::STATUS_ARCHIVED;

			$self = ($current['_self'] ?? []);
			if (is_array($self) === false) {
				$self = [];
			}

			$self['promotionFailedAt'] = gmdate(format: 'Y-m-d\TH:i:s\Z');
			$current['_self'] = $self;

			$this->store->saveVersion(version: $current, uuid: $targetUuid);
		} catch (Throwable $persistError) {
			// Persisting the archived flip itself failed — log and continue
			// so we still surface the original failure to the caller.
			$this->logger->error(
				'Buildiq: failed to persist archived flip for target ' . $targetUuid . ': '
				. $persistError->getMessage(),
				['exception' => $persistError]
			);
		}//end try

		throw new PromotionFailedException(
			strategy: $strategy,
			message: $message,
			previous: $error
		);
	}//end fail()
}//end class
