<?php

/**
 * Buildiq SettingsService register-config decode coverage tests.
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

use OCA\Buildiq\Exception\RegisterConfigUnavailableException;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\SettingsService;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use ReflectionMethod;

/**
 * The malformed-JSON branches of the register configuration readers.
 */
#[CoversClass(SettingsService::class)]
#[UsesClass(CallerContext::class)]
#[UsesClass(RegisterConfigUnavailableException::class)]
final class SettingsServiceRegisterConfigDecodeCoverageTest extends TestCase {

	/**
	 * Captured log records.
	 *
	 * @var array<int,array{0:string,1:string}>
	 */
	private array $logs = [];

	/**
	 * Temp files to remove.
	 *
	 * @var array<int,string>
	 */
	private array $tmp = [];

	/**
	 * Remove temp files.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ($this->tmp as $file) {
			if (is_file($file) === true) {
				unlink($file);
			}
		}
	}//end tearDown()

	/**
	 * Build the service with a capturing logger.
	 *
	 * @return SettingsService
	 */
	private function sut(): SettingsService {
		$logs = &$this->logs;
		$logger = new class($logs) extends AbstractLogger {
			/**
			 * Constructor.
			 *
			 * @param array<int,array{0:string,1:string}> $logs Sink.
			 */
			public function __construct(private array &$logs) {
			}//end __construct()

			/**
			 * Record.
			 *
			 * @param mixed $level Level.
			 * @param string|\Stringable $message Message.
			 * @param array<mixed> $context Context.
			 *
			 * @return void
			 */
			public function log($level, string|\Stringable $message, array $context = []): void {
				$this->logs[] = [(string)$level, (string)$message];
			}//end log()
		};

		return new SettingsService(
			appConfig: $this->createMock(IAppConfig::class),
			appManager: $this->createMock(IAppManager::class),
			container: $this->createMock(ContainerInterface::class),
			caller: new CallerContext(
				userSession: $this->createMock(IUserSession::class),
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
			logger: $logger,
		);
	}//end sut()

	/**
	 * Malformed base configuration raises the typed exception and logs the parse error.
	 *
	 * @return void
	 */
	public function testMalformedBaseConfigThrowsTypedExceptionAndLogs(): void {
		$method = new ReflectionMethod(SettingsService::class, 'decodeBaseRegisterConfig');

		try {
			$method->invoke($this->sut(), '{"info": ');
			self::fail('Expected RegisterConfigUnavailableException');
		} catch (RegisterConfigUnavailableException $e) {
			self::assertStringStartsWith('Failed to parse configuration file: ', $e->getMessage());
			self::assertStringContainsString('Syntax error', $e->getMessage());
		}

		self::assertCount(1, $this->logs);
		self::assertSame('error', $this->logs[0][0]);
		self::assertStringContainsString('failed to parse openbuild_register.json', $this->logs[0][1]);
	}//end testMalformedBaseConfigThrowsTypedExceptionAndLogs()

	/**
	 * Well-formed base configuration decodes without logging.
	 *
	 * @return void
	 */
	public function testWellFormedBaseConfigDecodes(): void {
		$method = new ReflectionMethod(SettingsService::class, 'decodeBaseRegisterConfig');

		self::assertSame(['info' => ['version' => '1.2.3']], $method->invoke($this->sut(), '{"info":{"version":"1.2.3"}}'));
		self::assertSame([], $this->logs);
	}//end testWellFormedBaseConfigDecodes()

	/**
	 * A malformed fragment is skipped (null) with a warning naming the file.
	 *
	 * @return void
	 */
	public function testMalformedFragmentIsSkippedWithAWarning(): void {
		$file = $this->tempFile('not json at all');
		$method = new ReflectionMethod(SettingsService::class, 'readRegisterFragment');

		self::assertNull($method->invoke($this->sut(), $file));
		self::assertCount(1, $this->logs);
		self::assertSame('warning', $this->logs[0][0]);
		self::assertStringContainsString('skipping malformed register fragment ' . basename($file), $this->logs[0][1]);
	}//end testMalformedFragmentIsSkippedWithAWarning()

	/**
	 * A fragment that cannot be read is skipped (null) without a log record.
	 *
	 * @return void
	 */
	public function testUnreadableFragmentIsSkippedSilently(): void {
		$missing = sys_get_temp_dir() . '/buildiq-missing-fragment-' . bin2hex(random_bytes(4)) . '.json';
		$method = new ReflectionMethod(SettingsService::class, 'readRegisterFragment');
		$sut = $this->sut();

		// file_get_contents() warns on the missing file; the read must still answer null.
		$warnings = [];
		set_error_handler(
			static function (int $errno, string $errstr) use (&$warnings): bool {
				$warnings[] = $errstr;
				return true;
			}
		);
		try {
			$result = $method->invoke($sut, $missing);
		} finally {
			restore_error_handler();
		}

		self::assertNull($result);
		self::assertCount(1, $warnings);
		self::assertSame([], $this->logs);
	}//end testUnreadableFragmentIsSkippedSilently()

	/**
	 * A well-formed fragment is returned with its name, raw content and data.
	 *
	 * @return void
	 */
	public function testWellFormedFragmentIsReturned(): void {
		$file = $this->tempFile('{"paths":{"/x":{}}}');
		$method = new ReflectionMethod(SettingsService::class, 'readRegisterFragment');

		self::assertSame(
			['name' => basename($file), 'content' => '{"paths":{"/x":{}}}', 'data' => ['paths' => ['/x' => []]]],
			$method->invoke($this->sut(), $file)
		);
		self::assertSame([], $this->logs);
	}//end testWellFormedFragmentIsReturned()

	/**
	 * Write a temp file.
	 *
	 * @param string $content Content.
	 *
	 * @return string The path.
	 */
	private function tempFile(string $content): string {
		$base = tempnam(sys_get_temp_dir(), 'frag');
		unlink($base);
		$file = $base . '.json';
		file_put_contents($file, $content);
		$this->tmp[] = $file;
		return $file;
	}//end tempFile()
}//end class
