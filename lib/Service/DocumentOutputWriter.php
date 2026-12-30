<?php

/**
 * Buildiq DocumentOutputWriter
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Output half of the generateDocument action, split out of DocumentGenerationService.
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
 * @spec openspec/specs/automation-document-action/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCP\Files\AppData\IAppDataFactory;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IURLGenerator;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Writes a generated document to the owner's Files or to a download link.
 *
 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.2
 */
class DocumentOutputWriter {
	/**
	 * `attach` output mode's subfolder name in the owner's Nextcloud Files.
	 */
	private const ATTACH_SUBFOLDER = 'Buildiq generated documents';

	/**
	 * `download-link` mode's signed-URL lifetime in seconds (about 24 hours).
	 */
	public const DOWNLOAD_LINK_TTL_SECONDS = 86400;

	/**
	 * Appdata folder name holding pending download-link artifacts, keyed by their random token.
	 */
	private const APPDATA_FOLDER = 'generated-documents';

	/**
	 * Constructor.
	 *
	 * @param IUserSession $userSession Reads the impersonated user.
	 * @param IURLGenerator $urlGenerator Builds the download URL.
	 * @param IRootFolder $rootFolder `attach` mode: the owner's Nextcloud Files.
	 * @param IAppDataFactory $appDataFactory `download-link` mode: Buildiq's own app-private storage.
	 * @param LoggerInterface $logger PSR logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly IUserSession $userSession,
		private readonly IURLGenerator $urlGenerator,
		private readonly IRootFolder $rootFolder,
		private readonly IAppDataFactory $appDataFactory,
		private readonly LoggerInterface $logger,
	) {

	}//end __construct()

	/**
	 * `attach` output mode — write the returned bytes to the impersonated
	 * owner's Nextcloud Files (design.md Decision 3).
	 *
	 * @param string $filename The download filename.
	 * @param string $body The generated document bytes.
	 *
	 * @return string|null The new file's NC file id, or null on failure.
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.2
	 */
	public function attachToFiles(string $filename, string $body): ?string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		try {
			$folder = $this->rootFolder->getUserFolder($user->getUID());

			// `Folder::getOrCreateFolder()` is not on every `nextcloud/ocp`
			// stub version this app's composer.json range resolves to
			// (same class of gap as `IToken::ONETIME_TOKEN` — see
			// mintOneTimeToken()'s docblock) — get-or-create is composed
			// manually from the widely-available `nodeExists`/`get`/
			// `newFolder` trio instead.
			$target = null;
			if ($folder->nodeExists(self::ATTACH_SUBFOLDER) === true) {
				$target = $folder->get(self::ATTACH_SUBFOLDER);
			}

			if ($target === null) {
				$target = $folder->newFolder(self::ATTACH_SUBFOLDER);
			}

			if (($target instanceof Folder) === false) {
				// A non-folder node already occupies that path — should
				// never happen for a name this class alone manages, but
				// fail safe rather than fatal.
				$this->logger->error('Buildiq: DocumentGenerationService attach target "' . self::ATTACH_SUBFOLDER . '" is not a folder.');
				return null;
			}

			$path = $this->uniqueChildName(folder: $target, filename: $filename);
			$file = $target->newFile($path, $body);

			return (string)$file->getId();
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: DocumentGenerationService attach-to-Files failed: ' . $e->getMessage(), ['exception' => $e]);
			return null;
		}//end try

	}//end attachToFiles()

	/**
	 * Avoid clobbering an existing file of the same name (unlikely but
	 * possible on a fast-repeating trigger) by suffixing `-2`, `-3`, ….
	 *
	 * @param Folder $folder The parent folder.
	 * @param string $filename The desired filename.
	 *
	 * @return string
	 */
	private function uniqueChildName(Folder $folder, string $filename): string {
		if ($folder->nodeExists($filename) === false) {
			return $filename;
		}

		$dot = strrpos($filename, '.');
		$base = $filename;
		$ext = '';
		if ($dot !== false) {
			$base = substr($filename, 0, $dot);
			$ext = substr($filename, $dot);
		}

		$seq = 2;
		while ($folder->nodeExists($base . '-' . $seq . $ext) === true) {
			$seq++;
		}

		return $base . '-' . $seq . $ext;
	}//end uniqueChildName()

	/**
	 * `download-link` output mode — write the returned bytes to Buildiq's
	 * OWN app-private storage (never the user's Files tree) behind a random
	 * token, with a metadata sidecar carrying the ~24h expiry
	 * ({@see self::DOWNLOAD_LINK_TTL_SECONDS}) served by
	 * `GeneratedDocumentController`.
	 *
	 * @param string $filename The download filename.
	 * @param string $body The generated document bytes.
	 * @param string $contentType The response's content type.
	 *
	 * @return string|null The signed download URL, or null on failure.
	 *
	 * @spec openspec/changes/archive/2026-07-24-automation-document-action/tasks.md#2.2
	 */
	public function writeDownloadLink(string $filename, string $body, string $contentType): ?string {
		$root = $this->downloadLinkRoot();
		if ($root === null) {
			return null;
		}

		$token = bin2hex(random_bytes(24));

		try {
			$tokenFolder = $root->newFolder($token);
			$tokenFolder->newFile('document', $body);
			$tokenFolder->newFile(
				'meta.json',
				json_encode(
					[
						'filename' => $filename,
						'contentType' => $contentType,
						'expiresAt' => (time() + self::DOWNLOAD_LINK_TTL_SECONDS),
					],
					JSON_THROW_ON_ERROR
				)
			);
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: DocumentGenerationService could not persist the download-link artifact: ' . $e->getMessage());
			return null;
		}

		return $this->urlGenerator->linkToRouteAbsolute(
			'buildiq.generatedDocument.download',
			['token' => $token]
		);

	}//end writeDownloadLink()

	/**
	 * The app-data folder the download links are written under, created on
	 * first use.
	 *
	 * @return ISimpleFolder|null The folder, or null (logged) when app-data storage cannot be opened.
	 */
	private function downloadLinkRoot(): ?ISimpleFolder {
		try {
			$appData = $this->appDataFactory->get('buildiq');
			try {
				return $appData->getFolder(self::APPDATA_FOLDER);
			} catch (Throwable $e) {
				return $appData->newFolder(self::APPDATA_FOLDER);
			}
		} catch (Throwable $e) {
			$this->logger->error('Buildiq: DocumentGenerationService could not open app-data storage: ' . $e->getMessage());
			return null;
		}
	}//end downloadLinkRoot()
}//end class
