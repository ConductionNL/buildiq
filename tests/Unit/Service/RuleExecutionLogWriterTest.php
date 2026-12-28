<?php

/**
 * Unit tests for RuleExecutionLogWriter.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\RuleExecutionLogWriter;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The execution log record: what it holds, what it masks, and that a failed write is reported, not thrown.
 */
final class RuleExecutionLogWriterTest extends TestCase {

	/**
	 * The record handed to saveObject.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $saved = null;

	/**
	 * Object service stand-in.
	 *
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface $objectService;

	/**
	 * Logger stand-in.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface $logger;

	/**
	 * Writer under test.
	 *
	 * @var RuleExecutionLogWriter
	 */
	private RuleExecutionLogWriter $writer;

	/**
	 * Build the writer with a signed-in user.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('sanne');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$this->objectService = $this->createMock(ObjectServiceInterface::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->writer = new RuleExecutionLogWriter($this->objectService, $session, $this->logger);
	}//end setUp()

	/**
	 * Run the data of a persist call.
	 *
	 * @param array<string,mixed> $payload  The raw payload.
	 * @param bool                $maskPii  Whether to mask.
	 * @param string              $callerApp The asking app.
	 *
	 * @return array<string,mixed> The saved record.
	 */
	private function persist(array $payload, bool $maskPii, string $callerApp = ''): array {
		$this->objectService->method('saveObject')->willReturnCallback(
			function (array $object): array {
				$this->saved = $object;
				return $object;
			}
		);
		$this->writer->persist(
			run: ['ruleSetSlug' => 'tax', 'version' => '1.2', 'payload' => $payload, 'maskPii' => $maskPii, 'callerApp' => $callerApp, 'dryRun' => true],
			outcome: ['result' => ['ok' => true], 'triggeredRules' => [3, 'b'], 'executionTime' => 12, 'errors' => []]
		);

		return ($this->saved ?? []);
	}//end persist()

	/**
	 * The record carries the run, the outcome and the signed-in user.
	 *
	 * @return void
	 */
	public function testRecordHoldsRunOutcomeAndUser(): void {
		$log = $this->persist(payload: ['amount' => 5], maskPii: false);

		self::assertSame('tax', $log['ruleSetId']);
		self::assertSame('1.2', $log['ruleSetVersion']);
		self::assertSame('api', $log['triggerContext']);
		self::assertSame('sanne', $log['userId']);
		self::assertTrue($log['dryRun']);
		self::assertSame(['amount' => 5], $log['inputPayload']);
		self::assertSame(['ok' => true], $log['outputResult']);
		self::assertSame(['3', 'b'], $log['triggeredRules']);
		self::assertSame(12, $log['executionDurationMs']);
		self::assertArrayNotHasKey('callerApp', $log);
	}//end testRecordHoldsRunOutcomeAndUser()

	/**
	 * An asking app is recorded and the trigger context follows.
	 *
	 * @return void
	 */
	public function testCallerAppIsTagged(): void {
		$log = $this->persist(payload: [], maskPii: false, callerApp: 'pipelinq');

		self::assertSame('app', $log['triggerContext']);
		self::assertSame('pipelinq', $log['callerApp']);
	}//end testCallerAppIsTagged()

	/**
	 * Masking hides PII fields at every depth and leaves the rest.
	 *
	 * @return void
	 */
	public function testMaskingHidesPiiFieldsAtEveryDepth(): void {
		$log = $this->persist(payload: ['EMAIL' => 'a@b.nl', 'name' => 'Sanne', 'nested' => ['iban' => 'NL01', 'age' => 30]], maskPii: true);

		self::assertSame(
			['EMAIL' => '***', 'name' => 'Sanne', 'nested' => ['iban' => '***', 'age' => 30]],
			$log['inputPayload']
		);
	}//end testMaskingHidesPiiFieldsAtEveryDepth()

	/**
	 * A payload nested past the depth cap is redacted whole.
	 *
	 * @return void
	 */
	public function testTooDeepPayloadIsRedacted(): void {
		$payload = ['leaf' => 'x'];
		for ($i = 0; $i < 70; $i++) {
			$payload = ['n' => $payload];
		}

		$log = $this->persist(payload: $payload, maskPii: true);

		$node = $log['inputPayload'];
		$depth = 0;
		while (isset($node['n']) === true) {
			$node = $node['n'];
			$depth++;
		}

		self::assertSame(['***' => '***'], $node);
		self::assertSame(64, $depth);
	}//end testTooDeepPayloadIsRedacted()

	/**
	 * A failing save is logged as an error and does not escape.
	 *
	 * @return void
	 */
	public function testFailedSaveIsLoggedNotThrown(): void {
		$this->objectService->method('saveObject')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects(self::once())->method('error')->with(
			self::stringContains('failed to persist'),
			self::callback(callback: static fn (array $c): bool => $c['ruleSet'] === 'tax' && $c['exception'] === 'db down')
		);

		$this->writer->persist(
			run: ['ruleSetSlug' => 'tax', 'version' => '1', 'payload' => [], 'maskPii' => false, 'callerApp' => '', 'dryRun' => false],
			outcome: ['result' => [], 'triggeredRules' => [], 'executionTime' => 1, 'errors' => []]
		);
	}//end testFailedSaveIsLoggedNotThrown()
}//end class
