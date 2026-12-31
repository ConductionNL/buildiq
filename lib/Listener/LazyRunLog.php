<?php

/**
 * LazyRunLog: the automation run log, built at use time.
 *
 * @category Listener
 * @package  OCA\Buildiq\Listener
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Listener;

use OCA\Buildiq\Service\AutomationRunLog;
use OCA\Buildiq\Service\AutomationRunRecorder;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The run log of {@see AutomationApprovalTriggerListener}, built at use time
 * from the same lazily resolved object service: a listener cannot
 * constructor-inject the recorder's published dependencies (see
 * LazyObjectService).
 *
 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
 */
class LazyRunLog {
	/**
	 * Constructor.
	 *
	 * @param ContainerInterface    $container Resolves the time factory.
	 * @param LazyObjectService     $objects   The lazily resolved object service.
	 * @param LoggerInterface       $logger    PSR logger.
	 * @param AutomationRunLog|null $runLog    A run log to use as it is, built at use time when null.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LazyObjectService $objects,
		private readonly LoggerInterface $logger,
		private ?AutomationRunLog $runLog = null,
	) {
	}//end __construct()

	/**
	 * The run log, null when it cannot be built.
	 *
	 * @return AutomationRunLog|null
	 *
	 * @spec openspec/specs/automation-designer/spec.md#requirement-every-run-of-an-automation-that-buildiq-dispatches-is-recorded-req-bqrl-001
	 */
	public function get(): ?AutomationRunLog {
		if ($this->runLog !== null) {
			return $this->runLog;
		}

		try {
			$this->runLog = $this->build();
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: automation runs cannot be recorded: ' . $e->getMessage());
			return null;
		}

		return $this->runLog;
	}//end get()

	/**
	 * Build the run log on the resolved object service.
	 *
	 * @return AutomationRunLog
	 */
	private function build(): AutomationRunLog {
		$objectService = $this->objects->get();
		$recorder      = new AutomationRunRecorder(objectService: $objectService, time: $this->container->get(ITimeFactory::class), logger: $this->logger);

		return new AutomationRunLog(recorder: $recorder, objectService: $objectService, logger: $this->logger);
	}//end build()
}//end class
