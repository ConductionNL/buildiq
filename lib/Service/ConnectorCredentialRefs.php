<?php

/**
 * Buildiq ConnectorCredentialRefs
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Reports the credential references of an applied connector that do not
 * resolve on this instance. Publishing blanks secrets but keeps
 * `credentialRef`, so a connector can be installed and still unable to run.
 * Split out of AppChannelApplier, which keeps the channel order and bounds.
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
 *
 * @spec openspec/specs/app-channel-application/spec.md#requirement-unresolvable-credential-references-are-reported
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Contract\ObjectServiceInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Finds the credential references of a connector body that this instance cannot resolve.
 *
 * @spec openspec/specs/app-channel-application/spec.md#requirement-unresolvable-credential-references-are-reported
 */
class ConnectorCredentialRefs {

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object reads.
	 * @param LoggerInterface        $logger        PSR logger (secret-free diagnostics).
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Collect credential references that do not resolve on this instance.
	 *
	 * Publishing blanks secrets but keeps `credentialRef`, so an applied connector
	 * can be perfectly installed and still unable to run.
	 *
	 * @param array{item: string, blob: array<string,mixed>} $connector The connector identity and its body.
	 * @param ChannelApplyReport $report The report to write into.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/app-channel-application/spec.md#requirement-unresolvable-credential-references-are-reported
	 */
	public function collect(array $connector, ChannelApplyReport $report): void {
		foreach ($this->credentialNames(node: $connector['blob']) as $name) {
			if ($this->credentialExists(name: $name) === false) {
				$report->needsCredential(credential: $name, connector: $connector['item']);
			}
		}

	}//end collect()

	/**
	 * Walk a connector body collecting `credentialRef` names.
	 *
	 * @param mixed $node The node to walk.
	 *
	 * @return array<int,string> The referenced credential names.
	 */
	private function credentialNames(mixed $node): array {
		if (is_array($node) === false) {
			return [];
		}

		$names = [];
		foreach ($node as $key => $value) {
			if ($key === 'credentialRef' && is_array($value) === true) {
				$names = array_merge($names, $this->credentialNameOf(ref: $value));
				continue;
			}

			$names = array_merge($names, $this->credentialNames(node: $value));
		}

		return array_values(array_unique($names));
	}//end credentialNames()

	/**
	 * The credential name one `credentialRef` carries, as a list of zero or one.
	 *
	 * @param array<mixed> $ref The `credentialRef` node.
	 *
	 * @return array<int,string> The name, or an empty list when it is blank.
	 */
	private function credentialNameOf(array $ref): array {
		$name = (string)($ref['credentialName'] ?? '');
		if ($name === '') {
			return [];
		}

		return [$name];
	}//end credentialNameOf()

	/**
	 * Whether a credential of this name resolves on the instance.
	 *
	 * Absence is the answer we act on, so a lookup FAILURE must not be reported as
	 * a confident "does not exist" — an unavailable broker would otherwise
	 * manufacture a list of missing credentials that are in fact present.
	 *
	 * @param string $name The credential name.
	 *
	 * @return bool True when it resolves, or when the lookup was inconclusive.
	 */
	private function credentialExists(string $name): bool {
		try {
			// Broker credentials live in register `credential-broker`, schema
			// `brokeredcredential` — verified against the live instance rather
			// than assumed, because a lookup pointed at the wrong table returns
			// "nothing matched", which is indistinguishable from a true absence
			// and would manufacture a list of missing credentials that are in
			// fact present. register/schema are FILTER keys on findAll(), not
			// parameters of their own.
			$found = $this->objectService->findAll(
				config: [
					'filters' => [
						'register' => AppChannelApplier::CREDENTIAL_REGISTER,
						'schema' => AppChannelApplier::CREDENTIAL_SCHEMA,
						'name' => $name,
					],
				],
				_rbac: false,
				_multitenancy: false
			);

			// `findAll()` returns an array, so the `is_array()` conjunct this
			// replaces could never be false.
			return ($found !== []);
		} catch (Throwable $e) {
			$this->logger->debug(
				'Buildiq channel apply: credential lookup for "' . $name . '" was inconclusive: ' . $e->getMessage()
			);

			return true;
		}//end try

	}//end credentialExists()
}//end class
