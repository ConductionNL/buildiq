<?php

/**
 * Tests for RuleDecisionNodes: the decision-table and write nodes, and every refusal.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Service\Automation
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

namespace OCA\Buildiq\Tests\Unit\Service\Automation;

use OCA\Buildiq\Exception\UnsupportedAutomationCombinationException;
use OCA\Buildiq\Service\Automation\AutomationFlowBuilder;
use OCA\Buildiq\Service\Automation\RuleDecisionNodes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins the nodes a rule decision compiles to and the messages it refuses with.
 */
#[CoversClass(RuleDecisionNodes::class)]
#[UsesClass(UnsupportedAutomationCombinationException::class)]
#[UsesClass(AutomationFlowBuilder::class)]
final class RuleDecisionNodesCoverageTest extends TestCase
{
    private const RULE_SETS = [
        'fee'    => ['ruleType' => 'decision-table', 'tableRef' => 'tbl-fee', 'outputs' => ['amount']],
        'multi'  => ['ruleType' => 'decision-table', 'tableRef' => 'tbl-multi', 'outputs' => ['a', 'b']],
        'ca'     => ['ruleType' => 'condition-action', 'tableRef' => 'x'],
        'notbl'  => ['ruleType' => 'decision-table'],
        'scalar' => 'nope',
    ];

    /**
     * A single-output table maps its output to outputField; inputs and fields are sorted.
     *
     * @return void
     */
    public function testBuildWithOutputField(): void
    {
        $nodes = (new RuleDecisionNodes(register: 'reg', schema: 'permit', ruleSets: self::RULE_SETS))->build(
            action: ['ruleSetSlug' => ' fee ', 'outputField' => ' fee ', 'inputMapping' => ['z' => 'zone', 'a' => 1]],
            index: 2
        );

        self::assertSame(
            [
                [
                    'id' => 'step-3',
                    'type' => 'openregister.decision-table',
                    'config' => ['tableRef' => 'tbl-fee', 'inputMapping' => ['a' => '1', 'z' => 'zone'], 'outputMapping' => ['amount' => 'fee']],
                ],
                [
                    'id' => 'step-3-write',
                    'type' => 'openregister.object-write',
                    'config' => [
                        'register' => 'reg',
                        'schema' => 'permit',
                        'operation' => 'update',
                        'match' => ['uuid' => AutomationFlowBuilder::RECORD_ID],
                        'fields' => ['fee' => '{{fee}}'],
                    ],
                ],
            ],
            $nodes
        );
    }

    /**
     * An explicit outputMapping wins, empties dropped, sorted; write fields follow it.
     *
     * @return void
     */
    public function testBuildWithExplicitOutputMapping(): void
    {
        $nodes = (new RuleDecisionNodes(register: 'reg', schema: 'permit', ruleSets: self::RULE_SETS))->build(
            action: ['ruleSetSlug' => 'multi', 'outputMapping' => ['b' => 'beta', 'a' => 'alpha', 'c' => '']],
            index: 0
        );

        self::assertSame(['a' => 'alpha', 'b' => 'beta'], $nodes[0]['config']['outputMapping']);
        self::assertSame([], $nodes[0]['config']['inputMapping']);
        self::assertSame(['alpha' => '{{alpha}}', 'beta' => '{{beta}}'], $nodes[1]['config']['fields']);
        self::assertSame('step-1-write', $nodes[1]['id']);
    }

    /**
     * Every refusal and its message.
     *
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function refusals(): array
    {
        return [
            'no slug'          => ['permit', [], 'Pick a rule set for the rule decision step.'],
            'unknown slug'     => ['permit', ['ruleSetSlug' => 'gone'], 'Pick a rule set for the rule decision step.'],
            'non-array set'    => ['permit', ['ruleSetSlug' => 'scalar'], 'Pick a rule set for the rule decision step.'],
            'condition-action' => ['permit', ['ruleSetSlug' => 'ca'], 'The rule set "ca" is not a decision table; a step can only decide with a decision table.'],
            'no table'         => ['permit', ['ruleSetSlug' => 'notbl'], 'The rule set "notbl" has no decision table to run.'],
            'no schema'        => ['', ['ruleSetSlug' => 'fee', 'outputField' => 'fee'], 'A rule decision writes onto the record that started the automation, so its trigger must name a schema.'],
            'no output field'  => ['permit', ['ruleSetSlug' => 'fee', 'outputField' => '  '], 'Pick the field the rule decision is written to.'],
            'many outputs'     => ['permit', ['ruleSetSlug' => 'multi', 'outputField' => 'x'], 'The rule set "multi" decides 2 outputs; say which field each one is written to.'],
        ];
    }

    /**
     * Each invalid combination is refused with its message.
     *
     * @param string               $schema  The trigger schema.
     * @param array<string, mixed> $action  The action.
     * @param string               $message The expected message.
     *
     * @return void
     */
    #[DataProvider('refusals')]
    public function testRefusals(string $schema, array $action, string $message): void
    {
        $this->expectException(UnsupportedAutomationCombinationException::class);
        $this->expectExceptionMessage($message);

        (new RuleDecisionNodes(register: 'reg', schema: $schema, ruleSets: self::RULE_SETS))->build(action: $action, index: 0);
    }
}
