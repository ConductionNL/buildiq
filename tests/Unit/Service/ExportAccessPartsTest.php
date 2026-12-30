<?php

/**
 * Tests for the classes split out of ExportsController: ApplicationRoleMembership,
 * ExportArchiveDownload and ExportAccess::callerUid().
 *
 * @category Tests
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Kernel\Contracts\ExportArchiveStoreInterface;
use OCA\Buildiq\Service\ApplicationRoleMembership;
use OCA\Buildiq\Service\ExportAccess;
use OCA\Buildiq\Service\ExportArchiveDownload;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * The role check, the archive download and the caller id of the export routes.
 *
 * @covers \OCA\Buildiq\Service\ApplicationRoleMembership
 * @covers \OCA\Buildiq\Service\ExportArchiveDownload
 * @covers \OCA\Buildiq\Service\ExportAccess
 */
final class ExportAccessPartsTest extends TestCase {

	/**
	 * A user is a role holder as `user:<uid>`, through `group:<gid>` or a bare group id, in any bucket.
	 *
	 * @return void
	 */
	public function testARoleIsHeldByNameOrThroughAGroup(): void {
		$groups = $this->createMock(IGroupManager::class);
		$groups->method('isInGroup')->willReturnCallback(static fn (string $uid, string $gid): bool => $uid === 'bob' && $gid === 'editors-team');
		$roles = new ApplicationRoleMembership(groupManager: $groups);

		$this->assertTrue($roles->holdsAnyRole(app: ['permissions' => ['owners' => ['user:alice']]], uid: 'alice'));
		$this->assertTrue($roles->holdsAnyRole(app: ['permissions' => ['editors' => ['group:editors-team']]], uid: 'bob'));
		$this->assertTrue($roles->holdsAnyRole(app: ['permissions' => ['viewers' => ['editors-team']]], uid: 'bob'));
		$this->assertFalse($roles->holdsAnyRole(app: ['permissions' => ['owners' => ['user:alice']]], uid: 'bob'));
		$this->assertFalse($roles->holdsAnyRole(app: ['permissions' => 'all'], uid: 'alice'));
		$this->assertFalse($roles->holdsAnyRole(app: ['permissions' => ['owners' => ['group:', '', 7]]], uid: 'bob'));
	}//end testARoleIsHeldByNameOrThroughAGroup()

	/**
	 * The caller id is the signed-in user's, or null without one.
	 *
	 * @return void
	 */
	public function testTheCallerIdComesFromTheSession(): void {
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->assertSame('alice', $this->access(user: $user)->callerUid());
		$this->assertNull($this->access(user: null)->callerUid());
	}//end testTheCallerIdComesFromTheSession()

	/**
	 * The download serves the staging copy first, then the copy kept in app data.
	 *
	 * @return void
	 */
	public function testTheDownloadServesTheStagingCopyThenAppData(): void {
		$staging = tempnam(sys_get_temp_dir(), 'bq-export-');
		file_put_contents($staging, 'PK staging');

		$archives = $this->createMock(ExportArchiveStoreInterface::class);
		$archives->method('read')->willReturn('PK app data');
		$download = new ExportArchiveDownload(access: $this->access(user: null), archives: $archives);

		$fromStaging = $download->respond(resolved: ['path' => $staging, 'expired' => false], uuid: 'job-1');
		$this->assertInstanceOf(DataDownloadResponse::class, $fromStaging);
		$this->assertSame('PK staging', $fromStaging->render());

		$fromAppData = $download->respond(resolved: null, uuid: 'job-1');
		$this->assertSame('PK app data', $fromAppData->render());

		unlink($staging);
	}//end testTheDownloadServesTheStagingCopyThenAppData()

	/**
	 * Without either copy the answer is 500 for an unreadable staging file, else 404 for an unknown job.
	 *
	 * @return void
	 */
	public function testAMissingArchiveAnswersWhyItIsMissing(): void {
		$download = new ExportArchiveDownload(access: $this->access(user: null));

		$unreadable = $download->respond(resolved: ['path' => '/nonexistent/bq-export.zip', 'expired' => false], uuid: 'job-1');
		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $unreadable->getStatus());

		$unknown = $download->respond(resolved: null, uuid: 'job-1');
		$this->assertSame(Http::STATUS_NOT_FOUND, $unknown->getStatus());
	}//end testAMissingArchiveAnswersWhyItIsMissing()

	/**
	 * An ExportAccess whose session holds the given user and whose container has no OpenRegister.
	 *
	 * @param IUser|null $user The signed-in user.
	 *
	 * @return ExportAccess
	 */
	private function access(?IUser $user): ExportAccess {
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($user);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willThrowException(new \RuntimeException('no OpenRegister'));

		return new ExportAccess(
			userSession: $session,
			container: $container,
			logger: new NullLogger(),
			groupManager: $this->createMock(IGroupManager::class)
		);
	}//end access()
}//end class
