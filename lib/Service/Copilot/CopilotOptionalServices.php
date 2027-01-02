<?php

/**
 * The copilot's optional collaborators.
 *
 * @category Service
 * @package  OCA\Buildiq\Service\Copilot
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service\Copilot;

use OCA\OpenRegister\Db\AuditTrailMapper;

/**
 * Groups the copilot's optional collaborators; each is built or skipped when null.
 */
final readonly class CopilotOptionalServices {

	/**
	 * Constructor.
	 *
	 * @param AuditTrailMapper|null     $auditTrailMapper Optional OR audit-trail writer for admin-bypass parity (L2).
	 * @param CopilotTextTask|null      $textTask         The text-to-text task seam; built from the container and logger when not given.
	 * @param CopilotDocumentReader|null $documentReader  Reads a picked requirements document as the user.
	 * @param AgentKnowledgeReader|null $knowledgeReader  Reads an agent's knowledge files; built from the container and logger when not given.
	 */
	public function __construct(
		public ?AuditTrailMapper $auditTrailMapper = null,
		public ?CopilotTextTask $textTask = null,
		public ?CopilotDocumentReader $documentReader = null,
		public ?AgentKnowledgeReader $knowledgeReader = null,
	) {
	}//end __construct()
}//end class
