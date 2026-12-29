<?php

/**
 * Tests for ContractBindings: every contract is aliased to a class that implements it.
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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Service;

use OCA\Buildiq\Service\ContractBindings;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins that the contract aliases are registered once each and resolve to a
 * real implementation of the contract they stand for.
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
#[CoversClass(ContractBindings::class)]
class ContractBindingsTest extends TestCase
{
    /**
     * Run the bindings against a recording context.
     *
     * @return array<int, array{0: string, 1: string}> Alias calls in order
     */
    private function recordAliases(): array
    {
        $calls = [];
        $context = $this->createMock(originalClassName: IRegistrationContext::class);
        $context->method('registerServiceAlias')->willReturnCallback(
            function (string $alias, string $target) use (&$calls, $context) {
                $calls[] = [$alias, $target];
                return $context;
            }
        );

        (new ContractBindings())->register($context);

        return $calls;
    }

    /**
     * Every alias targets a class that implements the aliased contract.
     *
     * @return void
     */
    public function testEveryAliasTargetImplementsItsContract(): void
    {
        $calls = $this->recordAliases();
        $this->assertNotEmpty(actual: $calls);

        foreach ($calls as [$alias, $target]) {
            $this->assertTrue(condition: interface_exists($alias), message: $alias.' is not a contract');
            $this->assertTrue(condition: class_exists($target), message: $target.' does not exist');
            $this->assertTrue(
                condition: is_subclass_of($target, $alias),
                message: $target.' does not implement '.$alias
            );
        }
    }

    /**
     * A contract is aliased once; a duplicate would silently replace the first.
     *
     * @return void
     */
    public function testNoContractIsAliasedTwice(): void
    {
        $aliases = array_column($this->recordAliases(), 0);

        $this->assertSame(
            expected: array_values(array_unique($aliases)),
            actual: $aliases
        );
    }
}
