<?php

/**
 * Coverage tests for DocumentGenerationService's fail-closed and file-naming paths.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\DocumentGenerateClient;
use OCA\Buildiq\Service\DocumentGenerationService;
use OCA\Buildiq\Service\DocumentRecordAccess;
use OCA\Buildiq\Service\DocumentOutputWriter;
use OCA\Buildiq\Service\DocumentRun;
use OCA\Buildiq\Service\JobOwnerImpersonator;
use OCA\Buildiq\Service\RuleActionDispatcher;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\Register;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use stdClass;

/**
 * Edge paths of {@see DocumentGenerationService}.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
#[CoversClass(DocumentGenerationService::class)]
#[UsesClass(DocumentRun::class)]
#[UsesClass(ObjectRecord::class)]
final class DocumentGenerationServiceEdgesCoverageTest extends TestCase {

	private const AUTOMATION = ['applicationSlug' => 'permit-tracker'];

	private const SUBFOLDER = 'Buildiq generated documents';

	/**
	 * @var ObjectServiceInterface&MockObject
	 */
	private ObjectServiceInterface&MockObject $objects;

	/**
	 * @var RegisterMapper&MockObject
	 */
	private RegisterMapper&MockObject $registers;

	/**
	 * @var JobOwnerImpersonator&MockObject
	 */
	private JobOwnerImpersonator&MockObject $impersonator;

	/**
	 * @var RuleActionDispatcher&MockObject
	 */
	private RuleActionDispatcher&MockObject $dispatcher;

	/**
	 * @var IUserSession&MockObject
	 */
	private IUserSession&MockObject $session;

	/**
	 * @var IClientService&MockObject
	 */
	private IClientService&MockObject $http;

	/**
	 * @var IRootFolder&MockObject
	 */
	private IRootFolder&MockObject $root;

	/**
	 * @var IAppDataFactory&MockObject
	 */
	private IAppDataFactory&MockObject $appData;

	/**
	 * @var ContainerInterface&MockObject
	 */
	private ContainerInterface&MockObject $container;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * The signed-in (impersonated) user.
	 *
	 * @var IUser
	 */
	private IUser $user;

	/**
	 * Wire everything for a run that resolves the Application.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects      = $this->createMock(ObjectServiceInterface::class);
		$this->registers    = $this->createMock(RegisterMapper::class);
		$this->impersonator = $this->createMock(JobOwnerImpersonator::class);
		$this->dispatcher   = $this->createMock(RuleActionDispatcher::class);
		$this->session      = $this->createMock(IUserSession::class);
		$this->http         = $this->createMock(IClientService::class);
		$this->root         = $this->createMock(IRootFolder::class);
		$this->appData      = $this->createMock(IAppDataFactory::class);
		$this->container    = $this->createMock(ContainerInterface::class);
		$this->logger       = $this->createMock(LoggerInterface::class);

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('owner');

		$this->impersonator->method('runAsOwner')->willReturnCallback(static fn (string $id, callable $work) => $work());
		$this->objects->method('searchObjects')->willReturn([['id' => 'app-uuid']]);
		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(1);
		$this->registers->method('find')->willReturn($register);
	}//end setUp()

	/**
	 * The service.
	 *
	 * @return DocumentGenerationService
	 */
	private function service(): DocumentGenerationService {
		$schema = $this->createMock(Schema::class);
		$schema->method('getId')->willReturn(2);
		$schemas = $this->createMock(SchemaMapper::class);
		$schemas->method('find')->willReturn($schema);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.test/');
		$urls->method('linkToRouteAbsolute')->willReturnCallback(
			static fn (string $route, array $params = []): string => 'https://cloud.test/' . $route . '/' . implode('/', $params)
		);

		return new DocumentGenerationService(
			records: new DocumentRecordAccess(objectService: $this->objects, registerMapper: $this->registers, schemaMapper: $schemas, logger: $this->logger),
			ownerImpersonator: $this->impersonator,
			ruleActionDispatcher: $this->dispatcher,
			userSession: $this->session,
			logger: $this->logger,
			generateClient: new DocumentGenerateClient(
				userSession: $this->session,
				urlGenerator: $urls,
				httpClientService: $this->http,
				container: $this->container,
				logger: $this->logger,
			),
			outputWriter: new DocumentOutputWriter(
				userSession: $this->session,
				urlGenerator: $urls,
				rootFolder: $this->root,
				appDataFactory: $this->appData,
				logger: $this->logger,
			),
		);
	}//end service()

	/**
	 * A token provider double.
	 *
	 * @param bool $invalidateThrows Whether invalidating the token throws.
	 *
	 * @return object
	 */
	private function provider(bool $invalidateThrows = false): object {
		$provider = $this->createMock(type: \OCA\Buildiq\Tests\Support\TokenProviderDouble::class);
		if ($invalidateThrows === true) {
			$provider->method('invalidateToken')->willThrowException(new RuntimeException('cannot invalidate'));
		}

		$this->container->method('has')->willReturn(true);
		$this->container->method('get')->willReturn($provider);
		return $provider;
	}//end provider()

	/**
	 * A Docudesk answer with a status.
	 *
	 * @param int $status HTTP status.
	 *
	 * @return IClient&MockObject
	 */
	private function docudesk(int $status): IClient&MockObject {
		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn($status);
		$response->method('getBody')->willReturn('%PDF%');
		$response->method('getHeader')->willReturn('application/pdf');
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturn($response);
		$this->http->method('newClient')->willReturn($client);
		return $client;
	}//end docudesk()

	/**
	 * A failing impersonation is logged with the object and reported as not generated.
	 *
	 * @return void
	 */
	public function testAFailingImpersonationIsLoggedAndFalse(): void {
		$this->impersonator = $this->createMock(JobOwnerImpersonator::class);
		$this->impersonator->method('runAsOwner')->willThrowException(new RuntimeException('no owner'));
		$this->logger->expects($this->once())->method('error')
			->with('Buildiq: DocumentGenerationService failed for object "obj-1": no owner', $this->arrayHasKey('exception'));

		$this->assertFalse($this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => 'attach'], 'permit', 'obj-1'));
	}//end testAFailingImpersonationIsLoggedAndFalse()

	/**
	 * The single-string output shorthand is accepted; unknown modes alone are not.
	 *
	 * @return void
	 */
	public function testOutputShorthandAndUnknownModes(): void {
		$this->impersonator = $this->createMock(JobOwnerImpersonator::class);
		$this->impersonator->expects($this->once())->method('runAsOwner')->with('app-uuid')->willReturn(true);
		$service = $this->service();

		$this->assertTrue($service->generate(self::AUTOMATION, ['templateId' => 't', 'output' => 'attach'], 'permit', 'o'));
		$this->assertFalse($service->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['bogus', 5]], 'permit', 'o'));
		$this->assertFalse($service->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ''], 'permit', 'o'));
	}//end testOutputShorthandAndUnknownModes()

	/**
	 * No slug, a failing lookup, no match, or a match without an id: the Application is not resolved.
	 *
	 * @return void
	 */
	public function testUnresolvableApplications(): void {
		$this->impersonator = $this->createMock(JobOwnerImpersonator::class);
		$this->impersonator->expects($this->never())->method('runAsOwner');
		$this->objects = $this->createMock(ObjectServiceInterface::class);
		$this->objects->method('searchObjects')->willReturnOnConsecutiveCalls([], [['slug' => 'x']]);
		$this->registers = $this->createMock(RegisterMapper::class);
		$register = $this->createMock(Register::class);
		$register->method('getId')->willReturn(1);
		$this->registers->method('find')->willReturnOnConsecutiveCalls(
			$this->throwException(new RuntimeException('no register')),
			$register,
			$register
		);
		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			static function (string $message) use (&$warnings): void {
				$warnings[] = $message;
			}
		);
		$service = $this->service();
		$action  = ['templateId' => 't', 'output' => ['attach']];

		$this->assertFalse($service->generate([], $action, 'permit', 'o'));
		$this->assertFalse($service->generate(self::AUTOMATION, $action, 'permit', 'o'));
		$this->assertFalse($service->generate(self::AUTOMATION, $action, 'permit', 'o'));
		$this->assertFalse($service->generate(self::AUTOMATION, $action, 'permit', 'o'));

		$this->assertContains('Buildiq: DocumentGenerationService findApplicationBySlug failed for "permit-tracker": no register', $warnings);
		$this->assertContains('Buildiq: DocumentGenerationService could not resolve Application "" — generation skipped.', $warnings);
	}//end testUnresolvableApplications()

	/**
	 * With no impersonated user, Docudesk is not called.
	 *
	 * @return void
	 */
	public function testNoUserSkipsTheCall(): void {
		$this->session->method('getUser')->willReturn(null);
		$this->http->expects($this->never())->method('newClient');
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: DocumentGenerationService has no impersonated user active — Docudesk call skipped.');

		$this->assertFalse($this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach']], 'permit', 'o'));
	}//end testNoUserSkipsTheCall()

	/**
	 * A non-2xx answer is logged, the token still invalidated, and nothing attached.
	 *
	 * @return void
	 */
	public function testANon2xxAnswerFails(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$provider = $this->provider();
		$provider->expects($this->once())->method('invalidateToken');
		$this->docudesk(status: 502);
		$this->root->expects($this->never())->method('getUserFolder');
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: DocumentGenerationService Docudesk call returned status 502.');

		$this->assertFalse($this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach']], 'permit', 'o'));
	}//end testANon2xxAnswerFails()

	/**
	 * A provider without generateToken, or a container that throws, mints no token.
	 *
	 * @return void
	 */
	public function testTokenMintingFailures(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$this->container->method('has')->willReturn(true);
		$this->container->method('get')->willReturnOnConsecutiveCalls(
			new stdClass(),
			$this->throwException(new RuntimeException('container broken'))
		);
		$this->http->expects($this->never())->method('newClient');
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: DocumentGenerationService could not mint an internal auth token: container broken');
		$this->logger->expects($this->exactly(2))->method('error')
			->with('Buildiq: DocumentGenerationService could not mint an internal auth token for "owner" — Docudesk call skipped.');
		$service = $this->service();

		$this->assertFalse($service->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach']], 'permit', 'o'));
		$this->assertFalse($service->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach']], 'permit', 'o'));
	}//end testTokenMintingFailures()

	/**
	 * A failing invalidation is only a warning; an existing subfolder and taken names give a numbered file.
	 *
	 * @return void
	 */
	public function testExistingFolderAndTakenNamesGiveANumberedFile(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$this->provider(invalidateThrows: true);
		$this->docudesk(status: 200);

		$target = $this->createMock(Folder::class);
		$target->method('nodeExists')->willReturnCallback(
			static fn (string $name): bool => in_array($name, ['document-o.pdf', 'document-o-2.pdf', 'document-o-3.pdf', 'document-o-4.pdf'], true)
		);
		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(77);
		$target->expects($this->once())->method('newFile')->with('document-o-5.pdf', '%PDF%')->willReturn($file);

		$home = $this->createMock(Folder::class);
		$home->method('nodeExists')->with(self::SUBFOLDER)->willReturn(true);
		$home->method('get')->with(self::SUBFOLDER)->willReturn($target);
		$home->expects($this->never())->method('newFolder');
		$this->root->method('getUserFolder')->with('owner')->willReturn($home);
		$this->objects->expects($this->once())->method('saveObject');
		$this->logger->expects($this->once())->method('warning')
			->with('Buildiq: DocumentGenerationService could not invalidate the internal auth token: cannot invalidate');

		$this->assertTrue($this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach']], 'permit', 'o'));
	}//end testExistingFolderAndTakenNamesGiveANumberedFile()

	/**
	 * A node in the attach path that is not a folder fails safe; the user lost before attaching attaches nothing.
	 *
	 * @return void
	 */
	public function testAttachTargetThatIsNoFolder(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$this->provider();
		$this->docudesk(status: 200);
		$home = $this->createMock(Folder::class);
		$home->method('nodeExists')->willReturn(true);
		$home->method('get')->willReturn($this->createMock(Node::class));
		$this->root->method('getUserFolder')->willReturn($home);
		$this->objects->expects($this->never())->method('saveObject');
		$this->logger->expects($this->once())->method('error')
			->with('Buildiq: DocumentGenerationService attach target "' . self::SUBFOLDER . '" is not a folder.');

		$this->assertFalse($this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach']], 'permit', 'o'));
	}//end testAttachTargetThatIsNoFolder()

	/**
	 * A file name without an extension is numbered at its end.
	 *
	 * @return void
	 */
	public function testUniqueNameWithoutExtension(): void {
		$folder = $this->createMock(Folder::class);
		$folder->method('nodeExists')->willReturnCallback(static fn (string $name): bool => $name === 'report');
		$method = new \ReflectionMethod(DocumentOutputWriter::class, 'uniqueChildName');
		$writer = (new \ReflectionProperty(DocumentGenerationService::class, 'outputWriter'))->getValue($this->service());

		$this->assertSame('report-2', $method->invoke($writer, $folder, 'report'));
		$this->assertSame('fresh.pdf', $method->invoke($writer, $folder, 'fresh.pdf'));
	}//end testUniqueNameWithoutExtension()

	/**
	 * A user lost after the call skips the attach and the notification.
	 *
	 * @return void
	 */
	public function testAUserLostAfterTheCallAttachesAndNotifiesNothing(): void {
		$this->session->method('getUser')->willReturnOnConsecutiveCalls($this->user, null, null);
		$this->provider();
		$this->docudesk(status: 200);
		$this->root->expects($this->never())->method('getUserFolder');
		$this->dispatcher->expects($this->never())->method('__invoke');

		$this->assertTrue(
			$this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['attach', 'notify']], 'permit', 'o'),
			'notify counts as an output even when no recipient is left'
		);
	}//end testAUserLostAfterTheCallAttachesAndNotifiesNothing()

	/**
	 * A download-link artifact that cannot be written gives no link.
	 *
	 * @return void
	 */
	public function testAnUnwritableDownloadArtifactGivesNoLink(): void {
		$this->session->method('getUser')->willReturn($this->user);
		$this->provider();
		$this->docudesk(status: 200);
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('newFolder')->willThrowException(new RuntimeException('disk full'));
		$data = $this->createMock(IAppData::class);
		$data->method('getFolder')->willReturn($folder);
		$this->appData->method('get')->with('buildiq')->willReturn($data);
		$this->logger->expects($this->once())->method('error')
			->with('Buildiq: DocumentGenerationService could not persist the download-link artifact: disk full');

		$this->assertFalse($this->service()->generate(self::AUTOMATION, ['templateId' => 't', 'output' => ['download-link']], 'permit', 'o'));
	}//end testAnUnwritableDownloadArtifactGivesNoLink()
}//end class
