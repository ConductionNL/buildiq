<?php

/**
 * Buildiq ExportsController service-shape and lookup-failure coverage tests.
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ExportsController;
use OCA\Buildiq\Service\ExportJobService;
use OCA\Buildiq\Tests\Unit\Support\FakeSlugResolver;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCP\AppFramework\Http;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The export authorization fails closed when a group lookup throws.
 */
final class ExportsControllerServiceShapeCoverageTest extends TestCase {

	use BuildsExportsController;

	/**
	 * Export job service double.
	 *
	 * @var ExportJobService&MockObject
	 */
	private ExportJobService&MockObject $jobs;

	/**
	 * Build the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->jobs = $this->createMock(ExportJobService::class);
	}//end setUp()

	/**
	 * The controller for alice over the given object service and group manager.
	 *
	 * @param object        $objectService What the container hands out as ObjectService.
	 * @param IGroupManager $groups        The group manager.
	 *
	 * @return ExportsController
	 */
	private function controller(object $objectService, IGroupManager $groups): ExportsController {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): object => $id === RegisterSlugResolverInterface::class
				? new FakeSlugResolver(present: ['buildiq'])
				: $objectService
		);

		$request = $this->createMock(IRequest::class);
		$request->method('getParams')->willReturn(['target' => 'zip', 'applicationVersion' => '1.0.0']);

		return $this->exportsController($request, $this->jobs, $session, $container, $groups);
	}//end controller()



	/**
	 * A group lookup that throws during the role check refuses rather than erroring.
	 *
	 * @return void
	 */
	public function testAThrowingGroupLookupRefuses(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(
			static function (string $uid, string $gid): bool {
				if ($gid === 'admin') {
					return false;
				}

				throw new RuntimeException('LDAP down');
			}
		);
		$service = new class {
			/**
			 * One app whose only grant is a group.
			 *
			 * @param string $register Register.
			 * @param string $schema Schema.
			 * @param array<string,mixed> $query Query.
			 *
			 * @return array<int,mixed>
			 */
			public function searchObjectsBySlug(string $register, string $schema, array $query): array {
				return [['id' => 'app-uuid', 'permissions' => ['owners' => ['group:designers']]]];
			}
		};
		$this->jobs->expects(self::never())->method('queue');

		$response = $this->controller($service, $groups)->submit('hello-world');

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testAThrowingGroupLookupRefuses()

}//end class
