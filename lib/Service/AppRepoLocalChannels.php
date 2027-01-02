<?php

/**
 * Buildiq app repo local channels.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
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
 * @spec openspec/changes/archive/2026-11-21-github-app-repo-format/specs/github-app-repo-format/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;

/**
 * Collects the channels of an app repo that come from the app's own registers: companion schemas, data registers
 * and automations. Each channel is sorted by key.
 *
 * @spec openspec/specs/github-app-repo-format/spec.md#requirement-canonical-github-repo-layout-for-an-buildiq-app
 */
class AppRepoLocalChannels {
	/**
	 * @param RegisterMapper               $registerMapper Resolves the app's per-app register by slug.
	 * @param SchemaMapper                 $schemaMapper   Resolves companion schema definitions by id.
	 * @param LoggerInterface              $logger         Logger.
	 * @param RegisterSlugResolverInterface $slugResolver  Which slug the connector register answers to on this install.
	 * @param AppRepoPayloadSafety         $payloadSafety  Path-safety and secret-redaction primitives.
	 * @param ObjectServiceInterface|null  $objectService  Reads automation objects; absent degrades automations to none.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
		private readonly RegisterSlugResolverInterface $slugResolver,
		private readonly AppRepoPayloadSafety $payloadSafety,
		private readonly ?ObjectServiceInterface $objectService = null,
	) {
	}//end __construct()

	/**
	 * Collect the companion schemas, data registers and automations of an application.
	 *
	 * @param array<string,mixed> $application     The Application object.
	 * @param string              $slug            The Application slug.
	 * @param string              $versionRegister The register the published version names.
	 *
	 * @spec openspec/specs/github-app-repo-format/spec.md#requirement-canonical-github-repo-layout-for-an-buildiq-app
	 *
	 * @return array{companions: array<string,mixed>, dataRegisters: array<string,mixed>, automations: array<string,mixed>}
	 */
	public function collect(array $application, string $slug, string $versionRegister=''): array {
		$registers = new DataRegisterChannelCollector(
			registerMapper: $this->registerMapper,
			schemaMapper: $this->schemaMapper,
			logger: $this->logger,
			payloadSafety: $this->payloadSafety,
		);
		$automationCollector = new AutomationChannelCollector(
			logger: $this->logger,
			slugResolver: $this->slugResolver,
			objectService: $this->objectService,
			payloadSafety: $this->payloadSafety,
		);

		$companions = $registers->companionSchemas(slug: $slug, versionRegister: $versionRegister);
		$dataRegisters = $registers->collectDataRegisters(application: $application);
		$automations = $automationCollector->collect(slug: $slug);
		ksort($companions);
		ksort($dataRegisters);
		ksort($automations);

		return [
			'companions' => $companions,
			'dataRegisters' => $dataRegisters,
			'automations' => $automations,
		];
	}//end collect()
}//end class
