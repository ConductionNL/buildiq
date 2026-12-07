<?php

/**
 * Tests for ReleaseOverride: parsing the request and refusing a non-owner or reasonless override.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Support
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

namespace OCA\Buildiq\Tests\Unit\Support;

use OCA\Buildiq\Exception\ReleaseOverrideRefusedException;
use OCA\Buildiq\Support\ReleaseOverride;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * Pins how a release override is read from a request and when it is refused.
 */
#[CoversClass(ReleaseOverride::class)]
#[UsesClass(ReleaseOverrideRefusedException::class)]
final class ReleaseOverrideCoverageTest extends TestCase
{
    /**
     * Absent values ask for no override.
     *
     * @return void
     */
    public function testNoOverride(): void
    {
        self::assertNull(ReleaseOverride::fromRequest(param: null, userId: 'u', byOwner: true));
        self::assertNull(ReleaseOverride::fromRequest(param: false, userId: 'u', byOwner: true));
        self::assertNull(ReleaseOverride::fromRequest(param: '', userId: 'u', byOwner: true));
    }

    /**
     * An object, a string and a bare `true` each ask for an override.
     *
     * @return void
     */
    public function testOverrideShapes(): void
    {
        $fromArray = ReleaseOverride::fromRequest(param: ['reason' => '  known flake '], userId: 'olaf', byOwner: true);
        self::assertSame(['known flake', 'olaf', true], [$fromArray->reason, $fromArray->userId, $fromArray->byOwner]);

        $emptyArray = ReleaseOverride::fromRequest(param: [], userId: 'olaf', byOwner: false);
        self::assertSame(['', false], [$emptyArray->reason, $emptyArray->byOwner]);

        $fromString = ReleaseOverride::fromRequest(param: ' hotfix ', userId: 'sanne', byOwner: false);
        self::assertSame(['hotfix', 'sanne', false], [$fromString->reason, $fromString->userId, $fromString->byOwner]);

        $fromTrue = ReleaseOverride::fromRequest(param: true, userId: 'sanne', byOwner: true);
        self::assertSame('', $fromTrue->reason);
    }

    /**
     * An owner with a reason may release.
     *
     * @return void
     */
    public function testOwnerWithReasonMayRelease(): void
    {
        (new ReleaseOverride(reason: 'flaky', userId: 'olaf', byOwner: true))->assertMayRelease();
        $this->addToAssertionCount(1);
    }

    /**
     * A non-owner is refused, even with a reason.
     *
     * @return void
     */
    public function testNonOwnerIsRefused(): void
    {
        try {
            (new ReleaseOverride(reason: 'flaky', userId: 'mallory', byOwner: false))->assertMayRelease();
            self::fail('Expected a refusal.');
        } catch (ReleaseOverrideRefusedException $e) {
            self::assertSame(ReleaseOverrideRefusedException::NOT_OWNER, $e->getErrorCode());
            self::assertSame('Only an owner of the app may release past failing tests.', $e->getMessage());
        }
    }

    /**
     * An owner without a (non-blank) reason is refused.
     *
     * @return void
     */
    public function testOwnerWithoutReasonIsRefused(): void
    {
        try {
            (new ReleaseOverride(reason: '   ', userId: 'olaf', byOwner: true))->assertMayRelease();
            self::fail('Expected a refusal.');
        } catch (ReleaseOverrideRefusedException $e) {
            self::assertSame(ReleaseOverrideRefusedException::REASON_REQUIRED, $e->getErrorCode());
            self::assertSame('Releasing past failing tests needs a reason.', $e->getMessage());
        }
    }
}
