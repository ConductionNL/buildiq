<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for FormLiveBindingIndex's skip paths.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\FormLiveBindingIndex;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Forms that cannot be bound are skipped; a corrupt index is ignored and logged.
 *
 * @category Test
 * @package  Buildiq
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl
 * @link     https://github.com/ConductionNL/buildiq
 */
#[CoversClass(FormLiveBindingIndex::class)]
final class FormLiveBindingIndexCoverageTest extends TestCase {

	/**
	 * App config mock.
	 *
	 * @var IAppConfig&MockObject
	 */
	private IAppConfig&MockObject $appConfig;

	/**
	 * Logger mock.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The stored index value.
	 *
	 * @var string
	 */
	private string $stored = '';

	/**
	 * Every value written.
	 *
	 * @var list<string>
	 */
	private array $writes = [];

	/**
	 * Wire an in-memory app config.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->appConfig = $this->createMock(IAppConfig::class);
		$this->appConfig->method('getValueString')->willReturnCallback(fn (): string => $this->stored);
		$this->appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value): bool {
				$this->writes[] = $value;
				$this->stored = $value;
				return true;
			}
		);
		$this->logger = $this->createMock(LoggerInterface::class);

	}//end setUp()

	/**
	 * The index under test.
	 *
	 * @return FormLiveBindingIndex
	 */
	private function index(): FormLiveBindingIndex {
		return new FormLiveBindingIndex($this->appConfig, $this->logger);

	}//end index()

	/**
	 * A form page.
	 *
	 * @param string $endpoint The submit endpoint.
	 * @param array<int,mixed> $fields The fields.
	 *
	 * @return array<string,mixed>
	 */
	private static function form(string $endpoint, array $fields): array {
		return ['type' => 'form', 'config' => ['submitEndpoint' => $endpoint, 'fields' => $fields]];

	}//end form()

	/**
	 * A version without live forms, never indexed before, writes nothing.
	 *
	 * @return void
	 */
	public function testVersionWithoutBindingsAndNoEntryWritesNothing(): void {
		$this->index()->reindexVersion('v1', ['register' => 'zaken', 'manifest' => ['pages' => []]]);

		$this->assertSame([], $this->writes);

	}//end testVersionWithoutBindingsAndNoEntryWritesNothing()

	/**
	 * Forms posting elsewhere, or to the version register token without a register, are not bound;
	 * malformed fields are skipped and the valid ones bound.
	 *
	 * @return void
	 */
	public function testUnboundableFormsAndMalformedFieldsAreSkipped(): void {
		$formatField = ['key' => 'bsn', 'format' => 'bsn'];
		$this->index()->reindexVersion(
			'v1',
			[
				'register' => '',
				'manifest' => [
					'pages' => [
						self::form('/apps/other/api/things', [$formatField]),
						self::form('/api/objects/{registerSlug}/klacht', [$formatField]),
						self::form(
							'/index.php/apps/openregister/api/objects/zaken/klacht',
							[
								'loose',
								['key' => '', 'format' => 'iban'],
								['key' => 'total', 'calculate' => ['ruleSet' => 'fee', 'output' => 'amount', 'inputs' => ['a', 3]]],
								$formatField,
							]
						),
					],
				],
			]
		);

		$this->assertCount(1, $this->writes);
		$this->assertCount(1, json_decode($this->stored, true)['v1']);
		$bindings = $this->index()->bindingsFor(['zaken'], ['klacht']);
		$this->assertCount(1, $bindings);
		$this->assertSame(['bsn' => 'bsn'], $bindings[0]['formats']);
		$this->assertSame(
			[['field' => 'total', 'ruleSet' => 'fee', 'output' => 'amount', 'inputs' => ['a']]],
			$bindings[0]['calculate']
		);
		$this->assertSame([], $this->index()->bindingsFor(['{registerSlug}', ''], ['klacht']));

	}//end testUnboundableFormsAndMalformedFieldsAreSkipped()

	/**
	 * A stored index that is not JSON reads as empty and is logged.
	 *
	 * @return void
	 */
	public function testCorruptIndexReadsAsEmptyAndWarns(): void {
		$this->stored = '{not json';
		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('not valid JSON'));

		$this->assertTrue($this->index()->isEmpty());

	}//end testCorruptIndexReadsAsEmptyAndWarns()

}//end class
