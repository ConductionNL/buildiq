<?php

/**
 * ConnectorRegisterAvailability unit test.
 *
 * Before connector channels are applied, the connector register is looked up:
 * its slug when integriq is enabled and the register exists, otherwise the
 * channel is skipped with the reason why.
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

use OCA\Buildiq\Service\ChannelApplyReport;
use OCA\Buildiq\Service\ConnectorRegisterAvailability;
use OCA\Buildiq\Service\FleetAppId;
use OCA\OpenRegister\Contract\RegisterSlugResolution;
use OCA\OpenRegister\Contract\RegisterSlugResolverInterface;
use OCP\App\IAppManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[CoversClass(ConnectorRegisterAvailability::class)]
#[UsesClass(ChannelApplyReport::class)]
#[UsesClass(FleetAppId::class)]
final class ConnectorRegisterAvailabilityTest extends TestCase {

	/**
	 * An availability check where integriq is installed and enabled or not, and the register resolves to $slug.
	 *
	 * @param bool        $enabled Whether integriq is enabled.
	 * @param string|null $slug    The register slug, or null when it is absent.
	 *
	 * @return ConnectorRegisterAvailability
	 */
	private function availability(bool $enabled, ?string $slug): ConnectorRegisterAvailability {
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isInstalled')->willReturnCallback(static fn (string $id): bool => $id === 'integriq');
		$apps->method('isEnabledForUser')->willReturn($enabled);

		$state = $slug === null ? RegisterSlugResolution::ABSENT : RegisterSlugResolution::RESOLVED;
		$slugs = $this->createMock(RegisterSlugResolverInterface::class);
		$slugs->method('resolve')->with('integriq')->willReturn(
			new RegisterSlugResolution('integriq', $slug, $state, ['integriq', 'openconnector'], $slug === null ? [] : [$slug])
		);

		return new ConnectorRegisterAvailability(slugResolver: $slugs, appManager: $apps, logger: $this->createMock(LoggerInterface::class));
	}//end availability()

	/**
	 * With integriq enabled and its register found, the slug is returned and the channel is not skipped.
	 *
	 * @return void
	 */
	public function testTheResolvedSlugIsReturned(): void {
		$report = new ChannelApplyReport();

		$slug = $this->availability(enabled: true, slug: 'openconnector')->slugOrSkip(channel: 'sources', declared: 2, report: $report);

		$this->assertSame('openconnector', $slug);
		$this->assertSame([], $report->toArray()['channels']);
	}//end testTheResolvedSlugIsReturned()

	/**
	 * Without integriq the channel is skipped as app-unavailable, and every declared item counts as skipped.
	 *
	 * @return void
	 */
	public function testAMissingAppSkipsTheChannel(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'sources', declared: 3);

		$this->assertNull($this->availability(enabled: false, slug: 'integriq')->slugOrSkip(channel: 'sources', declared: 3, report: $report));

		$channel = $report->toArray()['channels']['sources'];
		$this->assertSame(ConnectorRegisterAvailability::REASON_APP_UNAVAILABLE, $channel['reason']);
		$this->assertSame(3, $channel['skipped']);
	}//end testAMissingAppSkipsTheChannel()

	/**
	 * With integriq enabled but no register, the channel is skipped as register-absent.
	 *
	 * @return void
	 */
	public function testAnAbsentRegisterSkipsTheChannel(): void {
		$report = new ChannelApplyReport();
		$report->declareChannel(channel: 'mappings', declared: 1);

		$this->assertNull($this->availability(enabled: true, slug: null)->slugOrSkip(channel: 'mappings', declared: 1, report: $report));

		$channel = $report->toArray()['channels']['mappings'];
		$this->assertSame(ConnectorRegisterAvailability::REASON_REGISTER_ABSENT, $channel['reason']);
		$this->assertSame(1, $channel['skipped']);
	}//end testAnAbsentRegisterSkipsTheChannel()
}//end class
