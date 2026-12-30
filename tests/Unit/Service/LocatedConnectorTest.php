<?php

/**
 * LocatedConnector unit test.
 *
 * A located connector dedupes on its kind and its own identity, never on the raw
 * reference an application wrote; a reference built from a declared binding keeps
 * the binding and reads a missing kind or uuid as empty.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/github-app-repo-format/spec.md#requirement-connectors-are-declared-explicitly-never-inferred
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ConnectorReference;
use OCA\Buildiq\Service\LocatedConnector;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins the dedupe key of a located connector and the reference a binding makes.
 */
#[CoversClass(LocatedConnector::class)]
#[CoversClass(ConnectorReference::class)]
class LocatedConnectorTest extends TestCase
{
    /**
     * The key is the kind and the object's own identity, not the authored reference.
     *
     * @return void
     */
    public function testTheKeyIsTheKindAndTheObjectsOwnIdentity(): void
    {
        $bySlug = new LocatedConnector(
            reference: new ConnectorReference(kind: 'source', uuid: 'crm-slug'),
            object: ['name' => 'CRM'],
            identity: '7f3c0000-0000-4000-8000-000000000001'
        );
        $byUuid = new LocatedConnector(
            reference: new ConnectorReference(kind: 'source', uuid: '7f3c0000-0000-4000-8000-000000000001'),
            object: ['name' => 'CRM'],
            identity: '7f3c0000-0000-4000-8000-000000000001'
        );

        $this->assertSame(expected: 'source/7f3c0000-0000-4000-8000-000000000001', actual: $bySlug->key());
        $this->assertSame(expected: $bySlug->key(), actual: $byUuid->key());
    }//end testTheKeyIsTheKindAndTheObjectsOwnIdentity()

    /**
     * The same identity under another kind is another connector.
     *
     * @return void
     */
    public function testTheSameIdentityUnderAnotherKindHasAnotherKey(): void
    {
        $source = new LocatedConnector(reference: new ConnectorReference(kind: 'source', uuid: 'a'), object: [], identity: 'abc');
        $mapping = new LocatedConnector(reference: new ConnectorReference(kind: 'mapping', uuid: 'a'), object: [], identity: 'abc');

        $this->assertNotSame(expected: $source->key(), actual: $mapping->key());
    }//end testTheSameIdentityUnderAnotherKindHasAnotherKey()

    /**
     * A binding makes a reference that keeps the binding whole.
     *
     * @return void
     */
    public function testABindingMakesAReferenceThatKeepsTheBinding(): void
    {
        $binding   = ['kind' => 'endpoint', 'uuid' => 'orders', 'enabled' => true];
        $reference = ConnectorReference::fromBinding(binding: $binding);

        $this->assertSame(expected: 'endpoint', actual: $reference->kind);
        $this->assertSame(expected: 'orders', actual: $reference->uuid);
        $this->assertSame(expected: $binding, actual: $reference->binding);
    }//end testABindingMakesAReferenceThatKeepsTheBinding()

    /**
     * A binding without a kind or a uuid reads them as empty strings.
     *
     * @return void
     */
    public function testABindingWithoutKindOrUuidReadsAsEmpty(): void
    {
        $reference = ConnectorReference::fromBinding(binding: ['uuid' => 12]);

        $this->assertSame(expected: '', actual: $reference->kind);
        $this->assertSame(expected: '12', actual: $reference->uuid);
        $this->assertSame(expected: ConnectorReference::fromBinding(binding: [])->uuid, actual: '');
    }//end testABindingWithoutKindOrUuidReadsAsEmpty()
}//end class
