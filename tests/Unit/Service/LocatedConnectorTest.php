<?php

/**
 * LocatedConnector unit test.
 *
 * A located connector is keyed by its kind and identity, the key the export
 * and import runs use to match a connector across instances.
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
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ConnectorReference;
use OCA\Buildiq\Service\LocatedConnector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocatedConnector::class)]
#[UsesClass(ConnectorReference::class)]
final class LocatedConnectorTest extends TestCase {

	/**
	 * The key is the reference's kind and the connector's identity, so equal identities of different kinds stay apart.
	 *
	 * @return void
	 */
	public function testKeyJoinsKindAndIdentity(): void {
		$source = new LocatedConnector(
			reference: new ConnectorReference(kind: 'source', uuid: 'u1'),
			object: ['name' => 'CRM'],
			identity: 'crm-api'
		);
		$mapping = new LocatedConnector(
			reference: new ConnectorReference(kind: 'mapping', uuid: 'u2'),
			object: [],
			identity: 'crm-api'
		);

		$this->assertSame('source/crm-api', $source->key());
		$this->assertSame('mapping/crm-api', $mapping->key());
		$this->assertSame(['name' => 'CRM'], $source->object);
	}//end testKeyJoinsKindAndIdentity()
}//end class
