<?php

/**
 * Tests for AgentPlanSteps: step validation, normalisation and matching.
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

use OCA\Buildiq\Service\AgentPlanSteps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins the pure step logic of an agent plan.
 */
#[CoversClass(AgentPlanSteps::class)]
final class AgentPlanStepsCoverageTest extends TestCase
{
    /**
     * Steps are stored as tool plus arguments, without the planId.
     *
     * @return void
     */
    public function testNormalisedStepsDropsPlanIdAndExtraKeys(): void
    {
        $steps = [
            ['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'my-app', 'planId' => 'p1', 'x' => 1], 'note' => 'drop'],
            ['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'my-app']],
        ];

        self::assertSame(
            [
                ['tool' => 'buildiq.upsertPage', 'arguments' => ['appSlug' => 'my-app', 'x' => 1]],
                ['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'my-app']],
            ],
            AgentPlanSteps::normalisedSteps(steps: $steps)
        );
        self::assertSame([], AgentPlanSteps::normalisedSteps(steps: []));
    }

    /**
     * The call key ignores key order in nested objects but keeps list order.
     *
     * @return void
     */
    public function testCallKeyIsKeyOrderIndependent(): void
    {
        $a = AgentPlanSteps::callKey(toolId: 'buildiq.upsertSchema', arguments: ['b' => ['z' => 1, 'a' => 2], 'a' => [3, 1]]);
        $b = AgentPlanSteps::callKey(toolId: 'buildiq.upsertSchema', arguments: ['a' => [3, 1], 'b' => ['a' => 2, 'z' => 1]]);
        $c = AgentPlanSteps::callKey(toolId: 'buildiq.upsertSchema', arguments: ['a' => [1, 3], 'b' => ['a' => 2, 'z' => 1]]);

        self::assertSame($a, $b);
        self::assertNotSame($a, $c);
        self::assertSame("buildiq.upsertSchema\0" . '{"a":[3,1],"b":{"a":2,"z":1}}', $a);
        self::assertSame('"a/é"', AgentPlanSteps::canonical(value: 'a/é'));
        self::assertSame('5', AgentPlanSteps::canonical(value: 5));
    }

    /**
     * A valid plan yields no error.
     *
     * @return void
     */
    public function testStepsErrorAcceptsValidPlan(): void
    {
        $steps = [
            ['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'my-app']],
            ['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'my-app']],
        ];
        self::assertNull(AgentPlanSteps::stepsError(appSlug: 'my-app', steps: $steps));
    }

    /**
     * A non-kebab slug is refused before the steps are looked at.
     *
     * @return void
     */
    public function testStepsErrorRefusesBadSlug(): void
    {
        self::assertSame('appSlug must be a kebab-case app slug.', AgentPlanSteps::stepsError(appSlug: 'My_App', steps: []));
        self::assertSame('appSlug must be a kebab-case app slug.', AgentPlanSteps::stepsError(appSlug: 'a', steps: []));
    }

    /**
     * Empty, too long or keyed step lists are refused.
     *
     * @return void
     */
    public function testStepsErrorRefusesBadShape(): void
    {
        $msg = 'A plan holds 1 to 50 steps.';
        $one = ['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'my-app']];
        self::assertSame($msg, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: []));
        self::assertSame($msg, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: array_fill(0, 51, $one)));
        self::assertNull(AgentPlanSteps::stepsError(appSlug: 'my-app', steps: array_fill(0, 50, $one)));
        self::assertSame($msg, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: ['a' => $one]));
    }

    /**
     * A step that is not a write call names its index and the allowed tools.
     *
     * @return void
     */
    public function testStepsErrorRefusesNonWriteSteps(): void
    {
        $good = ['tool' => 'buildiq.addWidget', 'arguments' => ['appSlug' => 'my-app']];
        $expected = 'Step 1 must be {tool, arguments} with tool one of: ' . implode(', ', AgentPlanSteps::WRITE_TOOLS) . '.';

        self::assertSame($expected, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: [$good, 'not-an-array']));
        self::assertSame($expected, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: [$good, ['tool' => 'buildiq.listApps', 'arguments' => []]]));
        self::assertSame($expected, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: [$good, ['tool' => 'buildiq.addWidget', 'arguments' => 'x']]));
        self::assertSame($expected, AgentPlanSteps::stepsError(appSlug: 'my-app', steps: [$good, ['tool' => 7, 'arguments' => []]]));
    }

    /**
     * A step targeting another app is refused.
     *
     * @return void
     */
    public function testStepsErrorRefusesOtherApp(): void
    {
        $steps = [['tool' => 'buildiq.createApp', 'arguments' => ['slug' => 'other-app', 'appSlug' => 'my-app']]];
        self::assertSame('Step 0 targets another app than my-app.', AgentPlanSteps::stepsError(appSlug: 'my-app', steps: $steps));
    }

    /**
     * createApp names its app `slug`, the others `appSlug`.
     *
     * @return void
     */
    public function testTargetApp(): void
    {
        self::assertSame('a-b', AgentPlanSteps::targetApp(toolId: 'buildiq.createApp', arguments: ['slug' => 'a-b', 'appSlug' => 'x']));
        self::assertSame('x', AgentPlanSteps::targetApp(toolId: 'buildiq.upsertPage', arguments: ['slug' => 'a-b', 'appSlug' => 'x']));
        self::assertSame('', AgentPlanSteps::targetApp(toolId: 'buildiq.upsertPage', arguments: []));
    }

    /**
     * The first unused step equal to the call matches; used or malformed steps are skipped.
     *
     * @return void
     */
    public function testMatchingStep(): void
    {
        $args = ['appSlug' => 'my-app', 'name' => 'n'];
        $data = [
            'steps' => [
                0 => ['tool' => 'buildiq.upsertPage', 'arguments' => $args],
                1 => 'garbage',
                2 => ['arguments' => $args],
                3 => ['tool' => 'buildiq.upsertPage', 'arguments' => ['name' => 'n', 'appSlug' => 'my-app']],
                4 => ['tool' => 'buildiq.upsertPage'],
            ],
            'usedSteps' => ['0'],
        ];
        $wanted = AgentPlanSteps::callKey(toolId: 'buildiq.upsertPage', arguments: $args);

        self::assertSame(3, AgentPlanSteps::matchingStep(data: $data, wanted: $wanted));

        $data['usedSteps'] = [0, 3];
        self::assertNull(AgentPlanSteps::matchingStep(data: $data, wanted: $wanted));

        self::assertSame(4, AgentPlanSteps::matchingStep(data: $data, wanted: AgentPlanSteps::callKey(toolId: 'buildiq.upsertPage', arguments: [])));
        self::assertNull(AgentPlanSteps::matchingStep(data: [], wanted: $wanted));
    }

    /**
     * Only the listed builder tools write.
     *
     * @return void
     */
    public function testIsWriteTool(): void
    {
        self::assertTrue(AgentPlanSteps::isWriteTool(toolId: 'buildiq.promoteVersion'));
        self::assertFalse(AgentPlanSteps::isWriteTool(toolId: 'buildiq.listApps'));
    }
}
