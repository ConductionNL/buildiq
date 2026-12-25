<?php

/**
 * Unit tests for RulePreviewController.
 *
 * The decision-table editor's preview of an unsaved table (spec
 * business-rules-engine REQ-BRE-012): refusals never reach the engine, and an
 * accepted call hands the table and payload over unchanged.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/business-rules-engine/spec.md#requirement-req-bre-012-visual-editor-feedback-overlap-and-completeness-detection
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\RulePreviewController;
use OCA\Buildiq\Kernel\Contracts\RuleEngineServiceInterface;
use OCA\Buildiq\Service\CallerContext;
use OCA\Buildiq\Service\PermissionResolver;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Tests for RulePreviewController::preview().
 */
class RulePreviewControllerTest extends TestCase {

	/**
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * @var RuleEngineServiceInterface&MockObject
	 */
	private RuleEngineServiceInterface&MockObject $ruleEngine;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * Build mocks before each test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->request = $this->createMock(IRequest::class);
		$this->ruleEngine = $this->createMock(RuleEngineServiceInterface::class);
		$this->userSession = $this->createMock(IUserSession::class);

	}//end setUp()

	/**
	 * The controller under test.
	 *
	 * @return RulePreviewController
	 */
	private function controller(): RulePreviewController {
		return new RulePreviewController(
			request: $this->request,
			logger: $this->createMock(LoggerInterface::class),
			ruleEngine: $this->ruleEngine,
			caller: new CallerContext(
				userSession: $this->userSession,
				groupManager: $this->createMock(IGroupManager::class),
				permissionResolver: $this->createMock(PermissionResolver::class)
			),
		);

	}//end controller()

	/**
	 * Sign the session in as a non-admin user.
	 *
	 * @return void
	 */
	private function authenticate(): void {
		$this->userSession->method('getUser')->willReturn($this->createMock(IUser::class));

	}//end authenticate()

	/**
	 * The unsaved table and sample payload reach the engine unchanged, and its
	 * answer is returned as is.
	 *
	 * @return void
	 */
	public function testPreviewEvaluatesTheUnsavedTable(): void {
		$this->authenticate();
		$table = ['hitPolicy' => 'first', 'rules' => [['conditions' => ['age' => '>=18'], 'values' => ['decision' => 'approve']]]];
		$this->request->method('getParams')->willReturn(['table' => $table, 'payload' => ['age' => 25]]);
		$preview = [
			'outcome' => ['outputColumns' => ['decision' => 'approve'], 'triggeredRuleId' => 'Rule 1'],
			'issues' => ['overlaps' => [], 'unreachable' => []],
		];
		$this->ruleEngine->expects($this->once())
			->method('previewTable')
			->with($table, ['age' => 25])
			->willReturn($preview);

		$response = $this->controller()->preview();
		$this->assertSame(Http::STATUS_OK, $response->getStatus());
		$this->assertSame($preview, $response->getData());

	}//end testPreviewEvaluatesTheUnsavedTable()

	/**
	 * A signed-out caller is refused before the engine is called.
	 *
	 * @return void
	 */
	public function testSignedOutIsRefused(): void {
		$this->userSession->method('getUser')->willReturn(null);
		$this->ruleEngine->expects($this->never())->method('previewTable');

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $this->controller()->preview()->getStatus());

	}//end testSignedOutIsRefused()

	/**
	 * A table without a rules list, or a payload that is not an object, is a 422.
	 *
	 * @return void
	 */
	public function testMalformedInputIsRefused(): void {
		$this->authenticate();
		$this->ruleEngine->expects($this->never())->method('previewTable');
		$this->request->method('getParams')->willReturnOnConsecutiveCalls(
			['table' => ['hitPolicy' => 'first']],
			['table' => ['rules' => []], 'payload' => 'age=25'],
		);
		$controller = $this->controller();

		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $controller->preview()->getStatus());
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $controller->preview()->getStatus());

	}//end testMalformedInputIsRefused()

	/**
	 * A table plus payload over 64 KiB is a 413, before the engine is called.
	 *
	 * @return void
	 */
	public function testOversizedBodyIsRefused(): void {
		$this->authenticate();
		$this->ruleEngine->expects($this->never())->method('previewTable');
		$this->request->method('getParams')->willReturn(
			['table' => ['rules' => [['conditions' => ['note' => str_repeat('x', 70000)]]]]]
		);

		$this->assertSame(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, $this->controller()->preview()->getStatus());

	}//end testOversizedBodyIsRefused()

	/**
	 * A preview the evaluator cannot finish answers 422 with a bare code.
	 *
	 * @return void
	 */
	public function testEvaluationFailureIs422(): void {
		$this->authenticate();
		$this->request->method('getParams')->willReturn(['table' => ['hitPolicy' => 'unique', 'rules' => []]]);
		$this->ruleEngine->method('previewTable')->willThrowException(new RuntimeException('two rules matched'));

		$response = $this->controller()->preview();
		$this->assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
		$this->assertSame(['error' => 'evaluation_failed'], $response->getData());

	}//end testEvaluationFailureIs422()
}//end class
