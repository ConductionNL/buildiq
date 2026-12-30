<?php

/**
 * Buildiq DocumentGenerationService
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Imperative half of the `generateDocument` automation action (design.md
 * Decision 1/2/3 of automation-document-action). On trigger fire, calls
 * Docudesk's EXISTING, already-integration-tested public route
 * `POST /apps/filinq/api/correspondence/generate` — the SAME pinned route
 * `docudesk-document-templates` REQ-DDT-006 already closes the integration
 * surface to for interactive, browser-driven generation — and nothing else.
 * This class never imports an `OCA\Filinq\*` class and never reads a
 * Docudesk table (REQ-DDT-006, modified by this change to name this second
 * caller shape).
 *
 * **The one real design problem this change solves (design.md Decision 1):**
 * an automation trigger fires from a background/event-listener context with
 * no interactive NC session — there is no "caller" in REQ-DDT-006's
 * "the caller's Nextcloud session" sense. The resolution is to impersonate
 * the owning `Application`'s NC owner via the existing
 * {@see JobOwnerImpersonator} (the fleet-wide owner-impersonation utility,
 * reused rather than reinvented) for the duration of exactly one internal
 * HTTP call, mirroring `automation-approval-steps` D3's and
 * `public-forms-runtime` D3's identical owner-context authorization story
 * for their own server-driven actions.
 *
 * **Transport detail extending design.md D1 (documented, not silent):**
 * design.md's literal wording — `IUserSession::setUser()` "make[s] that user
 * the active session for the duration of one internal HTTP call" — describes
 * the AUTHORIZATION story correctly but not, by itself, a working HTTP
 * transport: `IUserSession::setUser()` changes only the CURRENT PHP
 * process's session; `OCP\Http\Client\IClientService` performs a genuine
 * network request that Nextcloud's auth middleware evaluates independently
 * on arrival, with no cookie/session to inherit from a background-listener
 * context. This class realizes the SAME "one call, as the impersonated
 * owner" authorization intent by minting a short-lived Nextcloud login
 * token for the impersonated owner (resolved through NC's core, non-Docudesk
 * `OC\Authentication\Token\IProvider`, the exact mechanism behind
 * Nextcloud's own "app password" feature — explicitly invalidated again
 * immediately after the one call, for effective single-use semantics; see
 * {@see mintOneTimeToken()}'s docblock for why `TEMPORARY_TOKEN` is used
 * over `ONETIME_TOKEN`) and presenting it as HTTP Basic Auth on the one
 * internal call — the same defensive container-lookup idiom
 * {@see JobOwnerImpersonator} already uses for an optional collaborator, so
 * an instance where that internal provider is unavailable fails the call
 * closed (logged, no generation) rather than fatally.
 *
 * Output handling (design.md Decision 3): `attach` writes the returned bytes
 * to the triggering object's owner's Nextcloud Files via `OCP\Files\IRootFolder`
 * and sets `{ "ref": "<fileId>" }` on the object's `generatedDocument` field
 * (ADR-001 `{ref}` shape, the same one `logoRef`/`ShareToken` already use);
 * `download-link` writes the bytes to Buildiq's OWN app-private storage
 * (`OCP\Files\IAppData` — never the user-visible Files tree, satisfying "no
 * file is written to Nextcloud Files") behind a random, single-use-scoped
 * token with a ~24h TTL, served by {@see \OCA\Buildiq\Controller\GeneratedDocumentController};
 * `notify` dispatches a notification through the existing
 * {@see RuleActionDispatcher} (reuse, not a second notification path) and
 * MUST be paired with `attach` and/or `download-link`.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.2
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.3
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.4
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.5
 * @spec openspec/specs/automation-document-action/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\DocumentGenerationServiceInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Owner-impersonated internal caller of Docudesk's pinned generate route.
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
 */
class DocumentGenerationService implements DocumentGenerationServiceInterface {
	/**
	 * Shared Buildiq register slug (matches {@see AutomationCompilerService::REGISTER_SLUG}).
	 */
	public const REGISTER_SLUG = AutomationCompilerService::REGISTER_SLUG;

	/**
	 * Schema slug of the `application` object.
	 */
	private const APPLICATION_SCHEMA = 'built-app';

	/**
	 * Field the `attach` output mode writes `{ "ref": "<fileId>" }" to on
	 * the triggering object.
	 */
	public const ATTACHMENT_FIELD = 'generatedDocument';

	/**
	 * `download-link` mode's signed-URL lifetime (design.md Open Questions —
	 * "lean: short-lived (~24h)", matching `public-forms-runtime`'s edit-link
	 * expiry posture).
	 */
	public const DOWNLOAD_LINK_TTL_SECONDS = DocumentOutputWriter::DOWNLOAD_LINK_TTL_SECONDS;

	/**
	 * Valid `output` values (register.d/40-automations.json `output` enum).
	 *
	 * @var array<int,string>
	 */
	public const OUTPUT_MODES = ['attach', 'download-link', 'notify'];

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service (ADR-022 boundary)
	 *                                              — resolves the owning Application by slug
	 *                                              and writes the `attach`-mode object file
	 *                                              reference.
	 * @param RegisterMapper $registerMapper Resolves the shared `buildiq` register id.
	 * @param SchemaMapper $schemaMapper Resolves the `application` schema id.
	 * @param JobOwnerImpersonator $ownerImpersonator Impersonates the Application owner (design.md Decision 1).
	 * @param RuleActionDispatcher $ruleActionDispatcher Dispatches the `notify` output mode's notification
	 *                                                   (reuse of the existing send-notification path).
	 * @param IUserSession $userSession Reads the impersonated user for the token mint.
	 * @param LoggerInterface $logger PSR logger.
	 * @param DocumentGenerateClient $generateClient The internal call to the generate route.
	 * @param DocumentOutputWriter $outputWriter Writes the generated bytes to Files or a download link.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly JobOwnerImpersonator $ownerImpersonator,
		private readonly RuleActionDispatcher $ruleActionDispatcher,
		private readonly IUserSession $userSession,
		private readonly LoggerInterface $logger,
		private readonly DocumentGenerateClient $generateClient,
		private readonly DocumentOutputWriter $outputWriter,
	) {

	}//end __construct()

	/**
	 * Generate a document for the fired object per one `generateDocument`
	 * action, impersonating the owning Application's owner for the whole
	 * operation (the internal Docudesk call AND the attach-mode Files write
	 * both need that context).
	 *
	 * @param array<string,mixed> $automation The matching Automation object (needs `applicationSlug`).
	 * @param array<string,mixed> $action The `generateDocument` action record (`templateId`, `output`).
	 * @param string $schemaSlug The fired object's schema slug.
	 * @param string $objectUuid The fired object's uuid.
	 *
	 * @return bool Whether generation succeeded.
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.1
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.2
	 * @spec openspec/specs/automation-document-action/spec.md
	 */
	#[\Override]
	public function generate(array $automation, array $action, string $schemaSlug, string $objectUuid): bool {
		$templateId = (string)($action['templateId'] ?? '');
		$outputModes = $this->normaliseOutputModes(raw: $action['output'] ?? null);
		$run = new DocumentRun(templateId: $templateId, outputModes: $outputModes, schemaSlug: $schemaSlug, objectUuid: $objectUuid);
		if ($this->isRunnable(run: $run) === false) {
			return false;
		}

		$applicationUuid = $this->applicationUuidFor(automation: $automation);
		if ($applicationUuid === null) {
			return false;
		}

		return $this->runAsOwner(applicationUuid: $applicationUuid, run: $run);
	}//end generate()

	/**
	 * Whether the action names a template and at least one valid output mode.
	 *
	 * @param DocumentRun $run The generation.
	 *
	 * @return bool False (after a warning) when the action config is invalid.
	 */
	private function isRunnable(DocumentRun $run): bool {
		if ($run->templateId === '' || $run->outputModes === []) {
			$this->logger->warning('Buildiq: DocumentGenerationService skipped — invalid generateDocument action config.');
			return false;
		}

		return true;
	}//end isRunnable()

	/**
	 * The uuid of the Application the automation belongs to.
	 *
	 * @param array<string,mixed> $automation The matching Automation object (needs `applicationSlug`).
	 *
	 * @return string|null Null (after a warning) when the Application cannot be resolved.
	 */
	private function applicationUuidFor(array $automation): ?string {
		$applicationSlug = (string)($automation['applicationSlug'] ?? '');
		$applicationUuid = $this->resolveApplicationUuid(slug: $applicationSlug);
		if ($applicationUuid === null) {
			$this->logger->warning(
				'Buildiq: DocumentGenerationService could not resolve Application "' . $applicationSlug . '" — generation skipped.'
			);
		}

		return $applicationUuid;
	}//end applicationUuidFor()

	/**
	 * Run the generation as the owning Application's owner.
	 *
	 * @param string      $applicationUuid The owning Application's uuid.
	 * @param DocumentRun $run             The generation.
	 *
	 * @return bool Whether generation succeeded.
	 */
	private function runAsOwner(string $applicationUuid, DocumentRun $run): bool {
		try {
			$result = $this->ownerImpersonator->runAsOwner(
				objectId: $applicationUuid,
				work: fn (): bool => $this->generateImpersonated(run: $run)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: DocumentGenerationService failed for object "' . $run->objectUuid . '": ' . $e->getMessage(),
				['exception' => $e]
			);
			return false;
		}

		return (bool)$result;
	}//end runAsOwner()

	/**
	 * The impersonated unit of work: call Docudesk, then dispatch every
	 * configured output mode.
	 *
	 * @param DocumentRun $run The generation (validated, non-empty output modes).
	 *
	 * @return bool
	 */
	private function generateImpersonated(DocumentRun $run): bool {
		$dataRef = ['register' => self::REGISTER_SLUG, 'schema' => $run->schemaSlug, 'id' => $run->objectUuid];

		$response = $this->generateClient->callGenerate(templateId: $run->templateId, dataRefs: [$dataRef], filename: $run->filename());
		if ($response === null) {
			return false;
		}

		$this->attachOutput(run: $run, response: $response);
		$this->downloadLinkOutput(run: $run, response: $response);

		if (in_array('notify', $run->outputModes, true) === true) {
			$this->dispatchNotification(run: $run);
		}

		return $run->fileRef !== null || $run->downloadLink !== null || in_array('notify', $run->outputModes, true) === true;
	}//end generateImpersonated()

	/**
	 * `attach` output mode, when configured: write the document to Files and
	 * reference it on the object.
	 *
	 * @param DocumentRun                                         $run      The generation.
	 * @param array{status:int,body:string,contentType:?string} $response Docudesk's answer.
	 *
	 * @return void
	 */
	private function attachOutput(DocumentRun $run, array $response): void {
		if (in_array('attach', $run->outputModes, true) === false) {
			return;
		}

		$run->fileRef = $this->outputWriter->attachToFiles(filename: $run->filename(), body: (string)$response['body']);
		if ($run->fileRef !== null) {
			$this->writeAttachmentReference(schemaSlug: $run->schemaSlug, objectUuid: $run->objectUuid, fileId: $run->fileRef);
		}
	}//end attachOutput()

	/**
	 * `download-link` output mode, when configured.
	 *
	 * @param DocumentRun                                         $run      The generation.
	 * @param array{status:int,body:string,contentType:?string} $response Docudesk's answer.
	 *
	 * @return void
	 */
	private function downloadLinkOutput(DocumentRun $run, array $response): void {
		if (in_array('download-link', $run->outputModes, true) === false) {
			return;
		}

		$run->downloadLink = $this->outputWriter->writeDownloadLink(
			filename: $run->filename(),
			body: (string)$response['body'],
			contentType: (string)($response['contentType'] ?? 'application/octet-stream')
		);
	}//end downloadLinkOutput()

	/**
	 * Validate + normalise the action's `output` field to a non-empty list
	 * of known modes; `notify` alone (with neither `attach` nor
	 * `download-link`) is rejected as incomplete (design.md Decision 3).
	 *
	 * @param mixed $raw The action's raw `output` value.
	 *
	 * @return array<int,string> Normalised modes, or `[]` when invalid.
	 */
	private function normaliseOutputModes(mixed $raw): array {
		$modes = self::knownModes(raw: $raw);
		if ($modes === [] || self::isNotifyOnly(modes: $modes) === true) {
			return [];
		}

		return $modes;
	}//end normaliseOutputModes()

	/**
	 * The distinct known output modes of the raw `output` value.
	 *
	 * @param mixed $raw The action's raw `output` value.
	 *
	 * @return array<int,string>
	 */
	private static function knownModes(mixed $raw): array {
		return array_values(
			array_unique(
				array_filter(
					self::rawModeList(raw: $raw),
					static fn ($mode): bool => is_string($mode) === true && in_array($mode, self::OUTPUT_MODES, true) === true
				)
			)
		);
	}//end knownModes()

	/**
	 * The raw `output` value as a list: an array as is, a non-empty string as a single mode.
	 *
	 * Tolerates the single-string shorthand shown in design.md's seed data example.
	 *
	 * @param mixed $raw The action's raw `output` value.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function rawModeList(mixed $raw): array {
		if (is_array($raw) === true) {
			return $raw;
		}

		if (is_string($raw) === true && $raw !== '') {
			return [$raw];
		}

		return [];
	}//end rawModeList()

	/**
	 * Whether the modes notify without attaching or linking anything (rejected as incomplete).
	 *
	 * @param array<int,string> $modes The known output modes.
	 *
	 * @return bool
	 */
	private static function isNotifyOnly(array $modes): bool {
		$hasDeliveryMode = in_array('attach', $modes, true) === true || in_array('download-link', $modes, true) === true;

		return in_array('notify', $modes, true) === true && $hasDeliveryMode === false;
	}//end isNotifyOnly()

	/**
	 * Resolve the owning Application's uuid by slug (established scattered
	 * pattern in this codebase — see e.g.
	 * {@see \OCA\Buildiq\Service\ManifestResolverService::findApplicationBySlug()}).
	 *
	 * @param string $slug The Application slug.
	 *
	 * @return string|null
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function resolveApplicationUuid(string $slug): ?string {
		if ($slug === '') {
			return null;
		}

		try {
			$registerId = $this->registerMapper->find(self::REGISTER_SLUG, _multitenancy: false)->getId();
			$schemaId = $this->schemaMapper->find(self::APPLICATION_SCHEMA, _multitenancy: false)->getId();

			$results = $this->objectService->searchObjects(
				query: [
					'@self' => ['register' => $registerId, 'schema' => $schemaId],
					'slug' => $slug,
				]
			);
		} catch (Throwable $e) {
			$this->logger->warning('Buildiq: DocumentGenerationService findApplicationBySlug failed for "' . $slug . '": ' . $e->getMessage());
			return null;
		}

		if (empty($results) === true) {
			return null;
		}

		$application = ObjectRecord::toArray(object: $results[0]);
		$uuid = (string)($application['id'] ?? $application['uuid'] ?? '');

		if ($uuid === '') {
			return null;
		}

		return $uuid;
	}//end resolveApplicationUuid()

	/**
	 * Write the `{ "ref": "<fileId>" }` reference onto the triggering
	 * object's {@see self::ATTACHMENT_FIELD} (ADR-001 `{ref}` shape).
	 *
	 * @param string $schemaSlug The fired object's schema slug.
	 * @param string $objectUuid The fired object's uuid.
	 * @param string $fileId The written file's NC file id.
	 *
	 * @return void
	 */
	private function writeAttachmentReference(string $schemaSlug, string $objectUuid, string $fileId): void {
		try {
			$this->objectService->saveObject(
				object: [self::ATTACHMENT_FIELD => ['ref' => $fileId]],
				options: new ObjectSaveOptions(
					target: new ObjectFindTarget(register: self::REGISTER_SLUG, schema: $schemaSlug),
					uuid: $objectUuid
				)
			);
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: DocumentGenerationService could not write the attachment reference onto "' . $objectUuid . '": ' . $e->getMessage()
			);
		}

	}//end writeAttachmentReference()

	/**
	 * `notify` output mode — dispatch through the existing
	 * {@see RuleActionDispatcher} `send-notification` path (reuse, not a
	 * second notification implementation).
	 *
	 * @param DocumentRun $run The generation: its object, and the attach / download-link results.
	 *
	 * @return void
	 */
	private function dispatchNotification(DocumentRun $run): void {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return;
		}

		($this->ruleActionDispatcher)(
			'send-notification',
			[
				'subject' => $this->notificationSubject(run: $run),
				'recipientUid' => $user->getUID(),
				'objectId' => $run->objectUuid,
			],
			[]
		);

	}//end dispatchNotification()

	/**
	 * The notification subject: a download link wins over an attachment.
	 *
	 * @param DocumentRun $run The generation.
	 *
	 * @return string
	 */
	private function notificationSubject(DocumentRun $run): string {
		if ($run->downloadLink !== null) {
			return 'Your generated document is ready to download';
		}

		if ($run->fileRef !== null) {
			return 'Your generated document has been attached';
		}

		return 'Your generated document is ready';
	}//end notificationSubject()
}//end class
