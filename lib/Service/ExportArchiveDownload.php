<?php

/**
 * Buildiq export download: the archive of a finished export job as a download.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\Contracts\ExportArchiveStoreInterface;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;

/**
 * Answers an authorised download request: the staging copy on this server, or
 * the copy kept in app data, or the reason neither can be served.
 *
 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
 */
class ExportArchiveDownload {

	/**
	 * Constructor.
	 *
	 * @param ExportAccess                     $access   Reads the job when no archive is there.
	 * @param ExportArchiveStoreInterface|null $archives The archives kept in app data, for a download on another server (REQ-PLAT-010).
	 */
	public function __construct(
		private ExportAccess $access,
		private ?ExportArchiveStoreInterface $archives = null,
	) {
	}//end __construct()

	/**
	 * The download of a job's archive, or the error when neither copy can be read.
	 *
	 * @param array{path:string,expired:bool}|null $resolved The staging copy, if any.
	 * @param string                                $uuid     ExportJob UUID.
	 *
	 * @return Response The ZIP download, or a JSON error.
	 *
	 * @spec openspec/specs/platform-properties/spec.md#REQ-PLAT-010
	 */
	public function respond(?array $resolved, string $uuid): Response {
		$body = $this->archiveBytes(resolved: $resolved, uuid: $uuid);
		if ($body === false) {
			return $this->missingArchive(resolved: $resolved, uuid: $uuid);
		}

		return new DataDownloadResponse($body, self::downloadName(resolved: $resolved, uuid: $uuid), 'application/zip');
	}//end respond()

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
