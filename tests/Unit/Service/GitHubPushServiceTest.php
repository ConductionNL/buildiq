<?php

/**
 * Buildiq GitHubPushService unit tests
 *
 * This file used to lock the OPPOSITE contract: that the PAT was a method-scoped
 * parameter, not stored on `$this`, and absent from log lines. That is good hygiene
 * around a secret the app should never have had. The app no longer has it — every
 * GitHub call goes through OpenRegister's credential broker, which injects the token
 * server-side — so the tests now pin the absence of the PAT surface itself, plus the
 * fail-closed guards.
 *
 * There is deliberately no happy-path test here. `push()` resolves the broker through
 * the injected container; the container mock below resolves nothing, so the service
 * fails closed — which is exactly the behaviour asserted below. The wire surface is covered where it is
 * actually exercisable: against the live broker on the dev instance.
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
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Values\BrokerAccess;
use OCA\Buildiq\Kernel\Values\PushTarget;
use OCA\Buildiq\Service\GitHub\TokenScrubber;
use OCA\Buildiq\Service\GitHubPushService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Tests for {@see GitHubPushService} — the no-token contract + fail-closed guards.
 */
final class GitHubPushServiceTest extends TestCase {
	/**
	 * A scratch tree with one file, cleaned up by the caller.
	 *
	 * @return string Absolute path to the tree.
	 */
	private function makeTree(): string {
		$treeDir = sys_get_temp_dir() . '/buildiq-test-tree-' . uniqid();
		mkdir($treeDir, 0o755, true);
		file_put_contents($treeDir . '/README.md', '# hello');

		return $treeDir;
	}//end makeTree()

	/**
	 * Remove a scratch tree.
	 *
	 * @param string $treeDir The tree to remove.
	 *
	 * @return void
	 */
	private function removeTree(string $treeDir): void {
		if (is_file($treeDir . '/README.md') === true) {
			unlink($treeDir . '/README.md');
		}

		if (is_dir($treeDir) === true) {
			rmdir($treeDir);
		}
	}//end removeTree()

	/**
	 * Build the service around a container that resolves nothing.
	 *
	 * @return GitHubPushService
	 */
	private function makeService(): GitHubPushService {
		return new GitHubPushService(new NullLogger(), $this->createMock(ContainerInterface::class));
	}//end makeService()

	/**
	 * The core regression: NO method on this service may take a PAT.
	 *
	 * A `$pat` parameter reappearing anywhere means the app has taken custody of the
	 * user's token again, which is the whole thing this change removes. Asserted over
	 * every method — public and private — so it cannot creep back in via a helper.
	 *
	 * @return void
	 */
	public function testNoMethodAcceptsAToken(): void {
		$reflection = new \ReflectionClass(GitHubPushService::class);

		foreach ($reflection->getMethods() as $method) {
			foreach ($method->getParameters() as $parameter) {
				$name = strtolower($parameter->getName());
				self::assertNotSame(
					'pat',
					$name,
					$method->getName() . '() must NOT take a PAT — GitHub auth belongs to the broker'
				);
				self::assertStringNotContainsString(
					'token',
					$name,
					$method->getName() . '() must NOT take a token — GitHub auth belongs to the broker'
				);
			}
		}
	}//end testNoMethodAcceptsAToken()

	/**
	 * push() names a credential, not a secret.
	 *
	 * @return void
	 */
	public function testPushTakesACredentialIdAndAnActingUser(): void {
		$reflection = new \ReflectionMethod(GitHubPushService::class, 'push');
		$types = array_map(static fn ($p) => (string)$p->getType(), $reflection->getParameters());
		self::assertContains(BrokerAccess::class, $types, 'push() must take the broker access, not a secret');

		$access = new \ReflectionClass(BrokerAccess::class);
		$names = array_map(static fn ($p) => $p->getName(), $access->getConstructor()->getParameters());
		self::assertSame(['credentialId', 'actingUserId'], $names, 'the access must name a broker credential UUID');
		self::assertSame(
			['credentialId', 'actingUserId'],
			array_map(static fn ($p) => $p->getName(), $access->getProperties()),
			'the access must carry the credential owner — the background job has no session for the broker to read'
		);
	}//end testPushTakesACredentialIdAndAnActingUser()

	/**
	 * The service holds no HTTP client: it makes no outbound call of its own, so
	 * there is no request it could attach an Authorization header to.
	 *
	 * @return void
	 */
	public function testServiceHoldsNoHttpClient(): void {
		$reflection = new \ReflectionClass(GitHubPushService::class);

		foreach ($reflection->getConstructor()->getParameters() as $parameter) {
			$type = (string)$parameter->getType();
			self::assertStringNotContainsString(
				'IClientService',
				$type,
				'GitHubPushService must not hold an HTTP client — every call goes through the broker'
			);
		}
	}//end testServiceHoldsNoHttpClient()

	/**
	 * Fail closed when the broker cannot serve the call: no fallback, no push.
	 *
	 * OpenRegister IS on the unit-test autoloader, so `isBrokerAvailable()` is true
	 * here and `push()` gets as far as the first broker call — which the injected
	 * container mock cannot resolve. It must throw rather than degrade
	 * to any token-bearing path. Whether the broker is missing, denies the call, or is
	 * simply unreachable, the outcome has to be the same: no repository is created.
	 *
	 * @return void
	 */
	public function testPushFailsClosedWhenTheBrokerCannotServeTheCall(): void {
		$treeDir = $this->makeTree();
		$service = $this->makeService();

		try {
			$service->push(
				jobUuid: 'job-123',
				treeDir: $treeDir,
				access: new BrokerAccess(credentialId: 'cred-uuid'),
				target: new PushTarget(org: 'acme', repo: 'app', visibility: 'public')
			);
			self::fail('push() must throw when the broker cannot serve the call.');
		} catch (RuntimeException $e) {
			// Regression for the swallowed-error-detail bug: the injected
			// container mock resolves no live broker, so `brokerCall()` never
			// reaches a genuine
			// 2xx/non-2xx response and falls through to its `HTTP 0` failure
			// shape (verified against the real CI PHPUnit environment, not
			// assumed) — either way, the thrown message must now carry that
			// diagnostic detail, not just the bare "GitHub create-repo failed."
			// string. Assert the detail is present without pinning to which
			// internal branch produced it — that's an implementation detail,
			// not the requirement this test exists to guard.
			self::assertNotSame(
				'GitHub create-repo failed.',
				$e->getMessage(),
				'The exception message must include diagnostic detail, not just the bare fixed string'
			);
			self::assertStringContainsString(
				'GitHub create-repo failed.',
				$e->getMessage(),
				'The original context must still be present'
			);
		} finally {
			$this->removeTree($treeDir);
		}
	}//end testPushFailsClosedWhenTheBrokerCannotServeTheCall()

	/**
	 * The broker-availability check is a real `class_exists` on OpenRegister's broker,
	 * so an instance without OpenRegister cannot reach the push path at all.
	 *
	 * @return void
	 */
	public function testBrokerAvailabilityIsCheckedAgainstOpenRegister(): void {
		$service = $this->makeService();

		self::assertTrue(
			$service->isBrokerAvailable(),
			'OpenRegister is on the test autoloader, so the broker must resolve'
		);
	}//end testBrokerAvailabilityIsCheckedAgainstOpenRegister()

	/**
	 * An empty credential is refused too — a GitHub export cannot proceed
	 * unauthenticated.
	 *
	 * @return void
	 */
	public function testPushRefusesAnEmptyCredential(): void {
		$treeDir = $this->makeTree();
		$service = $this->makeService();

		$this->expectException(RuntimeException::class);

		try {
			$service->push(
				jobUuid: 'job-123',
				treeDir: $treeDir,
				access: new BrokerAccess(credentialId: ''),
				target: new PushTarget(org: 'acme', repo: 'app')
			);
		} finally {
			$this->removeTree($treeDir);
		}
	}//end testPushRefusesAnEmptyCredential()

	/**
	 * Regression for the swallowed-error-detail bug: a non-2xx broker response's
	 * status and (scrubbed) body must be assembled into the failure detail that
	 * flows into `postJson()`/`createRepo()`'s thrown message — not discarded.
	 *
	 * Exercised directly against the pulled-out assembly method, decoupled from
	 * the container lookup.
	 *
	 * @return void
	 */
	public function testFailureDetailFromStatusIncludesStatusAndBody(): void {
		$service = $this->makeService();
		$method = new \ReflectionMethod(GitHubPushService::class, 'failureDetailFromStatus');
		$method->setAccessible(true);

		$detail = $method->invoke($service, 422, '{"message":"Validation Failed","errors":[{"code":"custom"}]}');

		self::assertStringContainsString('HTTP 422', $detail, 'The upstream status must be present');
		self::assertStringContainsString('Validation Failed', $detail, 'The upstream body detail must be present');
	}//end testFailureDetailFromStatusIncludesStatusAndBody()

	/**
	 * An empty upstream body must not leave a dangling `: ` in the detail.
	 *
	 * @return void
	 */
	public function testFailureDetailFromStatusOmitsBodySuffixWhenBodyIsEmpty(): void {
		$service = $this->makeService();
		$method = new \ReflectionMethod(GitHubPushService::class, 'failureDetailFromStatus');
		$method->setAccessible(true);

		$detail = $method->invoke($service, 404, '');

		self::assertSame('HTTP 404', $detail);
	}//end testFailureDetailFromStatusOmitsBodySuffixWhenBodyIsEmpty()

	/**
	 * A GitHub error body larger than the cap must be truncated, so an
	 * oversized upstream body cannot bloat `errorMessage`.
	 *
	 * @return void
	 */
	public function testFailureDetailFromStatusTruncatesAnOversizedBody(): void {
		$service = $this->makeService();
		$method = new \ReflectionMethod(GitHubPushService::class, 'failureDetailFromStatus');
		$method->setAccessible(true);

		$detail = $method->invoke($service, 500, str_repeat('x', 1000));

		self::assertLessThan(1000, strlen($detail), 'The detail must be capped, not carry the full 1000-char body');
		self::assertStringEndsWith('…', $detail, 'A truncated body must be marked with an ellipsis');
	}//end testFailureDetailFromStatusTruncatesAnOversizedBody()

	/**
	 * The redaction the failure detail leans on strips every token shape, classic
	 * and fine-grained, before the text could reach `errorMessage` or a log line.
	 *
	 * @return void
	 */
	public function testScrubRedactsAGitHubPatShapedToken(): void {
		$tokens = ['gh' . 'p_' . str_repeat('a', 36), 'gh' . 's_' . str_repeat('b', 36), 'github' . '_pat_' . str_repeat('c1_', 27)];
		foreach ($tokens as $token) {
			self::assertSame(
				'upstream rejected [redacted-token] here',
				TokenScrubber::scrub(message: 'upstream rejected ' . $token . ' here')
			);
		}

		self::assertSame('ghp_short and github_pat_short', TokenScrubber::scrub(message: 'ghp_short and github_pat_short'));
	}//end testScrubRedactsAGitHubPatShapedToken()

	/**
	 * `failureSuffix()` is what `postJson()`/`createRepo()` append to their
	 * generic message — pin its exact formatting (a leading `' — '`, nothing
	 * when there is no captured detail).
	 *
	 * @return void
	 */
	public function testFailureSuffixFormatsTheCapturedDetail(): void {
		$service = $this->makeService();

		$detailProperty = new \ReflectionProperty(GitHubPushService::class, 'lastFailureDetail');
		$detailProperty->setAccessible(true);

		$suffixMethod = new \ReflectionMethod(GitHubPushService::class, 'failureSuffix');
		$suffixMethod->setAccessible(true);

		self::assertSame('', $suffixMethod->invoke($service), 'No captured detail must mean no suffix');

		$detailProperty->setValue($service, 'HTTP 403: Resource not accessible by personal access token');
		self::assertSame(
			' — HTTP 403: Resource not accessible by personal access token',
			$suffixMethod->invoke($service)
		);
	}//end testFailureSuffixFormatsTheCapturedDetail()

	/**
	 * The bootstrap pull request carries the fixed branch, title and body.
	 *
	 * Recorded on the former eight-parameter openPullRequest(); the credential and
	 * the acting user reach the broker unchanged.
	 *
	 * @return void
	 */
	public function testTheBootstrapPullRequestIsPostedAsRecorded(): void {
		$calls = [];
		$broker = $this->createMock(\OCA\OpenRegister\Service\Credential\CredentialBrokerService::class);
		$broker->method('request')->willReturnCallback(
			static function (...$args) use (&$calls): array {
				$calls[] = $args;
				return ['status' => 201, 'body' => '{"html_url":"https://github.com/acme/app/pull/1"}'];
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);
		$service = new GitHubPushService(new NullLogger(), $container);

		$url = $service->openPullRequest(
			target: new PushTarget(org: 'acme', repo: 'app'),
			toBranch: 'trunk',
			access: new BrokerAccess(credentialId: 'cred-1', actingUserId: 'alice')
		);

		$this->assertSame('https://github.com/acme/app/pull/1', $url);
		$this->assertSame(
			[
				[
					'cred-1',
					'buildiq',
					'POST',
					'/repos/acme/app/pulls',
					['Accept' => 'application/vnd.github+json', 'Content-Type' => 'application/json'],
					json_encode(
						[
							'title' => 'chore: bootstrap from Buildiq',
							'head' => 'bootstrap',
							'base' => 'trunk',
							'body' => 'This repository was bootstrapped from an Buildiq application export. '
								. 'Review the tree, then run `composer install` and `npm install` locally before merging.',
						]
					),
					'alice',
				],
			],
			$calls
		);
	}//end testTheBootstrapPullRequestIsPostedAsRecorded()

	/**
	 * A service whose broker answers every call with the given status, and the logger it writes to.
	 *
	 * @param int                                                      $status The HTTP status the broker answers.
	 * @param \Psr\Log\LoggerInterface&\PHPUnit\Framework\MockObject\MockObject $logger The logger.
	 *
	 * @return GitHubPushService
	 */
	private function serviceAnswering(int $status, \Psr\Log\LoggerInterface $logger): GitHubPushService {
		$broker = $this->createMock(\OCA\OpenRegister\Service\Credential\CredentialBrokerService::class);
		$broker->method('request')->willReturn(['status' => $status, 'body' => '{"message":"Nope"}']);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturn($broker);

		return new GitHubPushService($logger, $container);
	}//end serviceAnswering()

	/**
	 * A failed call that a caller turns into an error is logged with its method, path and status.
	 *
	 * @return void
	 */
	public function testAFailedCallIsLogged(): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->stringContains('Buildiq GitHub push: POST /repos/acme/app/pulls returned HTTP 422')
		);

		$this->expectException(RuntimeException::class);
		$this->serviceAnswering(status: 422, logger: $logger)->openPullRequest(
			target: new PushTarget(org: 'acme', repo: 'app'),
			toBranch: 'trunk',
			access: new BrokerAccess(credentialId: 'cred-1', actingUserId: 'alice')
		);
	}//end testAFailedCallIsLogged()

	/**
	 * The 404 that tells the repository is absent is the wanted answer, so it is not logged.
	 *
	 * @return void
	 */
	public function testTheAbsentRepositoryCheckLogsNothing(): void {
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->never())->method('warning');

		$method = new \ReflectionMethod(GitHubPushService::class, 'assertRepoAbsent');
		$method->invoke(
			$this->serviceAnswering(status: 404, logger: $logger),
			new PushTarget(org: 'acme', repo: 'app'),
			new BrokerAccess(credentialId: 'cred-1', actingUserId: 'alice')
		);
	}//end testTheAbsentRepositoryCheckLogsNothing()

	/**
	 * Without OpenRegister's broker the push fails closed before any credential or tree is read.
	 *
	 * @return void
	 */
	public function testPushFailsClosedWithoutTheBroker(): void {
		$service = $this->getMockBuilder(GitHubPushService::class)
			->setConstructorArgs([new NullLogger(), $this->createMock(ContainerInterface::class)])
			->onlyMethods(['isBrokerAvailable'])
			->getMock();
		$service->method('isBrokerAvailable')->willReturn(false);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('GitHub push requires the OpenRegister credential broker, which is not available.');

		$service->push(
			jobUuid: 'job-123',
			treeDir: '/nonexistent',
			access: new BrokerAccess(credentialId: 'cred-uuid'),
			target: new PushTarget(org: 'acme', repo: 'app')
		);
	}//end testPushFailsClosedWithoutTheBroker()
}//end class
