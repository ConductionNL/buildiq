<?php

/**
 * Buildiq ExportsController unit tests
 *
 * Covers the HTTP surface — submit() validation, RBAC fallback,
 * 202 queue semantics, GitHub-field validation, and download() expiry +
 * authorization. These tests sit on top of a mocked ExportJobService so
 * the controller is exercised in isolation.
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
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Controller;

use OCA\Buildiq\Controller\ExportsController;
use OCA\Buildiq\Service\ExportJobService;
use OCA\Buildiq\Tests\Support\FunctionShadow;
use OCA\Buildiq\Tests\Unit\Support\FakeSlugResolver;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;

/**
 * Tests for {@see ExportsController} — HTTP surface + RBAC + lifecycle.
 */
final class ExportsControllerTest extends TestCase {

	use BuildsExportsController;

	/**
	 * The bundle writer serverRequirements() answers from, a default one when null.
	 *
	 * @var \OCA\Buildiq\Service\ServerBundleWriter|null
	 */
	private ?\OCA\Buildiq\Service\ServerBundleWriter $bundleWriter = null;

	/**
	 * IRequest mock — getParams() is the only relevant method.
	 *
	 * @var IRequest&MockObject
	 */
	private IRequest&MockObject $request;

	/**
	 * ExportJobService mock — queue() / resolveDownload() are stubbed.
	 *
	 * @var ExportJobService&MockObject
	 */
	private ExportJobService&MockObject $exportJobService;

	/**
	 * Session mock — drives the RBAC user lookup.
	 *
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $userSession;

	/**
	 * Container mock — drives the fallback authorization path.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * GroupManager mock — drives the admin-bypass and group-membership checks.
	 *
	 * @var IGroupManager&MockObject
	 */
	private IGroupManager&MockObject $groupManager;

	/**
	 * Build the dependency mocks shared across every test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->request = $this->createMock(IRequest::class);
		$this->exportJobService = $this->createMock(ExportJobService::class);
		$this->userSession = $this->createMock(IUserSession::class);
		$this->container = $this->createMock(ContainerInterface::class);
		$this->groupManager = $this->createMock(IGroupManager::class);
		// Non-admin by default.
		$this->groupManager->method('isInGroup')->willReturn(false);
	}//end setUp()

	/**
	 * Build a controller with the shared mocks, optionally adjusting the
	 * authenticated user for the test.
	 *
	 * @param bool $authenticated Whether session returns a user.
	 *
	 * @return ExportsController
	 */
	private function buildController(bool $authenticated = true): ExportsController {
		if ($authenticated === true) {
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn('alice');
			$this->userSession->method('getUser')->willReturn($user);
		} else {
			$this->userSession->method('getUser')->willReturn(null);
		}

		return $this->exportsController($this->request, $this->exportJobService, $this->userSession, $this->container, $this->groupManager, writer: $this->bundleWriter);
	}//end buildController()

	/**
	 * Stub the container so the RBAC authorization path returns "authorised"
	 * — ObjectService::searchObjectsBySlug returns the app with alice as owner,
	 * and ::find returns the export job owned by alice (issue #158).
	 *
	 * @return void
	 */
	private function stubAuthorisedFallback(): void {
		$objectService = new class() {
			/**
			 * @param string $register Register slug.
			 * @param string $schema Schema slug.
			 * @param array<string,mixed> $query Search parameters.
			 *
			 * @return array<int, array<string, mixed>>
			 */
			public function searchObjectsBySlug(string $register, string $schema, array $query): array {
				// OpenRegister returns ObjectEntity OBJECTS here, not arrays, and keys the
				// id as `id` (not `uuid`). This stub used to return a plain array keyed by
				// `uuid`, which is why the controller's `is_array($app)` guard looked
				// correct in tests while never once being true in production.
				return [
					new class($query['slug'] ?? 'hello-world') implements \JsonSerializable {

						public function __construct(
							private string $slug,
						) {
						}//end __construct()

						/**
						 * @return array<string,mixed>
						 */
						public function jsonSerialize(): array {
							return [
								'id' => 'app-uuid-1',
								'slug' => $this->slug,
								'permissions' => [
									'owners' => ['user:alice'],
									'editors' => [],
									'viewers' => [],
								],
								'@self' => ['id' => 'app-uuid-1'],
							];
						}//end jsonSerialize()
					},
				];
			}//end searchObjectsBySlug()

			/**
			 * @param string $id UUID to look up.
			 *
			 * @return array<string, mixed>
			 */
			public function find(string $id): array {
				// The record persists `requestedBy` (not the never-written
				// `submittedBy`); download authz must key on it (L8).
				return ['uuid' => $id, 'requestedBy' => 'alice'];
			}//end find()
		};

		$this->container->method('has')->willReturnCallback(
			static function (string $class): bool {
				return $class === 'OCA\\OpenRegister\\Service\\ObjectService';
			}
		);
		// The controller now asks the container for TWO things: the object
		// service, and the register-slug resolver it uses to name this app's own
		// register. Returning the object service for every `get()` made the
		// resolver call throw, the authorization try/catch swallow it, and every
		// authorised case 403. An instance carrying `buildiq` is the migrated one.
		$this->container->method('get')->willReturnCallback(
			static function (string $class) use ($objectService): object {
				if ($class === RegisterSlugResolverInterface::class) {
					return new FakeSlugResolver(present: ['buildiq']);
				}

				return $objectService;
			}
		);
	}//end stubAuthorisedFallback()

	/**
	 * Test 1: submit() with an invalid `target` returns 422
	 * (UNPROCESSABLE_ENTITY) — the body-validation guard short-circuits
	 * before the ExportJob is queued.
	 *
	 * @return void
	 */
	public function testSubmitReturns422ForInvalidTarget(): void {
		$this->stubAuthorisedFallback();
		$this->request->method('getParams')->willReturn(
			[
				'target' => 'ftp',
				'applicationVersion' => '1.0.0',
			]
		);

		$this->exportJobService->expects(self::never())->method('queue');

		$response = $this->buildController()->submit('hello-world');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}//end testSubmitReturns422ForInvalidTarget()

	/**
	 * submit() rejects a non-semver `applicationVersion` with 422, NOT 500.
	 *
	 * `exportJob.applicationVersion` is declared in openbuild_register.json as
	 * `pattern: ^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$` and ExportDialog.vue sends a
	 * semver. The controller previously checked only that the field was
	 * non-empty, so any other string passed validation and failed three layers
	 * down, where OpenRegister refused the record and ExportJobService::queue()
	 * rethrew as a RuntimeException — reaching the caller as a bare HTTP 500:
	 *
	 *   Buildiq export submit failed: Could not record the export job:
	 *   Property 'applicationVersion' should match pattern ... but 'production'
	 *   does not.
	 *
	 * 'production' is the value used here deliberately: it is a version SLUG,
	 * the exact mistake the Newman collection was making, and the one a client
	 * is most likely to repeat.
	 *
	 * `queue` is asserted NEVER to be called — a 422 that still queued the job
	 * would be a worse defect than the 500 it replaced.
	 *
	 * @return void
	 */
	public function testSubmitReturns422ForNonSemverApplicationVersion(): void {
		$this->stubAuthorisedFallback();
		$this->request->method('getParams')->willReturn(
			[
				'target' => 'zip',
				'applicationVersion' => 'production',
			]
		);

		$this->exportJobService->expects(self::never())->method('queue');

		$response = $this->buildController()->submit('hello-world');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());

		// The message must name the offending FIELD. A 422 that says only
		// "invalid request" leaves the caller exactly as stuck as the 500 did.
		$data = $response->getData();
		self::assertIsArray($data);
		self::assertArrayHasKey('error', $data);
		self::assertStringContainsString('applicationVersion', (string)$data['error']);
	}//end testSubmitReturns422ForNonSemverApplicationVersion()

	/**
	 * A well-formed semver with a pre-release/build suffix is ACCEPTED.
	 *
	 * The negative test above is only meaningful next to this one: a guard that
	 * rejected everything would satisfy it while breaking every real export.
	 * `1.2.3-rc.1` exercises the optional `(?:[-+][\w.-]+)?` group rather than
	 * the bare `x.y.z` the happy-path test already covers.
	 *
	 * @return void
	 */
	public function testSubmitAcceptsSemverWithPreReleaseSuffix(): void {
		$this->stubAuthorisedFallback();
		$this->request->method('getParams')->willReturn(
			[
				'target' => 'zip',
				'applicationVersion' => '1.2.3-rc.1',
			]
		);

		$this->exportJobService->method('queue')->willReturn('11111111-1111-4111-8111-111111111111');

		$response = $this->buildController()->submit('hello-world');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertNotSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());
	}//end testSubmitAcceptsSemverWithPreReleaseSuffix()

	/**
	 * Test 2: submit() requires per-object Application access — when the
	 * RBAC fallback denies (user not authenticated → IUserSession::getUser
	 * returns null), the controller returns 403 Forbidden and the
	 * ExportJob is NOT queued.
	 *
	 * This pins the ADR-005 Rule 3 IDOR guard.
	 *
	 * @return void
	 */
	public function testSubmitReturns403WhenRbacDenies(): void {
		$this->container->method('has')->willReturn(false);
		$this->request->method('getParams')->willReturn(
			[
				'target' => 'zip',
				'applicationVersion' => '1.0.0',
			]
		);

		$this->exportJobService->expects(self::never())->method('queue');

		// Unauthenticated → user null → RBAC denies.
		$response = $this->buildController(authenticated: false)->submit('hello-world');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testSubmitReturns403WhenRbacDenies()

	/**
	 * Test 3: submit() happy path — queues the ExportJob via
	 * ExportJobService::queue() and returns 202 Accepted with the UUID.
	 *
	 * @return void
	 */
	public function testSubmitQueuesJobAndReturns202(): void {
		$this->stubAuthorisedFallback();
		$this->request->method('getParams')->willReturn(
			[
				'target' => 'zip',
				'applicationVersion' => '1.0.0',
			]
		);

		$this->exportJobService
			->expects(self::once())
			->method('queue')
			->willReturn('new-job-uuid-123');

		$response = $this->buildController()->submit('hello-world');
		self::assertSame(Http::STATUS_ACCEPTED, $response->getStatus());
		$data = $response->getData();
		self::assertSame('new-job-uuid-123', $data['uuid']);
	}//end testSubmitQueuesJobAndReturns202()

	/**
	 * Test 4: submit() with target=github validates that both
	 * `githubOrg` and `githubRepo` are present — otherwise 422.
	 *
	 * @return void
	 */
	public function testSubmitValidatesGithubOrgAndRepo(): void {
		$this->stubAuthorisedFallback();
		$this->request->method('getParams')->willReturn(
			[
				'target' => 'github',
				'applicationVersion' => '1.0.0',
				// Missing githubOrg + githubRepo.
			]
		);

		$this->exportJobService->expects(self::never())->method('queue');

		$response = $this->buildController()->submit('hello-world');
		self::assertSame(Http::STATUS_UNPROCESSABLE_ENTITY, $response->getStatus());

		$data = $response->getData();
		self::assertStringContainsString('github', strtolower((string)($data['error'] ?? '')));
	}//end testSubmitValidatesGithubOrgAndRepo()

	/**
	 * Test 5: download() returns 410 Gone when the ExportJob has expired.
	 * The controller honours the `expired` flag from
	 * ExportJobService::resolveDownload().
	 *
	 * @return void
	 */
	public function testDownloadReturns410ForExpiredJob(): void {
		$this->stubAuthorisedFallback();

		$this->exportJobService
			->method('resolveDownload')
			->willReturn(['path' => '/tmp/some.zip', 'expired' => true]);

		$response = $this->buildController()->download('expired-uuid');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_GONE, $response->getStatus());
	}//end testDownloadReturns410ForExpiredJob()

	/**
	 * Test 6: download() returns 404 for unauthorized callers — masked as
	 * "Unknown export job" to avoid revealing the UUID space (defence in
	 * depth on the IDOR vector documented in the controller).
	 *
	 * @return void
	 */
	public function testDownloadReturns404ForUnauthorizedCaller(): void {
		// Container has NO ObjectService → the authz fallback returns false.
		$this->container->method('has')->willReturn(false);

		$this->exportJobService->expects(self::never())->method('resolveDownload');

		$response = $this->buildController()->download('some-uuid');
		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testDownloadReturns404ForUnauthorizedCaller()

	/**
	 * Test 7: download() returns the ZIP for the owner — content-type
	 * `application/zip` and a DataDownloadResponse with the file body.
	 *
	 * @return void
	 */
	public function testDownloadReturnsZipForOwner(): void {
		$this->stubAuthorisedFallback();

		$tmpZip = sys_get_temp_dir() . '/buildiq-controller-test-' . uniqid() . '.zip';
		file_put_contents($tmpZip, 'PK fake zip bytes');

		try {
			$this->exportJobService
				->method('resolveDownload')
				->willReturn(['path' => $tmpZip, 'expired' => false]);

			$response = $this->buildController()->download('owned-uuid');
			self::assertInstanceOf(DataDownloadResponse::class, $response);
			self::assertSame(Http::STATUS_OK, $response->getStatus());
		} finally {
			@unlink($tmpZip);
		}
	}//end testDownloadReturnsZipForOwner()

	/**
	 * REQ-PLAT-010: when this server's staging copy is gone, the download reads
	 * the archive kept in app data, so a request on another web server still
	 * gets the file; with neither copy it stays a 404.
	 *
	 * @return void
	 */
	public function testDownloadReadsFromAppDataWhenTheLocalStagingIsGone(): void {
		$this->stubAuthorisedFallback();
		$this->exportJobService->method('resolveDownload')->willReturn(null);

		$archives = $this->createMock(\OCA\Buildiq\Service\ExportArchiveStore::class);
		$archives->method('read')->willReturnMap([['owned-uuid', 'PK from app data']]);

		$controller = $this->exportsController($this->request, $this->exportJobService, $this->userSession, $this->container, $this->groupManager, $archives);
		$user = $this->createMock(IUser::class);
		$user->method('getUID')->willReturn('alice');
		$this->userSession->method('getUser')->willReturn($user);

		$response = $controller->download('owned-uuid');
		self::assertInstanceOf(DataDownloadResponse::class, $response);
		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('PK from app data', $response->render());

		$archivesEmpty = $this->createMock(\OCA\Buildiq\Service\ExportArchiveStore::class);
		$archivesEmpty->method('read')->willReturn(null);
		$none = $this->exportsController($this->request, $this->exportJobService, $this->userSession, $this->container, $this->groupManager, $archivesEmpty);
		self::assertSame(Http::STATUS_NOT_FOUND, $none->download('owned-uuid')->getStatus());
	}//end testDownloadReadsFromAppDataWhenTheLocalStagingIsGone()

	/**
	 * L8 / #11-#4: when a job persisted `requestedBy` as an empty string (queued
	 * without a resolvable requester), authorization MUST fall back to the OR
	 * `@self.owner`. A plain `??` treats '' as present and never reaches the
	 * fallback, so the legitimate owner would be denied — this test locks in the
	 * empty-string-aware coalesce.
	 *
	 * @return void
	 */
	public function testDownloadFallsBackToOwnerWhenRequestedByEmpty(): void {
		// ObjectService::find returns a record whose requestedBy is '' but whose
		// @self.owner is the caller (alice) — the owner fallback must authorise.
		$objectService = new class() {
			/**
			 * @param string $register Register slug.
			 * @param string $schema Schema slug.
			 * @param array<string,mixed> $query Search parameters.
			 *
			 * @return array<int, object>
			 */
			public function searchObjectsBySlug(string $register, string $schema, array $query): array {
				return [
					new class implements \JsonSerializable {
						/**
						 * @return array<string,mixed>
						 */
						public function jsonSerialize(): array {
							return [
								'id' => 'app-uuid-1',
								'slug' => 'hello-world',
								'permissions' => ['owners' => ['user:alice'], 'editors' => [], 'viewers' => []],
								'@self' => ['id' => 'app-uuid-1'],
							];
						}//end jsonSerialize()
					},
				];
			}//end searchObjectsBySlug()

			/**
			 * @param string $id UUID to look up.
			 *
			 * @return array<string, mixed>
			 */
			public function find(string $id): array {
				// requestedBy persisted empty (null requester → (string) null === '');
				// owner is alice on the @self envelope.
				return ['uuid' => $id, 'requestedBy' => '', '@self' => ['owner' => 'alice']];
			}//end find()
		};

		$this->container->method('has')->willReturnCallback(
			static function (string $class): bool {
				return $class === 'OCA\\OpenRegister\\Service\\ObjectService';
			}
		);
		// The controller now asks the container for TWO things: the object
		// service, and the register-slug resolver it uses to name this app's own
		// register. Returning the object service for every `get()` made the
		// resolver call throw, the authorization try/catch swallow it, and every
		// authorised case 403. An instance carrying `buildiq` is the migrated one.
		$this->container->method('get')->willReturnCallback(
			static function (string $class) use ($objectService): object {
				if ($class === RegisterSlugResolverInterface::class) {
					return new FakeSlugResolver(present: ['buildiq']);
				}

				return $objectService;
			}
		);

		$tmpZip = sys_get_temp_dir() . '/buildiq-controller-test-' . uniqid() . '.zip';
		file_put_contents($tmpZip, 'PK fake zip bytes');

		try {
			$this->exportJobService
				->method('resolveDownload')
				->willReturn(['path' => $tmpZip, 'expired' => false]);

			$response = $this->buildController()->download('owned-uuid');
			self::assertInstanceOf(DataDownloadResponse::class, $response);
			self::assertSame(Http::STATUS_OK, $response->getStatus());
		} finally {
			@unlink($tmpZip);
		}
	}//end testDownloadFallsBackToOwnerWhenRequestedByEmpty()

	/**
	 * Test 8: download() preserves the original filename via
	 * Content-Disposition (DataDownloadResponse derives it from the
	 * second constructor arg; we assert the basename of the resolved
	 * path appears in the headers).
	 *
	 * @return void
	 */
	public function testDownloadPreservesContentDispositionFilename(): void {
		$this->stubAuthorisedFallback();

		$tmpZip = sys_get_temp_dir() . '/buildiq-filename-test.zip';
		file_put_contents($tmpZip, 'PK');

		try {
			$this->exportJobService
				->method('resolveDownload')
				->willReturn(['path' => $tmpZip, 'expired' => false]);

			$response = $this->buildController()->download('owned-uuid');
			self::assertInstanceOf(DataDownloadResponse::class, $response);

			// Read $headers directly via Reflection — getHeaders() requires
			// the full OC::$server stack which isn't booted in unit tests.
			$headersProp = new \ReflectionProperty(\OCP\AppFramework\Http\Response::class, 'headers');
			$headersProp->setAccessible(true);
			$headers = $headersProp->getValue($response);
			$disposition = $headers['Content-Disposition'] ?? '';
			self::assertStringContainsString(
				'buildiq-filename-test.zip',
				(string)$disposition,
				'Content-Disposition must include the original filename'
			);
		} finally {
			@unlink($tmpZip);
		}//end try
	}//end testDownloadPreservesContentDispositionFilename()

	/**
	 * Test 9: regression pin for the CSRF hardening fix — `submit()` is a
	 * state-changing POST and must NOT carry `#[NoCSRFRequired]`, while
	 * `download()` is a GET-only navigation download and legitimately
	 * keeps it. Both must still declare `#[NoAdminRequired]` (per-object
	 * RBAC guard lives in the method body, not the framework attribute).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/openbuild-export-csrf-hardening/tasks.md#task-2.1
	 * @spec openspec/specs/openbuild-exporter/spec.md#scenario-spa-submission-with-the-request-token-succeeds-unchanged
	 * @spec openspec/specs/openbuild-exporter/spec.md#scenario-download-stays-reachable-by-navigation
	 */
	public function testSubmitDoesNotCarryNoCsrfRequiredWhileDownloadDoes(): void {
		$reflection = new \ReflectionClass(ExportsController::class);
		$attributeNameMapper = static fn (\ReflectionAttribute $attribute): string => $attribute->getName();

		$submitAttributeNames = array_map(callback: $attributeNameMapper, array: $reflection->getMethod('submit')->getAttributes());

		self::assertNotContains(
			needle: \OCP\AppFramework\Http\Attribute\NoCSRFRequired::class,
			haystack: $submitAttributeNames,
			message: 'submit() is a state-changing POST and must be CSRF-protected.'
		);
		self::assertContains(
			needle: \OCP\AppFramework\Http\Attribute\NoAdminRequired::class,
			haystack: $submitAttributeNames,
			message: 'submit() must remain reachable by non-admin users (guarded by isAuthorisedForApplication).'
		);

		$downloadAttributeNames = array_map(callback: $attributeNameMapper, array: $reflection->getMethod('download')->getAttributes());

		self::assertContains(
			needle: \OCP\AppFramework\Http\Attribute\NoCSRFRequired::class,
			haystack: $downloadAttributeNames,
			message: 'download() is a GET-only navigation download and intentionally skips the CSRF check.'
		);
		self::assertContains(
			needle: \OCP\AppFramework\Http\Attribute\NoAdminRequired::class,
			haystack: $downloadAttributeNames,
			message: 'download() must remain reachable by non-admin users (guarded by isAuthorisedForJob).'
		);
	}//end testSubmitDoesNotCarryNoCsrfRequiredWhileDownloadDoes()

	/**
	 * run() starts the owner's queued export right away.
	 *
	 * @return void
	 */
	public function testRunStartsTheQueuedExportForItsOwner(): void {
		$this->stubAuthorisedFallback();
		$this->exportJobService->expects(self::once())->method('runNow')->with('owned-uuid')->willReturn(true);

		$response = $this->buildController()->run('owned-uuid');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame(['started' => true], $response->getData());
	}//end testRunStartsTheQueuedExportForItsOwner()

	/**
	 * run() answers 409 when cron already took the job.
	 *
	 * @return void
	 */
	public function testRunReportsAJobThatWasAlreadyPickedUp(): void {
		$this->stubAuthorisedFallback();
		$this->exportJobService->method('runNow')->willReturn(false);

		$response = $this->buildController()->run('owned-uuid');

		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
	}//end testRunReportsAJobThatWasAlreadyPickedUp()

	/**
	 * run() never starts somebody else's job, and hides that it exists.
	 *
	 * @return void
	 */
	public function testRunRefusesAForeignJob(): void {
		$this->container->method('has')->willReturn(false);
		$this->exportJobService->expects(self::never())->method('runNow');

		$response = $this->buildController()->run('foreign-uuid');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testRunRefusesAForeignJob()

	/**
	 * REQ-BQSD-001: the export dialog reads the server's needs from the writer
	 * that fills in the bundle.
	 *
	 * @return void
	 */
	public function testServerRequirementsAnswerFromTheBundleWriter(): void {
		$appManager = $this->createMock(\OCP\App\IAppManager::class);
		$appManager->method('getAppVersion')->willReturn('1.14.2');
		$this->bundleWriter = new \OCA\Buildiq\Service\ServerBundleWriter($appManager);

		$response = $this->buildController()->serverRequirements();

		self::assertSame(Http::STATUS_OK, $response->getStatus());
		self::assertSame('1.14.2', $response->getData()['openregister']);
		self::assertArrayHasKey('nextcloud', $response->getData());
	}//end testServerRequirementsAnswerFromTheBundleWriter()

	/**
	 * REQ-BQSD-001: the own-server target is accepted.
	 *
	 * @return void
	 */
	public function testSubmitAcceptsTheServerTarget(): void {
		$controller = $this->buildController();
		$method = new \ReflectionMethod($controller, 'validateSubmitBody');

		self::assertNull($method->invoke($controller, ['target' => 'server', 'applicationVersion' => '1.0.0']));
		self::assertNotNull($method->invoke($controller, ['target' => 'ftp', 'applicationVersion' => '1.0.0']));
	}//end testSubmitAcceptsTheServerTarget()
	/**
	 * Make OpenRegister answer `find()` with this ExportJob record (null: no such job).
	 *
	 * @param array<string,mixed>|null $job   The record, or null.
	 * @param bool                      $admin Whether the caller is an NC admin.
	 *
	 * @return void
	 */
	private function stubJobRecord(?array $job, bool $admin): void {
		$objectService = new class($job) {

			/**
			 * @param array<string,mixed>|null $job The record.
			 */
			public function __construct(
				private ?array $job,
			) {
			}//end __construct()

			/**
			 * @param string $id UUID to look up.
			 *
			 * @return array<string,mixed>|null
			 */
			public function find(string $id): ?array {
				return $this->job;
			}//end find()
		};

		$this->container->method('get')->willReturn($objectService);
		$this->groupManager = $this->createMock(IGroupManager::class);
		$this->groupManager->method('isInGroup')->willReturn($admin);
	}//end stubJobRecord()

	/**
	 * run() by an admin for a job that does not exist is a 404, not a 409.
	 *
	 * @return void
	 */
	public function testRunByAnAdminForAnUnknownJobIsNotFound(): void {
		$this->stubJobRecord(job: null, admin: true);
		$this->exportJobService->expects(self::never())->method('runNow');

		$response = $this->buildController()->run('unknown-uuid');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
		self::assertSame(['error' => 'Unknown export job.'], $response->getData());
	}//end testRunByAnAdminForAnUnknownJobIsNotFound()

	/**
	 * An admin runs any user's existing job.
	 *
	 * @return void
	 */
	public function testRunByAnAdminStartsSomebodyElsesJob(): void {
		$this->stubJobRecord(job: ['uuid' => 'bobs-uuid', 'requestedBy' => 'bob', 'status' => 'queued'], admin: true);
		$this->exportJobService->expects(self::once())->method('runNow')->willReturn(true);

		$response = $this->buildController()->run('bobs-uuid');

		self::assertSame(Http::STATUS_OK, $response->getStatus());
	}//end testRunByAnAdminStartsSomebodyElsesJob()

	/**
	 * After the job record is deleted, its archive is no longer handed out, not even to an admin.
	 *
	 * @return void
	 */
	public function testDownloadOfADeletedJobIsNotFoundForAnAdmin(): void {
		$this->stubJobRecord(job: null, admin: true);
		$this->exportJobService->expects(self::never())->method('resolveDownload');

		$response = $this->buildController()->download('deleted-uuid');

		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testDownloadOfADeletedJobIsNotFoundForAnAdmin()

	/**
	 * A queued job that has no archive yet answers 409 'not ready', not 404 'unknown'.
	 *
	 * @return void
	 */
	public function testDownloadOfAQueuedJobSaysItIsNotReady(): void {
		$this->stubJobRecord(job: ['uuid' => 'q-uuid', 'requestedBy' => 'alice', 'status' => 'queued'], admin: false);
		$this->exportJobService->method('resolveDownload')->willReturn(null);

		$response = $this->buildController()->download('q-uuid');

		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		self::assertSame(['error' => 'Export is not ready yet.', 'status' => 'queued'], $response->getData());
	}//end testDownloadOfAQueuedJobSaysItIsNotReady()

	/**
	 * A running job that has no archive yet answers 409 'not ready' too.
	 *
	 * @return void
	 */
	public function testDownloadOfARunningJobSaysItIsNotReady(): void {
		$this->stubJobRecord(job: ['uuid' => 'r-uuid', 'requestedBy' => 'alice', 'status' => 'running'], admin: false);
		$this->exportJobService->method('resolveDownload')->willReturn(null);

		$response = $this->buildController()->download('r-uuid');

		self::assertInstanceOf(JSONResponse::class, $response);
		self::assertSame(Http::STATUS_CONFLICT, $response->getStatus());
		self::assertSame(['error' => 'Export is not ready yet.', 'status' => 'running'], $response->getData());
	}//end testDownloadOfARunningJobSaysItIsNotReady()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	/**
	 * Make one OpenRegister class or interface read as absent, everything else as it is.
	 *
	 * @param string $function class_exists or interface_exists.
	 * @param string $name     The class or interface that is absent.
	 *
	 * @return void
	 */
	private static function absent(string $function, string $name): void {
		FunctionShadow::override(
			$function,
			static fn (array $args, callable $real): bool => ltrim((string)$args[0], '\\') === $name ? false : $real(...$args)
		);
	}//end absent()

	/**
	 * Without OpenRegister's object service the job cannot be found, so even its owner gets a 404 and nothing runs.
	 *
	 * @return void
	 */
	public function testRunWithoutTheObjectServiceIsNotFound(): void {
		$this->stubAuthorisedFallback();
		self::absent('class_exists', 'OCA\\OpenRegister\\Service\\ObjectService');
		$this->exportJobService->expects(self::never())->method('runNow');

		$response = $this->buildController()->run('owned-uuid');

		self::assertSame(Http::STATUS_NOT_FOUND, $response->getStatus());
	}//end testRunWithoutTheObjectServiceIsNotFound()

	/**
	 * Without OpenRegister's object service the application cannot be read by slug, so the export is refused.
	 *
	 * @return void
	 */
	public function testSubmitWithoutTheObjectServiceIsForbidden(): void {
		$this->stubAuthorisedFallback();
		self::absent('class_exists', 'OCA\\OpenRegister\\Service\\ObjectService');
		$this->request->method('getParams')->willReturn(['target' => 'zip', 'applicationVersion' => '1.0.0']);
		$this->exportJobService->expects(self::never())->method('queue');

		$response = $this->buildController()->submit('hello-world');

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testSubmitWithoutTheObjectServiceIsForbidden()

	/**
	 * Without the register-slug resolver this app's register cannot be named, so the export fails closed.
	 *
	 * @return void
	 */
	public function testSubmitWithoutTheRegisterSlugResolverIsForbidden(): void {
		$this->stubAuthorisedFallback();
		self::absent('interface_exists', RegisterSlugResolverInterface::class);
		$this->request->method('getParams')->willReturn(['target' => 'zip', 'applicationVersion' => '1.0.0']);
		$this->exportJobService->expects(self::never())->method('queue');

		$response = $this->buildController()->submit('hello-world');

		self::assertSame(Http::STATUS_FORBIDDEN, $response->getStatus());
	}//end testSubmitWithoutTheRegisterSlugResolverIsForbidden()
}//end class
