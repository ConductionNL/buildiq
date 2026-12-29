<?php

/**
 * Tests for HelperFactory: each call builds a fresh helper of the contract's type.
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

use OCA\Buildiq\Kernel\Contracts\AppTemplateCaptureInterface;
use OCA\Buildiq\Kernel\Contracts\CompanionSchemaCollectorInterface;
use OCA\Buildiq\Kernel\Contracts\RegistrationFormPresenterInterface;
use OCA\Buildiq\Kernel\Contracts\SyncRequestParamsInterface;
use OCA\Buildiq\Service\AppTemplateCapture;
use OCA\Buildiq\Service\CompanionSchemaCollector;
use OCA\Buildiq\Service\GitHub\SyncRequestParams;
use OCA\Buildiq\Service\HelperFactory;
use OCA\Buildiq\Service\RegistrationFormPresenter;
use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\SchemaMapper;
use OCP\IRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Pins that every factory method answers its contract with the matching
 * implementation, and that two calls never share an instance.
 *
 * @spec openspec/specs/app-composition-bindings/spec.md
 */
#[CoversClass(HelperFactory::class)]
#[UsesClass(AppTemplateCapture::class)]
#[UsesClass(CompanionSchemaCollector::class)]
#[UsesClass(RegistrationFormPresenter::class)]
#[UsesClass(SyncRequestParams::class)]
class HelperFactoryTest extends TestCase
{
    /**
     * The companion schema collector is the matching implementation.
     *
     * @return void
     */
    public function testCompanionSchemaCollectorIsBuiltOverTheGivenMappers(): void
    {
        $helper = (new HelperFactory())->companionSchemaCollector(
            registerMapper: $this->createMock(originalClassName: RegisterMapper::class),
            schemaMapper: $this->createMock(originalClassName: SchemaMapper::class),
            logger: new NullLogger()
        );

        $this->assertInstanceOf(expected: CompanionSchemaCollectorInterface::class, actual: $helper);
        $this->assertInstanceOf(expected: CompanionSchemaCollector::class, actual: $helper);
    }

    /**
     * The template capture is the matching implementation, fresh on every call.
     *
     * @return void
     */
    public function testAppTemplateCaptureIsFreshPerCall(): void
    {
        $factory = new HelperFactory();
        $first = $factory->appTemplateCapture();

        $this->assertInstanceOf(expected: AppTemplateCaptureInterface::class, actual: $first);
        $this->assertInstanceOf(expected: AppTemplateCapture::class, actual: $first);
        $this->assertNotSame(expected: $first, actual: $factory->appTemplateCapture());
    }

    /**
     * The sync request parameters are the matching implementation.
     *
     * @return void
     */
    public function testSyncRequestParamsIsBuiltOverTheRequest(): void
    {
        $helper = (new HelperFactory())->syncRequestParams(
            request: $this->createMock(originalClassName: IRequest::class)
        );

        $this->assertInstanceOf(expected: SyncRequestParamsInterface::class, actual: $helper);
        $this->assertInstanceOf(expected: SyncRequestParams::class, actual: $helper);
    }

    /**
     * The registration form presenter is the matching implementation, fresh on every call.
     *
     * @return void
     */
    public function testRegistrationFormPresenterIsFreshPerCall(): void
    {
        $factory = new HelperFactory();
        $first = $factory->registrationFormPresenter();

        $this->assertInstanceOf(expected: RegistrationFormPresenterInterface::class, actual: $first);
        $this->assertInstanceOf(expected: RegistrationFormPresenter::class, actual: $first);
        $this->assertNotSame(expected: $first, actual: $factory->registrationFormPresenter());
    }
}
