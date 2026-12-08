<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\RulesController;
use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCA\Buildiq\Service\RuleObjectReader;
use OCA\Buildiq\Service\RuleSetColumns;
use OCA\Buildiq\Service\RuleSetVersioningService;
use OCA\Buildiq\Service\RuleStorage;
use OCA\Buildiq\Service\StoredDecisionTables;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * RulesController: anonymous callers of schema() and saveDecisionTable(),
 * and a stored rule set without a slug.
 */
#[CoversClass(RulesController::class)]
#[UsesClass(CallerContext::class)]
#[UsesClass(RuleStorage::class)]
#[UsesClass(RuleSetColumns::class)]
final class RulesControllerSchemaCoverageTest extends TestCase {

	/**
	 * An anonymous caller gets 401 from schema() and nothing is read.
	 *
	 * @return void
	 */
	public function testSchemaRefusesAnonymousCaller(): void {
		$reader = $this->createMock(RuleObjectReader::class);
		$reader->expects($this->never())->method('findScoped');

		$response = $this->controller(null, $reader, $this->createMock(StoredDecisionTables::class))->schema('loan');

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		self::assertSame(['error' => 'unauthenticated'], $response->getData());
	}

	/**
	 * An anonymous caller gets 401 from saveDecisionTable() and nothing is read.
	 *
	 * @return void
	 */
	public function testSaveDecisionTableRefusesAnonymousCaller(): void {
		$reader = $this->createMock(RuleObjectReader::class);
		$reader->expects($this->never())->method('findScoped');

		$response = $this->controller(null, $reader, $this->createMock(StoredDecisionTables::class))->saveDecisionTable('loan');

		self::assertSame(Http::STATUS_UNAUTHORIZED, $response->getStatus());
		self::assertSame(['error' => 'unauthenticated'], $response->getData());
	}

	/**
	 * A stored rule set without a slug is answered, and its tables read, under the requested slug.
	 *
	 * @return void
	 */
	public function testSchemaFillsMissingSlugFromRequest(): void {
		$reader = $this->createMock(RuleObjectReader::class);
		$reader->method('findScoped')
			->with(RuleEngineServiceInterface::RULE_SET_SCHEMA, ['slug' => 'loan'], 1)
			->willReturn([['slug' => '', 'name' => 'Loan', 'version' => '2', 'status' => 'active', 'ruleType' => 'dmn']]);
		$tables = $this->createMock(StoredDecisionTables::class);
		$tables->expects($this->once())->method('forRuleSet')
			->with($this->callback(static fn (array $ruleSet): bool => $ruleSet['slug'] === 'loan'))
			->willReturn([]);

		$response = $this->controller($this->createMock(IUser::class), $reader, $tables)->schema('loan');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		$data = $response->getData();
		self::assertSame('loan', $data['slug']);
		self::assertSame('Loan', $data['name']);
		self::assertSame('dmn', $data['ruleType']);
	}

	/**
	 * Build the controller.
	 *
	 * @param IUser|null           $user   The session user.
	 * @param RuleObjectReader     $reader The rule object reader.
	 * @param StoredDecisionTables $tables The stored tables.
	 *
	 * @return RulesController
	 */
	private function controller(?IUser $user, RuleObjectReader $reader, StoredDecisionTables $tables): RulesController {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		return new RulesController(
			request: $this->createMock(IRequest::class),
			logger: $this->createMock(LoggerInterface::class),
			ruleEngine: $this->createMock(RuleEngineServiceInterface::class),
			storage: new RuleStorage(
				reader: $reader,
				tables: $tables,
				versioningService: $this->createMock(RuleSetVersioningService::class)
			),
			caller: new CallerContext(
				userSession: $session,
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->createMock(PermissionResolver::class)
			)
		);
	}
}
