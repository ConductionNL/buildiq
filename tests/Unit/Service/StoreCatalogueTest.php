<?php

/**
 * Unit tests for StoreCatalogue.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/openbuild-remote-template-store/spec.md
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\StoreCatalogue;
use OCA\OpenRegister\AppHost\Service\GenericStoreService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The shape of the template store's search answers.
 */
#[CoversClass(StoreCatalogue::class)]
final class StoreCatalogueTest extends TestCase {

	/**
	 * A catalogue whose configured registry address is the given one.
	 *
	 * @param string $url The registry address.
	 *
	 * @return StoreCatalogue
	 */
	private function catalogue(string $url): StoreCatalogue {
		$config = $this->createMock(originalClassName: IAppConfig::class);
		$config->method('getValueString')->willReturn($url);

		return new StoreCatalogue(appConfig: $config);
	}//end catalogue()

	/**
	 * Only the host of the registry address is exposed, and an address without one gives an empty source.
	 *
	 * @return void
	 */
	public function testCatalogueHostIsTheHostOnly(): void {
		self::assertSame('store.example.nl', $this->catalogue(url: ' https://store.example.nl/api?token=secret ')->catalogueHost());
		self::assertSame('', $this->catalogue(url: 'not a url')->catalogueHost());
		self::assertSame('', (new StoreCatalogue())->catalogueHost());
	}//end testCatalogueHostIsTheHostOnly()

	/**
	 * A search answer names its source unless no catalogue is configured.
	 *
	 * @return void
	 */
	public function testSearchDataNamesTheSourceUnlessNotConfigured(): void {
		$catalogue = $this->catalogue(url: 'https://store.example.nl/x');

		self::assertSame(
			['outcome' => GenericStoreService::OUTCOME_OK, 'cards' => [['slug' => 'a']], 'source' => 'store.example.nl'],
			$catalogue->searchData(result: ['outcome' => GenericStoreService::OUTCOME_OK, 'cards' => [['slug' => 'a']]])
		);
		self::assertSame(
			['outcome' => GenericStoreService::OUTCOME_NOT_CONFIGURED, 'cards' => []],
			$catalogue->searchData(result: ['outcome' => GenericStoreService::OUTCOME_NOT_CONFIGURED, 'cards' => []])
		);
	}//end testSearchDataNamesTheSourceUnlessNotConfigured()

	/**
	 * An unreachable catalogue answers with no cards and its host.
	 *
	 * @return void
	 */
	public function testUnreachableDataHasNoCards(): void {
		self::assertSame(
			['outcome' => GenericStoreService::OUTCOME_UNREACHABLE, 'cards' => [], 'source' => 'store.example.nl'],
			$this->catalogue(url: 'https://store.example.nl')->unreachableData()
		);
	}//end testUnreachableDataHasNoCards()

	/**
	 * The descriptor lists buildiq's template cards from the buildiq register, and the not-publishable outcome is the store's.
	 *
	 * @return void
	 */
	public function testDescriptorAndRefusalOutcome(): void {
		$catalogue = new StoreCatalogue();

		self::assertSame('application-template', $catalogue->descriptor()->listing->schema);
		self::assertSame('buildiq', $catalogue->descriptor()->listing->defaultRegister);
		self::assertSame(GenericStoreService::OUTCOME_NOT_PUBLISHABLE, $catalogue->notPublishableOutcome());
	}//end testDescriptorAndRefusalOutcome()
}//end class
