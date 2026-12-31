<?php

/**
 * Release Test Gate
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Runs an app version's test suite before it is released or promoted onto
 * production, keeps every run as an `app-test-run` object, and stops the
 * release when a check fails (lifecycle-release-test-gate D2, D3).
 *
 * - A green suite lets the release through.
 * - A failing suite throws {@see ReleaseTestsFailedException} with the run,
 *   before the caller writes anything.
 * - An owner may release anyway with a reason; the run then records the
 *   failures, the owner and the reason. A caller who is not an owner, or an
 *   override without a reason, is refused.
 *
 * A run that cannot be stored is logged; the gate itself does not depend on
 * the store, except for an override, which must be recorded or the release
 * does not go ahead.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/app-release-test-gate/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\ReleaseTestsFailedException;
use OCA\Buildiq\Kernel\Contracts\ApplicationVersionServiceInterface;
use OCA\Buildiq\Support\ReleaseOverride;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\AppFramework\Utility\ITimeFactory;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * The test gate in front of a release and a promotion onto production.
 *
 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
 *
 * @phpstan-type RunParts array{
 *     subject: array{application: string, version: string, trigger: string},
 *     report: array{passed: int, failed: int, skipped: int, checks: list<array<string, string>>}
 * }
 * @psalm-type RunParts = array{
 *     subject: array{application: string, version: string, trigger: string},
 *     report: array{passed: int, failed: int, skipped: int, checks: list<array<string, string>>}
 * }
 */
class ReleaseTestGate {

	/**
	 * The schema slug of a stored run.
	 */
	public const TEST_RUN_SCHEMA = 'app-test-run';

	public const TRIGGER_MANUAL = 'manual';
	public const TRIGGER_RELEASE = 'release';
	public const TRIGGER_PROMOTION = 'promotion';

	/**
	 * Constructor.
	 *
	 * @param AppTestSuiteService    $suite         Runs the suite of a version.
	 * @param ObjectServiceInterface $objectService Stores the runs.
	 * @param ITimeFactory           $time          The clock.
	 * @param LoggerInterface        $logger        PSR logger.
	 */
	public function __construct(
		private readonly AppTestSuiteService $suite,
		private readonly ObjectServiceInterface $objectService,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Run the suite before a release or a promotion and stop on a failure.
	 *
	 * @param array<string, mixed>  $application The built app.
	 * @param array<string, mixed>  $version     The version about to reach production, with its manifest.
	 * @param string                $trigger     {@see self::TRIGGER_RELEASE} or {@see self::TRIGGER_PROMOTION}.
	 * @param ReleaseOverride|null  $override    An owner's "release anyway", when asked for.
	 *
	 * @return array<string, mixed> The stored run (its counts, report and any override).
	 *
	 * @throws ReleaseTestsFailedException     When a check fails and no override was given.
	 * @throws RuntimeException                When an override cannot be recorded.
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-release-waits-for-a-green-suite-req-bqrt-004
	 */
	public function guard(array $application, array $version, string $trigger, ?ReleaseOverride $override = null): array {
		$report = $this->suite->run(application: $application, version: $version);
		$subject = self::subjectOf(application: $application, version: $version) + ['trigger' => $trigger];

		if ($report['failed'] === 0) {
			return $this->record(subject: $subject, report: $report, override: null);
		}

		if ($override === null) {
			throw new ReleaseTestsFailedException(run: $this->record(subject: $subject, report: $report, override: null));
		}

		return $this->releaseAnyway(
			outcome: ['subject' => $subject, 'report' => $report, 'app' => (string)($application['slug'] ?? '')],
			override: $override
		);
	}//end guard()

	/**
	 * Record an owner's "release anyway" past a failed suite, and log it.
	 *
	 * @param array{subject: array<string, string>, report: array<string, mixed>, app: string} $outcome  The ids, report and app slug.
	 * @param ReleaseOverride                                                                  $override The owner's override.
	 *
	 * @return array<string, mixed> The stored run.
	 *
	 * @throws RuntimeException When the override cannot be recorded (and ReleaseOverride::assertMayRelease() throws when it is refused).
	 */
	private function releaseAnyway(array $outcome, ReleaseOverride $override): array {
		$override->assertMayRelease();

		$run = $this->record(subject: $outcome['subject'], report: $outcome['report'], override: $override);
		if (($run['id'] ?? '') === '') {
			throw new RuntimeException(message: 'The override could not be recorded, so the version was not released.');
		}

		$this->logger->warning(
			'Buildiq: {user} released {app} past {failed} failed test(s): {reason}',
			['user' => $override->userId, 'app' => $outcome['app'], 'failed' => $outcome['report']['failed'], 'reason' => $override->reason]
		);

		return $run;
	}//end releaseAnyway()

	/**
	 * Run the suite on demand ("Run tests") and keep the run.
	 *
	 * @param array<string, mixed> $application The built app.
	 * @param array<string, mixed> $version     The version, with its manifest.
	 *
	 * @return array<string, mixed> The run, stored when the store accepted it.
	 *
	 * @spec openspec/specs/app-release-test-gate/spec.md#requirement-every-run-is-kept-req-bqrt-005
	 */
	public function runManually(array $application, array $version): array {
		$report = $this->suite->run(application: $application, version: $version);

		$subject = self::subjectOf(application: $application, version: $version) + ['trigger' => self::TRIGGER_MANUAL];

		return $this->record(subject: $subject, report: $report, override: null);
	}//end runManually()


	/**
	 * Store one run. A store failure is logged and answers the run without an id.
	 *
	 * @param array{application: string, version: string, trigger: string}          $subject     Which app, version and trigger the run belongs to.
	 * @param array{passed: int, failed: int, skipped: int, checks: list<array<string, string>>} $report The suite's report.
	 * @param ReleaseOverride|null                                                  $override    The accepted override.
	 *
	 * @return array<string, mixed> The run; `id` set when stored.
	 */
	private function record(array $subject, array $report, ?ReleaseOverride $override): array {
		$run = $this->runRow(parts: ['subject' => $subject, 'report' => $report], override: $override);

		try {
			$saved = $this->objectService->saveObject(
				object: $run,
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(
						register: ApplicationVersionServiceInterface::REGISTER_SLUG,
						schema: self::TEST_RUN_SCHEMA
					)
				)
			);
			$run['id'] = self::savedId(saved: $saved);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: the test run of version {version} could not be stored: {message}',
				['version' => $run['version'], 'message' => $e->getMessage(), 'exception' => $e]
			);
			$run['id'] = '';
		}

		return $run;
	}//end record()

	/**
	 * The stored row of one run: subject, time, counts, checks and, when one
	 * was accepted, the override.
	 *
	 * @param RunParts             $parts    The run's subject (which app, version and trigger it belongs to) and the suite's report.
	 * @param ReleaseOverride|null $override The accepted override.
	 *
	 * @return array<string, mixed> The row, without an id.
	 */
	private function runRow(array $parts, ?ReleaseOverride $override): array {
		$run = [
			'application' => $parts['subject']['application'],
			'version' => $parts['subject']['version'],
			'ranAt' => $this->time->getDateTime()->format(DATE_ATOM),
			'trigger' => $parts['subject']['trigger'],
		] + self::counts(report: $parts['report']);
		if ($override !== null) {
			$run['override'] = ['user' => $override->userId, 'reason' => $override->reason];
		}

		return $run;
	}//end runRow()

	/**
	 * The counts and the checks of a run's report, as the stored row keeps them.
	 *
	 * @param array{passed: int, failed: int, skipped: int, checks: list<array<string, string>>} $report The suite's report.
	 *
	 * @return array{passed: int, failed: int, skipped: int, report: list<array<string, string>>}
	 */
	private static function counts(array $report): array {
		return [
			'passed' => $report['passed'],
			'failed' => $report['failed'],
			'skipped' => $report['skipped'],
			'report' => $report['checks'],
		];
	}//end counts()

	/**
	 * The ids a run is recorded against.
	 *
	 * The caller adds what started the run as `trigger`.
	 *
	 * @param array<string, mixed> $application The built app.
	 * @param array<string, mixed> $version     The version.
	 *
	 * @return array{application: string, version: string}
	 */
	private static function subjectOf(array $application, array $version): array {
		return [
			'application' => self::idOf(object: $application),
			'version' => self::idOf(object: $version),
		];
	}//end subjectOf()

	/**
	 * The uuid of a stored object.
	 *
	 * @param mixed $saved What the store answered.
	 *
	 * @return string
	 *
	 */
	private static function savedId(mixed $saved): string {
		// The stored entity names its uuid itself; anything else is read as an array.
		$uuid = self::entityUuid(saved: $saved);
		if ($uuid !== '') {
			return $uuid;
		}

		if (is_object($saved) === true && method_exists($saved, 'jsonSerialize') === true) {
			$saved = $saved->jsonSerialize();
		}

		return self::idOf(object: (array)$saved);
	}//end savedId()

	/**
	 * The uuid a stored entity names itself, or an empty string for anything else.
	 *
	 * @param mixed $saved What the object service returned.
	 *
	 * @return string
	 */
	private static function entityUuid(mixed $saved): string {
		if (is_object($saved) === true && method_exists($saved, 'getUuid') === true) {
			return (string)$saved->getUuid();
		}

		return '';
	}//end entityUuid()

	/**
	 * The uuid of an object array: `id`, else `uuid`, else `@self.id`.
	 *
	 * @param array<string, mixed> $object The object.
	 *
	 * @return string
	 */
	private static function idOf(array $object): string {
		$self = (array)($object['@self'] ?? []);

		return trim((string)($object['id'] ?? ($object['uuid'] ?? ($self['id'] ?? ''))));
	}//end idOf()
}//end class
