<?php

/**
 * Buildiq store catalogue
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Kernel\AppIdentity;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCA\OpenRegister\AppHost\Service\StoreDescriptor;
use OCA\OpenRegister\AppHost\Service\StoreListing;
use OCP\IAppConfig;

/**
 * Describes buildiq's remote template store and shapes its search answers.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 * @author   Conduction Development Team <dev@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://conduction.nl
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */
final class StoreCatalogue {

	/**
	 * The template fields a store card shows, by card slot.
	 */
	private const CARD_FIELDS = [
		'slug' => 'slug',
		'title' => 'title',
		'description' => 'description',
		'useCase' => 'useCase',
		'category' => 'category',
		'version' => 'version',
		'screenshotUrl' => 'screenshotUrl',
	];

	/**
	 * Constructor.
	 *
	 * @param IAppConfig|null $appConfig Reads the catalogue address, for its host name only.
	 */
	public function __construct(
		private readonly ?IAppConfig $appConfig = null,
	) {
	}//end __construct()

	/**
	 * Buildiq's store parameters: `application-template` objects in the
	 * `buildiq` register of the configured remote catalogue.
	 *
	 * OpenRegister builds a descriptor from its read side, a StoreListing
	 * (openregister 793afd3d). The flat constructor it replaced made every
	 * search fail with "Unknown named parameter $appId", so the App store
	 * showed the unreachable state against any catalogue.
	 *
	 * @return StoreDescriptor
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function descriptor(): StoreDescriptor {
		return new StoreDescriptor(
			listing: new StoreListing(
				appId: AppIdentity::APP_ID,
				schema: 'application-template',
				defaultRegister: 'buildiq',
				cardFields: self::CARD_FIELDS
			)
		);
	}//end descriptor()

	/**
	 * The host name of the configured catalogue, for the section's lead line.
	 *
	 * Only the host: never the scheme, path, query or token of `registry_url`
	 * (design D5). Empty when no address is configured or it has no host.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-11-24-reuse-remote-store-section/specs/template-catalogue-ui/spec.md#requirement-the-app-store-shows-the-shared-catalogue-as-a-section-req-bqrs-001
	 */
	public function catalogueHost(): string {
		$url = trim((string)$this->appConfig?->getValueString(AppIdentity::APP_ID, 'registry_url', ''));
		$host = parse_url($url, PHP_URL_HOST);
		if (is_string($host) === false) {
			return '';
		}

		return $host;
	}//end catalogueHost()

	/**
	 * The search response body: outcome and cards, plus the catalogue host unless
	 * no catalogue is configured.
	 *
	 * @param array<string, mixed> $result The store service's search result.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function searchData(array $result): array {
		$data = ['outcome' => $result['outcome'], 'cards' => $result['cards']];
		if ($result['outcome'] !== GenericStoreService::OUTCOME_NOT_CONFIGURED) {
			$data['source'] = $this->catalogueHost();
		}

		return $data;
	}//end searchData()

	/**
	 * The search answer when the catalogue could not be reached: no cards, and
	 * the unreachable outcome so the section shows its notice.
	 *
	 * @return array{outcome: string, cards: array<int, mixed>, source: string}
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function unreachableData(): array {
		return ['outcome' => GenericStoreService::OUTCOME_UNREACHABLE, 'cards' => [], 'source' => $this->catalogueHost()];
	}//end unreachableData()

	/**
	 * The outcome a publish carries when the item cannot be published.
	 *
	 * @return string
	 *
	 * @spec openspec/specs/openbuild-remote-template-store/spec.md
	 */
	public function notPublishableOutcome(): string {
		return GenericStoreService::OUTCOME_NOT_PUBLISHABLE;
	}//end notPublishableOutcome()
}//end class
