<?php

/**
 * Buildiq Exports Controller
 *
 * Thin controller: queues an ExportJob and streams the resulting ZIP.
 * Standard CRUD on ExportJob (list/get for polling) goes through OR REST
 * per ADR-022 — this controller deliberately omits those.
 *
 * @category Controller
 * @package  OCA\Buildiq\Controller
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-34
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-47
 *
 * @SPDX-License-Identifier: EUPL-1.2
 * @SPDX-FileCopyrightText:  2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Controller;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\Buildiq\Kernel\Contracts\ExportArchiveStoreInterface;
use OCA\Buildiq\Kernel\Contracts\ExportJobServiceInterface;
use OCA\Buildiq\Kernel\Contracts\ServerBundleWriterInterface;
use OCA\Buildiq\Service\ExportAccess;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Controller for the Buildiq export pipeline.
 *
 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-7.2
 * @spec openspec/changes/archive/2026-06-14-openbuild-exporter/tasks.md#task-5.2
 */
class ExportsController extends Controller {


	/**
	 * Constructor.
	 *
	 * @param IRequest $request Request.
	 * @param ExportJobServiceInterface $exportJobService Job-orchestration service.
	 * @param IUserSession $userSession Current user session.
	 * @param ContainerInterface $container Container for optional OR services.
	 * @param LoggerInterface $logger Logger.
	 * @param ExportAccess $access Who may export an Application and read its export job.
	 * @param ExportArchiveStoreInterface|null $archives The archives kept in app data, for a download on another server (REQ-PLAT-010).
	 */
	public function __construct(
		IRequest $request,
		private ExportJobServiceInterface $exportJobService,
		private IUserSession $userSession,
		private ContainerInterface $container,
		private LoggerInterface $logger,
		private ExportAccess $access,
		private ?ExportArchiveStoreInterface $archives = null,
	) {
		parent::__construct(appName: AppIdentity::APP_ID, request: $request);
	}//end __construct()


	/**
	 * Validate the submit() request body.
	 *
	 * @param array<string,mixed> $body Decoded body params.
	 *
	 * @return JSONResponse|null JSONResponse on validation error, null on success.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-37
	 */
	private function validateSubmitBody(array $body): ?JSONResponse {
		$target  = $this->readStringField(body: $body, field: 'target', default: 'zip');
		$refusal = ($this->targetRefusal(target: $target)
			?? $this->versionRefusal(version: $this->readStringField(body: $body, field: 'applicationVersion', default: '')));
		if ($refusal !== null) {
			return $refusal;
		}

		if ($target === 'github') {
			return $this->validateGithubFields(body: $body);
		}

		return null;
	}//end validateSubmitBody()

	/**
	 * A 422 for a target that is not zip, server or github.
	 *
	 * @param string $target The requested target.
	 *
	 * @return JSONResponse|null The refusal, or null when the target is valid.
	 */
	private function targetRefusal(string $target): ?JSONResponse {
		if (in_array($target, ['zip', 'server', 'github'], true) === true) {
			return null;
		}

		return $this->unprocessable(message: 'Invalid target: must be zip, server or github.');
	}//end targetRefusal()

	/**
	 * A 422 for an applicationVersion that is missing or not a semver.
	 *
	 * @param string $version The requested application version.
	 *
	 * @return JSONResponse|null The refusal, or null when the version is valid.
	 */
	private function versionRefusal(string $version): ?JSONResponse {
		if ($version === '') {
			return $this->unprocessable(message: 'applicationVersion is required.');
		}

		// AND IT HAS TO BE A SEMVER, NOT JUST NON-EMPTY.
		//
		// `exportJob.applicationVersion` is declared in openbuild_register.json as
		// `pattern: ^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$` ("Semver of the Application
		// version being exported"), and ExportDialog.vue duly sends a semver
		// (`form.version.value`, defaulting to '0.1.0').
		//
		// Nothing checked it here, so any other string sailed through validation
		// and only failed three layers down, where OpenRegister refused the
		// record and ExportJobService::queue() rethrew as a RuntimeException.
		// That surfaces to the caller as a bare HTTP 500, logged as: "Buildiq
		// export submit failed: Could not record the export job: Property
		// 'applicationVersion' should match pattern
		// '^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$' but 'production' does not."
		//
		// A malformed client field is a 4xx by definition — the server did not
		// fail, the request was wrong — and a 500 also loses the one thing the
		// caller needs, which is WHICH field to correct. `target` was already
		// validated exactly this way one block up; `applicationVersion` simply
		// never got the same treatment.
		//
		// The pattern is repeated here rather than read from the schema on
		// purpose: this is a request-shape guard on the way IN, and it must
		// hold even when the register has not been imported yet (in which case
		// the schema lookup that would supply it is itself unavailable).
		if (preg_match('/^\d+\.\d+\.\d+(?:[-+][\w.-]+)?$/', $version) !== 1) {
			return $this->unprocessable(
				message: 'applicationVersion must be a semver (e.g. 1.0.0), not a version slug. Received: ' . $version
			);
		}

		return null;
	}//end versionRefusal()

	/**
	 * A 422 response carrying one error message.
	 *
	 * @param string $message The error message.
	 *
	 * @return JSONResponse The response.
	 */
	private function unprocessable(string $message): JSONResponse {
		return new JSONResponse(['error' => $message], Http::STATUS_UNPROCESSABLE_ENTITY);
	}//end unprocessable()

	/**
	 * Validate the GitHub-specific required fields.
	 *
	 * @param array<string,mixed> $body Decoded body params.
	 *
	 * @return JSONResponse|null
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-34
	 */
	private function validateGithubFields(array $body): ?JSONResponse {
		$org = $this->readStringField(body: $body, field: 'githubOrg', default: '');
		$repo = $this->readStringField(body: $body, field: 'githubRepo', default: '');
		if ($org === '' || $repo === '') {
			return new JSONResponse(
				['error' => 'githubOrg and githubRepo are required for target=github.'],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		return null;
	}//end validateGithubFields()

	/**
	 * Pull a string field from the request body with a default.
	 *
	 * @param array<string,mixed> $body Body.
	 * @param string $field Field name.
	 * @param string $default Default when missing/non-string.
	 *
	 * @return string
	 */
	private function readStringField(array $body, string $field, string $default): string {
		if (is_string($body[$field] ?? null) === true) {
			return (string)$body[$field];
		}

		return $default;
	}//end readStringField()

	/**
	 * Queue an export of an Application version.
	 *
	 * @param string $slug Application slug.
	 *
	 * @return JSONResponse 202 Accepted with `{ uuid }` on success.
	 *
	 * State-changing POST: `#[NoCSRFRequired]` is DELIBERATELY NOT applied here.
	 * The SPA posts via `@nextcloud/axios`, which attaches the `requesttoken`
	 * header automatically, so the CSRF check costs the legitimate caller nothing
	 * while blocking a forged cross-site POST that could queue an export on behalf
	 * of an authenticated user. The body no longer carries a PAT (it names a broker
	 * credential instead), but it can still push a repository into existence under
	 * the user's GitHub identity, so it stays CSRF-protected.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-33
	 * @spec openspec/changes/archive/2026-11-12-openbuild-export-csrf-hardening/tasks.md#task-1.1
	 */
	#[NoAdminRequired]
	public function submit(string $slug): JSONResponse {
		// ADR-005 Rule 3 guard: per-object authorization on a #[NoAdminRequired]
		// endpoint. Without this any authed user could POST to any slug.
		if ($this->access->isAuthorisedForApplication(applicationSlug: $slug) === false) {
			return new JSONResponse(
				['error' => 'Forbidden.'],
				Http::STATUS_FORBIDDEN
			);
		}

		$body = $this->request->getParams();
		$validationError = $this->validateSubmitBody(body: $body);
		if ($validationError !== null) {
			return $validationError;
		}

		// No secret is accepted here any more. A rejected legacy client may still
		// send `githubPat`; drop it defensively so it can never reach a log or the
		// job record. The push path authenticates via `githubCredentialId` (a broker
		// credential UUID) carried in the body and validated by the broker.
		unset($body['githubPat']);

		// Resolve applicationUuid from the slug SERVER-SIDE.
		//
		// Pre-existing bug: ExportDialog.vue never sent `applicationUuid`, but
		// ExportJobService::queue() reads it straight off the payload — so it persisted
		// as '', OR rejected the record ("Property 'applicationUuid' should match format
		// 'uuid'"), and queue() logged the failure and returned a job UUID anyway. The
		// caller got a cheerful 202 for an export that had not been recorded and would
		// never run.
		//
		// Resolving it here rather than adding the field to the dialog is also the safer
		// shape: the slug is already the authorisation subject just checked above, so
		// taking the UUID from the same lookup means the record cannot name a different
		// application than the one the caller was authorised for.
		$applicationUuid = $this->access->resolveApplicationUuid(applicationSlug: $slug);
		if ($applicationUuid === '') {
			return new JSONResponse(
				['error' => 'Unknown application: ' . $slug],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		}

		$body['applicationUuid'] = $applicationUuid;

		// The queueing user's UID travels to the session-less background job so the
		// broker's ownership guard has an identity to check the credential against.
		$requestedBy = $this->requesterUid();

		return $this->queueExport(slug: $slug, body: $body, requestedBy: $requestedBy);
	}//end submit()

	/**
	 * The session user's UID, or null without a session user.
	 *
	 * @return string|null
	 */
	private function requesterUid(): string|null {
		$requestedBy = null;
		$user = $this->userSession->getUser();
		if ($user !== null) {
			$requestedBy = $user->getUID();
		}

		return $requestedBy;
	}//end requesterUid()

	/**
	 * Queue the export job: 202 with its uuid, 422 on a refused payload, 500 on any other failure.
	 *
	 * @param string              $slug        The application slug.
	 * @param array<string,mixed> $body        The validated request body.
	 * @param string|null         $requestedBy The queueing user's UID.
	 *
	 * @return JSONResponse
	 */
	private function queueExport(string $slug, array $body, string|null $requestedBy): JSONResponse {
		try {
			$jobUuid = $this->exportJobService->queue(
				applicationSlug: $slug,
				payload: $body,
				requestedBy: $requestedBy
			);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(
				['error' => $e->getMessage()],
				Http::STATUS_UNPROCESSABLE_ENTITY
			);
		} catch (\Throwable $e) {
			$this->logger->error('Buildiq export submit failed: ' . $e->getMessage());
			return new JSONResponse(
				['error' => 'Internal error queueing export.'],
				Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}

		return new JSONResponse(
			['uuid' => $jobUuid],
			Http::STATUS_ACCEPTED
		);
	}//end queueExport()

	/**
	 * What a server needs to run an exported app on its own.
	 *
	 * Read-only and not tied to an application: the versions come from the app
	 * template and the installed OpenRegister.
	 *
	 * @return JSONResponse `{nextcloud, openregister, php, database}` minimum versions.
	 *
	 * @spec openspec/changes/archive/2026-11-29-apps-standalone-deploy/specs/standalone-server-bundle/spec.md#requirement-the-export-offers-its-own-server-as-a-target-req-bqsd-001
	 */
	#[NoAdminRequired]
	public function serverRequirements(): JSONResponse {
		$writer = $this->container->get(ServerBundleWriterInterface::class);

		return new JSONResponse($writer->requirements());
	}//end serverRequirements()

	/**
	 * Run a queued export now instead of waiting for the next cron run.
	 *
	 * The export dialog calls this right after submit() and does not wait for
	 * the answer; it follows the job's status as before. The request itself
	 * runs the export, so it keeps going when the browser moves on.
	 *
	 * @param string $uuid ExportJob UUID.
	 *
	 * @return JSONResponse 200 `{started: true}` when this call ran it, 409 when it
	 *                      had already been picked up, 404 for an unknown or foreign job.
	 *
	 * State-changing POST, so CSRF stays on (the SPA sends the request token).
	 *
	 * @spec openspec/specs/openbuild-exporter/spec.md#requirement-export-is-asynchronous-via-nextcloud-s-ijob
	 */
	#[NoAdminRequired]
	public function run(string $uuid): JSONResponse {
		if ($this->access->isAuthorisedForJob(jobUuid: $uuid) === false) {
			return new JSONResponse(['error' => 'Unknown export job.'], Http::STATUS_NOT_FOUND);
		}

		// A long export must not stop because the dialog closed or the tab moved on.
		ignore_user_abort(true);
		set_time_limit(0);

		try {
			$started = $this->exportJobService->runNow(jobUuid: $uuid);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq export run failed: ' . $e->getMessage());
			return new JSONResponse(['error' => 'The export could not be started.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		if ($started === false) {
			return new JSONResponse(['started' => false], Http::STATUS_CONFLICT);
		}

		return new JSONResponse(['started' => true]);
	}//end run()

	/**
	 * Stream the ZIP for a completed ExportJob.
	 *
	 * @param string $uuid ExportJob UUID.
	 *
	 * @return Response 200 with the ZIP body, 410 Gone after expiry, 409 while the job
	 *                  is queued or running, 404 unknown.
	 *
	 * `#[NoCSRFRequired]` is INTENTIONAL here: this is a plain `<a href>`
	 * navigation download (idempotent GET, no state change), gated by
	 * `isAuthorisedForJob` with 404-masking of unauthorised job UUIDs. Do
	 * NOT remove this attribute in a future security sweep — a GET-only
	 * download link cannot carry the `requesttoken` header a CSRF check
	 * requires, and removing it would break the download link entirely.
	 *
	 * @spec openspec/changes/archive/retrofit-2026-05-24-annotate-openbuild/tasks.md#task-35
	 * @spec openspec/changes/archive/2026-11-12-openbuild-export-csrf-hardening/tasks.md#task-1.3
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function download(string $uuid): Response {
		if ($this->userSession->getUser() === null) {
			return new JSONResponse(['error' => 'Unauthenticated.'], Http::STATUS_UNAUTHORIZED);
		}

		if ($this->access->isAuthorisedForJob(jobUuid: $uuid) === false) {
			// Mask non-authorised as 404 to avoid revealing job UUIDs to
			// unauthorised callers (defence in depth on the IDOR vector).
			return new JSONResponse(['error' => 'Unknown export job.'], Http::STATUS_NOT_FOUND);
		}

		$resolved = $this->exportJobService->resolveDownload($uuid);
		if ($resolved !== null && $resolved['expired'] === true) {
			return new JSONResponse(['error' => 'Export has expired.'], Http::STATUS_GONE);
		}

		$body = $this->archiveBytes(resolved: $resolved, uuid: $uuid);
		if ($body === false) {
			return $this->missingArchive(resolved: $resolved, uuid: $uuid);
		}

		return new DataDownloadResponse($body, self::downloadName(resolved: $resolved, uuid: $uuid), 'application/zip');
	}//end download()

	/**
	 * The answer when neither copy of the archive can be read.
	 *
	 * @param array{path:string,expired:bool}|null $resolved The staging copy, if any.
	 * @param string                                $uuid     ExportJob UUID.
	 *
	 * @return JSONResponse 500 when the staging copy is there but unreadable, 409 while the job
	 *                      is queued or running, else 404.
	 *
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	private function missingArchive(?array $resolved, string $uuid): JSONResponse {
		if ($resolved !== null) {
			return new JSONResponse(['error' => 'Unable to read export.'], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		// A job that has not produced its archive yet is not an unknown job.
		$status = (string)($this->access->findJob(jobUuid: $uuid)['status'] ?? '');
		if (in_array($status, ['queued', 'running'], true) === true) {
			return new JSONResponse(['error' => 'Export is not ready yet.', 'status' => $status], Http::STATUS_CONFLICT);
		}

		return new JSONResponse(['error' => 'Unknown export job.'], Http::STATUS_NOT_FOUND);
	}//end missingArchive()

	/**
	 * The file name the download carries: the staging file's own name, or the
	 * job's archive name when only app data holds it.
	 *
	 * @param array{path:string,expired:bool}|null $resolved The staging copy, if any.
	 * @param string                                $uuid     ExportJob UUID.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	private static function downloadName(?array $resolved, string $uuid): string {
		if ($resolved !== null) {
			return basename($resolved['path']);
		}

		return $uuid . '.zip';
	}//end downloadName()

	/**
	 * The bytes of a job's archive: this server's staging copy, or, when it is
	 * gone or unreadable, the copy kept in app data, which any web server can
	 * read (REQ-PLAT-010).
	 *
	 * @param array{path:string,expired:bool}|null $resolved The staging copy, if any.
	 * @param string                                $uuid     ExportJob UUID.
	 *
	 * @return string|false The archive, or false when neither copy is there.
	 *
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	private function archiveBytes(?array $resolved, string $uuid): string|false {
		if ($resolved !== null && is_readable($resolved['path']) === true) {
			$body = file_get_contents($resolved['path']);
			if ($body !== false) {
				return $body;
			}
		}

		return ($this->archives?->read(jobUuid: $uuid) ?? false);
	}//end archiveBytes()
}//end class
