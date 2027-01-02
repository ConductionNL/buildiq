<?php

/**
 * The licence, the absence of seat or licence-key checks, and the language
 * model reached only through Nextcloud Task Processing.
 *
 * @category Test
 * @package  OCA\Buildiq\Tests\Unit\Platform
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/platform-properties/spec.md (REQ-PLAT-002, REQ-PLAT-007, REQ-PLAT-009)
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Buildiq\Tests\Unit\Platform;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Reads appinfo/info.xml, LICENSE and the PHP under lib/.
 */
final class AppInfoPropertiesTest extends TestCase {
	/**
	 * The app root.
	 */
	private const ROOT = __DIR__ . '/../../..';

	/**
	 * Every PHP file under a directory of the app, by its path from the root.
	 *
	 * @param string $dir The directory, from the app root.
	 *
	 * @return array<string, string> The sources by path.
	 */
	private static function sources(string $dir): array {
		$out = [];
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/' . $dir));
		foreach ($files as $file) {
			if ($file->isFile() === true && $file->getExtension() === 'php') {
				$out[substr($file->getPathname(), strlen(self::ROOT) + 1)] = (string)file_get_contents($file->getPathname());
			}
		}

		ksort($out);
		return $out;
	}//end sources()

	/**
	 * The paths whose source matches a pattern.
	 *
	 * @param array<string, string> $sources The sources.
	 * @param string                $pattern The pattern.
	 *
	 * @return list<string>
	 */
	private static function matching(array $sources, string $pattern): array {
		return array_keys(array_filter($sources, static fn (string $source): bool => preg_match($pattern, $source) === 1));
	}//end matching()

	/**
	 * The app declares the EUPL-1.2, and LICENSE is its text (REQ-PLAT-009).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-the-licence-is-declared-consistently
	 */
	public function testTheAppIsLicensedUnderTheEupl(): void {
		$info = simplexml_load_string((string)file_get_contents(self::ROOT . '/appinfo/info.xml'));
		self::assertNotFalse($info);
		self::assertSame('EUPL-1.2', (string)$info->licence);

		$licence = (string)file_get_contents(self::ROOT . '/LICENSE');
		self::assertStringStartsWith('EUROPEAN UNION PUBLIC LICENCE v. 1.2', $licence);
	}//end testTheAppIsLicensedUnderTheEupl()

	/**
	 * Nothing under lib/ counts seats or checks a licence key (REQ-PLAT-009).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-more-users
	 */
	public function testNoSeatOrLicenceKeyCheck(): void {
		$sources = self::sources('lib');
		self::assertNotEmpty($sources);
		self::assertSame([], self::matching($sources, '/maxUsers|seatCount|licen[cs]eKey/i'));
	}//end testNoSeatOrLicenceKeyCheck()

	/**
	 * The app needs no service outside the instance to start: OpenRegister is
	 * its only required app, declared in the manifest, and info.xml requires
	 * no other app (REQ-PLAT-007).
	 *
	 * @return void
	 */
	public function testOpenRegisterIsTheOnlyRequiredApp(): void {
		$manifest = json_decode((string)file_get_contents(self::ROOT . '/src/manifest.json'), true);
		self::assertSame(['openregister'], $manifest['dependencies']);

		$info = simplexml_load_string((string)file_get_contents(self::ROOT . '/appinfo/info.xml'));
		self::assertNotFalse($info);
		self::assertCount(0, $info->dependencies->app);
	}//end testOpenRegisterIsTheOnlyRequiredApp()

	/**
	 * Only the optional integrations the customer configures make outbound
	 * HTTP calls, and none of them has a Conduction endpoint as its target, so
	 * a server with no route to any Conduction service still creates,
	 * publishes and opens an app (REQ-PLAT-007).
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-an-installation-without-access-to-vendor-services
	 */
	public function testOnlyConfiguredIntegrationsCallOutAndNoneToConduction(): void {
		$sources = self::sources('lib');
		$callers = self::matching($sources, '/IClientService|newClient\(|curl_init|file_get_contents\(\s*[\'"]https?:/');
		$callers = array_values(array_filter($callers, static fn (string $path): bool => str_starts_with($path, 'lib/Resources/') === false));
		self::assertSame(
			[
				'lib/Service/DocumentGenerateClient.php',
				'lib/Service/DocumentGenerationService.php',
				'lib/Service/GitHub/GitHubTransport.php',
				'lib/Service/GitHubCatalogService.php',
				'lib/Service/RuleActionDispatcher.php',
			],
			$callers
		);

		foreach ($callers as $path) {
			$code = (string)preg_replace('#^\s*(\*|/\*|//).*$#m', '', $sources[$path]);
			self::assertDoesNotMatchRegularExpression('#https?://[a-z0-9.-]*conduction\.nl#i', $code, $path . ' names a Conduction endpoint');
		}
	}//end testOnlyConfiguredIntegrationsCallOutAndNoneToConduction()

	/**
	 * No service names a model vendor's client or a model API key, and the
	 * copilot reaches its model through Task Processing (REQ-PLAT-002).
	 *
	 * @return void
	 */
	public function testTheModelIsReachedOnlyThroughTaskProcessing(): void {
		$services = self::sources('lib/Service');
		self::assertSame([], self::matching($services, '/openai|anthropic|mistral\.ai|generativelanguage/i'));
		self::assertSame([], self::matching($services, '/\w*(model|llm)\w*api_?key|api_?key\w*(model|llm)/i'));

		// The copilot asks its text-to-text seam for the Task Processing
		// manager, and the seam is what reads it from the container.
		$copilot = $services['lib/Service/CopilotService.php'];
		self::assertStringContainsString('$this->textTask->manager()', $copilot);
		$textTask = $services['lib/Service/Copilot/CopilotTextTask.php'];
		self::assertStringContainsString("container->get('OCP\\\\TaskProcessing\\\\IManager')", $textTask);
	}//end testTheModelIsReachedOnlyThroughTaskProcessing()
}//end class
