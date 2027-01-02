<?php

/**
 * Buildiq ConnectorReference unit tests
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
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ConnectorReference;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A declared connector binding is read into its kind and identifier.
 *
 * @spec openspec/specs/github-app-repo-format/spec.md#requirement-connectors-are-declared-explicitly-never-inferred
 */
#[CoversClass(ConnectorReference::class)]
final class ConnectorReferenceTest extends TestCase {

	/**
	 * A binding with a kind and a uuid keeps both, and the binding itself.
	 *
	 * @return void
	 */
	public function testABindingIsReadIntoKindAndUuid(): void {
		$binding   = ['kind' => 'source', 'uuid' => 'c0ffee00-0000-4000-8000-000000000001', 'label' => 'Invoices'];
		$reference = ConnectorReference::fromBinding(binding: $binding);

		$this->assertSame(expected: 'source', actual: $reference->kind);
		$this->assertSame(expected: 'c0ffee00-0000-4000-8000-000000000001', actual: $reference->uuid);
		$this->assertSame(expected: $binding, actual: $reference->binding);
	}//end testABindingIsReadIntoKindAndUuid()

	/**
	 * A binding that names neither reads as empty strings, never as null.
	 *
	 * @return void
	 */
	public function testAMissingKindAndUuidReadAsEmptyStrings(): void {
		$reference = ConnectorReference::fromBinding(binding: ['label' => 'Nothing declared']);

		$this->assertSame(expected: '', actual: $reference->kind);
		$this->assertSame(expected: '', actual: $reference->uuid);
		$this->assertSame(expected: ['label' => 'Nothing declared'], actual: $reference->binding);
	}//end testAMissingKindAndUuidReadAsEmptyStrings()

	/**
	 * A numeric identifier is carried as its string form.
	 *
	 * @return void
	 */
	public function testANumericIdentifierIsCastToAString(): void {
		$reference = ConnectorReference::fromBinding(binding: ['kind' => 'endpoint', 'uuid' => 42]);

		$this->assertSame(expected: 'endpoint', actual: $reference->kind);
		$this->assertSame(expected: '42', actual: $reference->uuid);
	}//end testANumericIdentifierIsCastToAString()

	/**
	 * Built directly, the reference has an empty binding by default.
	 *
	 * @return void
	 */
	public function testBuiltDirectlyTheBindingDefaultsToEmpty(): void {
		$reference = new ConnectorReference(kind: 'source', uuid: 'abc');

		$this->assertSame(expected: [], actual: $reference->binding);
	}//end testBuiltDirectlyTheBindingDefaultsToEmpty()
}//end class
