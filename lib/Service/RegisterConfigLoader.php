<?php

/**
 * Buildiq Register Config Loader
 *
 * Reads Buildiq's register configuration and imports it into OpenRegister.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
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

namespace OCA\Buildiq\Service;

use OCA\Buildiq\Exception\RegisterConfigUnavailableException;
use OCA\Buildiq\Kernel\AppIdentity;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Reads Buildiq's register configuration (the base file and the register.d fragments)
 * and imports it into OpenRegister.
 *
 * @spec openspec/specs/openbuild-application-register/spec.md
 */
final class RegisterConfigLoader {

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface $container The container OpenRegister's ConfigurationService is resolved from.
	 * @param LoggerInterface    $logger    The logger.
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Assemble the register configuration and import it.
	 *
	 * @param bool $force Whether to import even when the version did not change.
	 *
	 * @return array{success: bool, message: string, version?: string} The outcome.
	 *
	 * @spec openspec/specs/openbuild-application-register/spec.md
	 */
	public function load(bool $force): array {
		try {
			$import = $this->assembleRegisterConfig();
		} catch (RegisterConfigUnavailableException $e) {
			return self::failure(message: $e->getMessage());
		}

		return $this->importRegisterConfig(import: $import, force: $force);
	}//end load()

	/**
	 * Merge the register.d fragments onto the base register configuration and
	 * sign the version with them.
	 *
	 * ADR-037: each OpenSpec change drops its own fragment file in
	 * Settings/register.d/*.json instead of editing the monolith, so concurrent
	 * builds touch disjoint files (no merge conflicts). OpenAPI
	 * `components.schemas` / `paths` are keyed objects, so disjoint fragments
	 * union cleanly by key.
	 *
	 * @return RegisterConfigImport
	 *
	 * @throws RegisterConfigUnavailableException When the base configuration cannot be loaded.
	 */
	private function assembleRegisterConfig(): RegisterConfigImport {
		$configData = $this->readBaseRegisterConfig();
		$fragmentSig = '';
		foreach ($this->readRegisterFragments() as $fragment) {
			$configData = self::deepMergeConfig(base: $configData, overlay: $fragment['data']);
			$fragmentSig .= $fragment['name'] . ':' . md5($fragment['content']) . ';';
		}

		// Fold the fragment signature into the version so OpenRegister's
		// version-gated importFromApp re-imports whenever fragments change.
		$configVersion = ($configData['info']['version'] ?? '0.0.0');
		if ($fragmentSig !== '') {
			$configVersion .= '+frag.' . substr(md5($fragmentSig), 0, 8);
		}

		return new RegisterConfigImport(data: $configData, version: $configVersion);
	}//end assembleRegisterConfig()

	/**
	 * Read and decode openbuild_register.json, logging why it cannot be used.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws RegisterConfigUnavailableException When the file is missing or unreadable.
	 */
	private function readBaseRegisterConfig(): array {
		$configPath = __DIR__ . '/../Settings/openbuild_register.json';
		if (file_exists($configPath) === false) {
			$this->logger->error('Buildiq: openbuild_register.json not found at ' . $configPath);
			throw new RegisterConfigUnavailableException(message: 'Configuration file openbuild_register.json not found.');
		}

		$configContent = file_get_contents($configPath);
		if ($configContent === false) {
			$this->logger->error('Buildiq: failed to read openbuild_register.json');
			throw new RegisterConfigUnavailableException(message: 'Failed to read configuration file.');
		}

		return $this->decodeBaseRegisterConfig(configContent: $configContent);
	}//end readBaseRegisterConfig()

	/**
	 * Decode openbuild_register.json, logging a parse failure.
	 *
	 * @param string $configContent The raw file contents.
	 *
	 * @return array<string,mixed>
	 *
	 * @throws RegisterConfigUnavailableException When the contents are not valid JSON.
	 */
	private function decodeBaseRegisterConfig(string $configContent): array {
		$configData = json_decode($configContent, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			$this->logger->error('Buildiq: failed to parse openbuild_register.json: ' . json_last_error_msg());
			throw new RegisterConfigUnavailableException(message: 'Failed to parse configuration file: ' . json_last_error_msg());
		}

		return $configData;
	}//end decodeBaseRegisterConfig()

	/**
	 * Read the readable, well-formed register.d fragments in file-name order.
	 *
	 * @return array<int,array{name:string,content:string,data:array<mixed>}>
	 */
	private function readRegisterFragments(): array {
		$fragments = [];
		foreach ($this->registerFragmentFiles() as $fragmentFile) {
			$fragment = $this->readRegisterFragment(fragmentFile: $fragmentFile);
			if ($fragment !== null) {
				$fragments[] = $fragment;
			}
		}

		return $fragments;
	}//end readRegisterFragments()

	/**
	 * The register.d fragment paths in file-name order.
	 *
	 * @return array<int,string>
	 */
	private function registerFragmentFiles(): array {
		$fragmentDir = __DIR__ . '/../Settings/register.d';
		if (is_dir($fragmentDir) === false) {
			return [];
		}

		$fragmentFiles = glob($fragmentDir . '/*.json');
		sort($fragmentFiles);
		return $fragmentFiles;
	}//end registerFragmentFiles()

	/**
	 * Read one register.d fragment; an unreadable one is skipped silently, a
	 * malformed one with a warning.
	 *
	 * @param string $fragmentFile The fragment path.
	 *
	 * @return array{name:string,content:string,data:array<mixed>}|null
	 */
	private function readRegisterFragment(string $fragmentFile): ?array {
		$fragmentContent = file_get_contents($fragmentFile);
		if ($fragmentContent === false) {
			return null;
		}

		$fragmentData = json_decode($fragmentContent, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			$this->logger->warning(
				'Buildiq: skipping malformed register fragment ' . basename($fragmentFile)
				. ': ' . json_last_error_msg()
			);
			return null;
		}

		return ['name' => basename($fragmentFile), 'content' => $fragmentContent, 'data' => $fragmentData];
	}//end readRegisterFragment()

	/**
	 * Hand the assembled configuration to OpenRegister's ConfigurationService.
	 *
	 * @param RegisterConfigImport $import The assembled configuration.
	 * @param bool                 $force  Whether to force re-import.
	 *
	 * @return array<string,mixed> Result with success flag, message, and version.
	 */
	private function importRegisterConfig(RegisterConfigImport $import, bool $force): array {
		try {
			$result = $this->callImportFromApp(import: $import, force: $force);
			return $this->importOutcome(result: $result, configVersion: $import->version);
		} catch (\Throwable $e) {
			$this->logger->error(
				'Buildiq: configuration import failed',
				['exception' => $e->getMessage()]
			);
			return self::failure(message: $e->getMessage());
		}
	}//end importRegisterConfig()

	/**
	 * Call OpenRegister's ConfigurationService::importFromApp.
	 *
	 * @param RegisterConfigImport $import The assembled configuration.
	 * @param bool                 $force  Whether to force re-import.
	 *
	 * @return mixed What importFromApp returned.
	 */
	private function callImportFromApp(RegisterConfigImport $import, bool $force): mixed {
		$configurationService = $this->container->get('OCA\OpenRegister\Service\ConfigurationService');
		return (new OpenRegisterAppImport())->run(
			importer: $configurationService,
			import: ['appId' => AppIdentity::APP_ID, 'data' => $import->data, 'version' => $import->version, 'force' => $force]
		);
	}//end callImportFromApp()

	/**
	 * Map an importFromApp result to the load result.
	 *
	 * @param mixed  $result        What importFromApp returned.
	 * @param string $configVersion The version handed to the import.
	 *
	 * @return array<string,mixed>
	 */
	private function importOutcome(mixed $result, string $configVersion): array {
		if (empty($result) === false) {
			$this->logger->info('Buildiq: register configuration imported successfully');
			return [
				'success' => true,
				'message' => 'Configuration imported successfully.',
				'version' => ($result['version'] ?? $configVersion),
			];
		}

		return self::failure(message: 'Import returned an empty result.');
	}//end importOutcome()

	/**
	 * A failed configuration-load result.
	 *
	 * @param string $message The failure message.
	 *
	 * @return array{success:false,message:string}
	 */
	private static function failure(string $message): array {
		return [
			'success' => false,
			'message' => $message,
		];
	}//end failure()

	/**
	 * Deep-merge a register fragment onto the base config (ADR-037).
	 *
	 * Associative arrays (OpenAPI objects like `components.schemas`, `paths`) are
	 * merged by key union (recursing on shared keys); list arrays are concatenated;
	 * scalars in the fragment overwrite the base. Disjoint fragments never collide.
	 *
	 * @param array<mixed> $base The accumulated config.
	 * @param array<mixed> $overlay The fragment to merge in.
	 *
	 * @return array<mixed> The merged config.
	 */
	private static function deepMergeConfig(array $base, array $overlay): array {
		foreach ($overlay as $key => $value) {
			$base[$key] = self::mergeConfigValue(base: ($base[$key] ?? null), overlay: $value);
		}

		return $base;
	}//end deepMergeConfig()

	/**
	 * Merge one fragment value onto the base value under the same key: two
	 * lists concatenate, two arrays otherwise merge by key, anything else is
	 * overwritten by the fragment.
	 *
	 * @param mixed $base    The base value (null when the key is absent).
	 * @param mixed $overlay The fragment value.
	 *
	 * @return mixed The merged value.
	 */
	private static function mergeConfigValue(mixed $base, mixed $overlay): mixed {
		if (is_array($overlay) === false || is_array($base) === false) {
			return $overlay;
		}

		if (self::isConfigList(value: $base) === true && self::isConfigList(value: $overlay) === true) {
			return array_merge($base, $overlay);
		}

		return self::deepMergeConfig(base: $base, overlay: $overlay);
	}//end mergeConfigValue()

	/**
	 * Whether an array is empty or a 0-based sequential list.
	 *
	 * @param array<mixed> $value The array.
	 *
	 * @return bool
	 */
	private static function isConfigList(array $value): bool {
		return $value === [] || array_keys($value) === range(0, (count($value) - 1));
	}//end isConfigList()
}//end class
