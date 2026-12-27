<?php

/**
 * Registration Form Target Schema Reader
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Reads the schema a registration form writes into, so the rules that judge a
 * form can be given the two things they need from it: the properties it
 * declares, and the values its channel property accepts.
 *
 * WHY THIS EXISTS
 * ---------------
 * `RegistrationFormValidator` has taken `$targetProperties` and
 * `$targetChannels` since it was written, and `RegistrationFormAuthoringService`
 * passed null for both. Null is the validator's documented "cannot be read",
 * so every preset naming a property that does not exist was saved without a
 * warning, and every channel the consumer never heard of was saved without a
 * refusal. The rules were written, tested and enforced on nothing.
 *
 * WHICH PROPERTY IS THE CHANNEL
 * -----------------------------
 * The form says so, in `channelProperty`, the same way it already says which
 * property carries the type in `typeProperty`. Guessing it from a name that
 * looks channel-ish would refuse a save on the strength of a pattern match,
 * which is a worse failure than not refusing at all. A form that names no
 * channel property gets a null channel list and keeps today's behaviour.
 *
 * A SCHEMA THAT CANNOT BE READ IS SAID OUT LOUD
 * ---------------------------------------------
 * Buildiq reads this schema across an app boundary and the read can fail:
 * openregister absent, the register renamed, the slug gone. Failing the save
 * would leave an administrator with a builder that refuses everything. So the
 * read returns null and a `note`, the note travels back with the save as a
 * warning, and the author sees that the check did not run. A check that
 * silently did not run looks exactly like one that passed.
 *
 * @category Service
 * @package  OCA\Buildiq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-007)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use OCA\OpenRegister\Db\RegisterMapper;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reads the target schema's properties and accepted channels.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-007)
 */
final class RegistrationFormTargetSchemaReader {
	/**
	 * Constructor.
	 *
	 * @param RegisterMapper $registerMapper Resolves the consuming register.
	 * @param SchemaMapper $schemaMapper Resolves the schemas it holds.
	 * @param LoggerInterface $logger Logger.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly RegisterMapper $registerMapper,
		private readonly SchemaMapper $schemaMapper,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * What the target schema declares.
	 *
	 * @param string $registerSlug The consuming app's register.
	 * @param string $schemaSlug The schema the form writes into.
	 * @param string $channelProperty The property carrying the intake channel, empty when the form names none.
	 *
	 * @return array{properties: array<int, string>|null, channels: array<int, string>|null, note: string|null}
	 *   The declared property names, the channel values, and a sentence to show
	 *   the author when either could not be read.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-007)
	 */
	public function read(string $registerSlug, string $schemaSlug, string $channelProperty = ''): array {
		if ($registerSlug === '' || $schemaSlug === '') {
			return ['properties' => null, 'channels' => null, 'note' => null];
		}

		try {
			$properties = $this->propertiesOf(registerSlug: $registerSlug, schemaSlug: $schemaSlug);
		} catch (Throwable $e) {
			return $this->unreadBecause(error: $e, target: ['register' => $registerSlug, 'schema' => $schemaSlug]);
		}

		if ($properties === null) {
			return $this->unreadWithNote(
				note: sprintf(
					'The register "%s" holds no schema called "%s", so the field and channel checks did not run on this save.',
					$registerSlug,
					$schemaSlug
				)
			);
		}

		return [
			'properties' => array_keys($properties),
			'channels' => $this->channelsOf(properties: $properties, channelProperty: $channelProperty),
			'note' => null,
		];
	}//end read()

	/**
	 * The unread answer for a schema that threw while it was read, with the note shown to the author.
	 *
	 * @param Throwable                               $error  What went wrong.
	 * @param array{register: string, schema: string} $target The register and schema slugs.
	 *
	 * @return array{properties: null, channels: null, note: string}
	 */
	private function unreadBecause(Throwable $error, array $target): array {
		$schemaSlug = $target['schema'];
		$this->logger->warning(
			'Buildiq: could not read target schema "' . $schemaSlug . '" in register "'
			. $target['register'] . '": ' . $error->getMessage(),
			['exception' => $error]
		);

		return $this->unreadWithNote(
			note: sprintf(
				'The schema "%s" could not be read, so the field and channel checks did not run on this save.',
				$schemaSlug
			)
		);
	}//end unreadBecause()

	/**
	 * The unread answer: no properties, no channels, a note for the author.
	 *
	 * @param string $note The sentence to show.
	 *
	 * @return array{properties: null, channels: null, note: string}
	 */
	private function unreadWithNote(string $note): array {
		return ['properties' => null, 'channels' => null, 'note' => $note];
	}//end unreadWithNote()

	/**
	 * The property map of one schema in one register, matched by slug.
	 *
	 * @param string $registerSlug The register.
	 * @param string $schemaSlug The schema.
	 *
	 * @return array<string, mixed>|null The properties, or null when the register holds no such schema.
	 */
	private function propertiesOf(string $registerSlug, string $schemaSlug): ?array {
		$schema = $this->schemaOf(registerSlug: $registerSlug, schemaSlug: $schemaSlug);
		if ($schema === null) {
			return null;
		}

		$properties = $schema->getProperties();
		if (is_array($properties) === true) {
			return $properties;
		}

		return [];
	}//end propertiesOf()

	/**
	 * One schema in one register, matched by slug.
	 *
	 * Matched inside the register rather than by a bare slug lookup: two
	 * registers may each hold a schema called `case`, and the wrong one's
	 * properties would produce confident findings about the wrong object.
	 *
	 * @param string $registerSlug The register.
	 * @param string $schemaSlug The schema.
	 *
	 * @return Schema|null The schema, or null when the register holds no such schema.
	 *
	 * @throws Throwable When the register or a schema cannot be read.
	 *
	 * @spec openspec/changes/forms-are-valid-against-their-destination/specs/form-destination-authoring/spec.md#requirement-every-buildiq-form-must-be-valid-against-its-destination-before-it-is-published
	 */
	public function schemaOf(string $registerSlug, string $schemaSlug): ?Schema {
		$register = $this->registerMapper->find($registerSlug, _multitenancy: false);
		$wanted = strtolower($schemaSlug);

		foreach ((array)($register->getSchemas() ?? []) as $schemaId) {
			$schema = $this->schemaMapper->find($schemaId, _rbac: false, _multitenancy: false);
			if (strtolower((string)$schema->getSlug()) === $wanted) {
				return $schema;
			}
		}

		return null;
	}//end schemaOf()

	/**
	 * The values the named channel property accepts.
	 *
	 * @param array<string, mixed> $properties The target schema's properties.
	 * @param string $channelProperty The property the form nominates, empty when it nominates none.
	 *
	 * @return array<int, string>|null The accepted channels, or null when none are declared.
	 */
	private function channelsOf(array $properties, string $channelProperty): ?array {
		$enum = self::enumOf(definition: ($properties[$channelProperty] ?? null));
		if ($channelProperty === '' || $enum === null) {
			// A channel property without an enum accepts anything the consumer
			// cares to write, so there is nothing to refuse against.
			return null;
		}

		return self::nonEmptyStrings(values: $enum);
	}//end channelsOf()

	/**
	 * The non-empty strings of an enum, or null when it has none.
	 *
	 * @param array<mixed> $values The enum values.
	 *
	 * @return list<string>|null
	 */
	private static function nonEmptyStrings(array $values): ?array {
		$strings = array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) === true && $value !== ''));
		if ($strings === []) {
			return null;
		}

		return $strings;
	}//end nonEmptyStrings()

	/**
	 * The `enum` of a property definition, or null when it declares none.
	 *
	 * @param mixed $definition The property definition.
	 *
	 * @return array<int|string, mixed>|null
	 */
	private static function enumOf(mixed $definition): ?array {
		if (is_array($definition) === false || is_array(($definition['enum'] ?? null)) === false) {
			return null;
		}

		return $definition['enum'];
	}//end enumOf()
}//end class
