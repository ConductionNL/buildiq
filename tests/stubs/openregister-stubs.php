<?php

/**
 * OpenRegister test stubs.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Provides minimal class declarations for the OpenRegister types that
 * Buildiq's controllers, services, repair steps and listeners reference
 * by hard-typed constructor parameters or return types. These stubs are
 * only declared when the real OpenRegister sources are NOT present on the
 * autoload path (e.g. CI runs the out-of-container unit suite without the
 * sibling app); each `class_exists(..., autoload: false)` guard makes them
 * a no-op when the real classes ARE loaded (in-container PHPUnit run).
 *
 * The stub signatures intentionally mirror the real classes' shapes so that
 * a test written against the real types (`$this->createMock(...)`,
 * `getMockBuilder(...)->onlyMethods([...])`, `->addMethods([...])`) behaves
 * identically whether it runs against the stub or the real class:
 *   - `ObjectEntity`, `Register`, `Schema` extend NC's `Entity` so magic
 *     getters (`getId()`, `getSlug()`) resolve via `__call` and must be
 *     supplied through `MockBuilder::addMethods()` exactly as in-container.
 *   - `ObjectService::find()` returns `?ObjectEntity`, `saveObject()` returns
 *     `ObjectEntity` — same as the real service — so a test that wires those
 *     to return arrays fails the same way on both sides.
 *
 * @category Test
 * @package  OCA\OpenRegister\Stubs
 *
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\OpenRegister\Contract {

	// Autoload is ALLOWED here, unlike the class stubs below. In-container the real
	// OpenRegister interface is on the autoload path, and declaring a stub ahead
	// of it makes the real ObjectService fail its own `implements` check —
	// AppNavigationService then dies with a TypeError at app-load. Letting the
	// autoloader answer first means the stub only ever fires out-of-container.
	if (interface_exists(ObjectEntityInterface::class) === false) {
		/**
		 * Stub ObjectEntityInterface.
		 *
		 * The Db stub below declares `ObjectEntity implements
		 * \OCA\OpenRegister\Contract\ObjectEntityInterface`, but the interface
		 * itself was never stubbed — so loading this file outside the container
		 * died at bootstrap with "Interface ... not found", before a single test
		 * ran. Mirrors the real interface's surface so a MockBuilder over the
		 * type still answers the methods callers use.
		 */
		interface ObjectEntityInterface extends \JsonSerializable {

			/**
			 * Stub uuid accessor.
			 *
			 * @return string|null The object uuid.
			 */
			public function getUuid(): ?string;

			/**
			 * Stub object-body accessor.
			 *
			 * @return array<string, mixed> The object body.
			 */
			public function getObject(): array;

			/**
			 * Stub register accessor.
			 *
			 * @return string|null The register slug.
			 */
			public function getRegister(): ?string;

			/**
			 * Stub schema accessor.
			 *
			 * @return string|null The schema slug.
			 */
			public function getSchema(): ?string;

			/**
			 * Stub organisation accessor.
			 *
			 * @return string|null The owning organisation.
			 */
			public function getOrganisation(): ?string;

			/**
			 * Stub owner accessor.
			 *
			 * @return string|null The owning user.
			 */
			public function getOwner(): ?string;
		}//end interface
	}

}

namespace OCA\OpenRegister\Kernel\Contracts {

	// Autoload is ALLOWED here, as for the Contract interfaces above: in-container
	// the real interface wins, and the Db stubs below implement it. Without that
	// `implements`, a stub that took the class name breaks every real openregister
	// service whose contract returns the interface (TaskService::assign() returns
	// Task where TaskManagerInterface promises TaskInterface: a fatal at load).
	// Each interface mirrors the real method list, so the stubs that implement it
	// satisfy the same contract out-of-container as in-container.
	if (interface_exists(TaskInterface::class) === false) {
		/**
		 * Stub TaskInterface, mirroring lib/Kernel/Contracts/TaskInterface.php.
		 */
		interface TaskInterface extends \JsonSerializable {

			public const PERFORMER_USER = 'user';

			public const PERFORMER_GROUP = 'group';

			public const PERFORMER_AGENT = 'agent';

			public const PERFORMER_WORKER = 'worker';

			public const PERFORMER_EXTERNAL = 'external';

			public const EXTERNAL_PARTY_PREFIX = 'party:';

			public const PERFORMER_TYPES = [
				self::PERFORMER_USER,
				self::PERFORMER_GROUP,
				self::PERFORMER_AGENT,
				self::PERFORMER_WORKER,
				self::PERFORMER_EXTERNAL,
			];

			public function isInTerminalState(): bool;

			public function hydrate(array $object): self;

			public function jsonSerialize(): array;
		}//end interface
	}//end if

	if (interface_exists(RegisterInterface::class) === false) {
		/**
		 * Stub RegisterInterface, mirroring lib/Kernel/Contracts/RegisterInterface.php.
		 */
		interface RegisterInterface extends \JsonSerializable {

			public function getSchemas(): array;

			public function setSchemas($schemas): static;

			public function addSchemaId(int $schemaId): bool;

			public function listsSchema(int $schemaId): bool;

			public function getJsonFields(): array;

			public function hydrate(array $object): static;

			public function jsonSerialize(): array;

			public function __toString(): string;

			public function isManagedByConfiguration(array $configurations): bool;

			public function getDefaultLanguage(): string;

			public function hasLanguage(string $language): bool;

			public function getConfiguration(): array;

			public function setConfiguration(array|string|null $configuration): void;

			public function isMagicMappingEnabledForSchema(int $schemaId, ?string $schemaSlug = null): bool;

			public function isAutoCreateTableEnabledForSchema(int $schemaId, ?string $schemaSlug = null): bool;

			public function enableMagicMappingForSchema(int $schemaId, ?\OCA\OpenRegister\Kernel\Contracts\Value\MagicMappingOptions $options = null): static;

			public function disableMagicMappingForSchema(int $schemaId): static;

			public function getSchemasWithMagicMapping(): array;
		}//end interface
	}//end if

	if (interface_exists(SchemaInterface::class) === false) {
		/**
		 * Stub SchemaInterface, mirroring lib/Kernel/Contracts/SchemaInterface.php.
		 */
		interface SchemaInterface extends \JsonSerializable {

			public function getRequired(): array;

			public function setRequired(array|string|null $required): void;

			public function getProperties(): array;

			public function hasPropertyAuthorization(): bool;

			public function getPropertyAuthorization(string $propertyName): ?array;

			public function getPropertiesWithAuthorization(): array;

			public function hasWriteOnlyProperties(): bool;

			public function getWriteOnlyProperties(): array;

			public function hasWriteOnlyPaths(): bool;

			public function getWriteOnlyPaths(): array;

			public function hasEncryptedProperties(): bool;

			public function getEncryptedProperties(): array;

			public function getArchive(): array;

			public function getJsonFields(): array;

			public function validateAuthorization(): bool;

			public function hasPermission(\OCA\OpenRegister\Kernel\Contracts\Value\GrantQuery $query): bool;

			public function getAuthorizedGroups(string $action): array;

			public function jsonSerialize(): array;

			public function getSchemaObject(\OCP\IURLGenerator $urlGenerator): \stdClass;

			public function setSlug(?string $slug): void;

			public function getIcon(): ?string;

			public function setIcon(?string $icon): void;

			public function getUpsertKeys(): array;

			public function getConfiguration(): ?array;

			public function getCalendarProviderConfig(): ?array;

			public function getObjectSource(): ?array;

			public function getLenses(): array;

			public function getListPresentation(): array;

			public function getGeoInheritance(): array;

			public function isContextChatIndexingEnabled(): bool;

			public function setConfiguration($configuration): void;

			public function uncheckedConfiguration(): ?array;

			public function acceptCheckedConfiguration(?array $configuration, array $droppedKeys): void;

			public function authorizationUnchecked(): bool;

			public function acceptCheckedAuthorization(): void;

			public function consumeDroppedAnnotationKeys(): array;

			public function getLinkRoles(): array;

			public function getPartyKinds(): array;

			public function getPartyAnnotation(): array;

			public function getLinkedTypes(): array;

			public function isSearchable(): bool;

			public function setSearchable(bool $searchable): void;

			public function isSmartPickerEnabled(): bool;

			public function setSmartPickerEnabled(bool $smartPickerEnabled): void;

			public function isAppendOnly(): bool;

			public function hasArchivalAnnotation(): bool;

			public function isArchivingEnabled(): bool;

			public function notSuppliedReasons(): array;

			public function __toString(): string;

			public function getFacets(): ?array;

			public function setFacets(array|string|null $facets): void;

			public function regenerateFacetsFromProperties(): void;

			public function getAllOf(): ?array;

			public function setAllOf(?array $allOf): void;

			public function getOneOf(): ?array;

			public function setOneOf(?array $oneOf): void;

			public function getAnyOf(): ?array;

			public function setAnyOf(?array $anyOf): void;

			public function isManagedByConfiguration(array $configurations): bool;
		}//end interface
	}//end if

}

namespace OCA\OpenRegister\Db {

	if (class_exists(ObjectEntity::class, autoload: false) === false) {
		/**
		 * Stub ObjectEntity — real call surface (`getObject`, `jsonSerialize`,
		 * plus `getUuid()`/`getRegister()`/`getSchema()` via Entity's `__call`).
		 */
		class ObjectEntity extends \OCP\AppFramework\Db\Entity implements \OCA\OpenRegister\Contract\ObjectEntityInterface {

			/**
			 * Stub uuid column.
			 *
			 * @var string|null
			 */
			protected ?string $uuid = null;

			/**
			 * Stub register-slug column.
			 *
			 * @var string|null
			 */
			protected ?string $register = null;

			/**
			 * Stub schema-slug column.
			 *
			 * @var string|null
			 */
			protected ?string $schema = null;

			/**
			 * Stub serialised object payload.
			 *
			 * @var array<string, mixed>|null
			 */
			protected ?array $object = [];

			/**
			 * Stub owner column (Nextcloud UID of the object's creator).
			 * Real OR stamps this via applyOwnerAttribution() at
			 * saveObject()-time; ExportJobService::impersonateJobOwner()
			 * (#105) reads it back via getOwner() to impersonate the
			 * ExportJob submitter for background-job lifecycle transitions.
			 *
			 * @var string|null
			 */
			protected ?string $owner = null;

			/**
			 * @return array<string, mixed>
			 */
			public function getObject(): array {
				return ($this->object ?? []);
			}//end getObject()

			/**
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ($this->object ?? []);
			}//end jsonSerialize()

			/**
			 * Declared explicitly (not left to Entity::__call magic) so
			 * PHPUnit 10's `createMock()->method('getUuid')` can configure it
			 * without `addMethods()` (removed in PHPUnit 10) — same rationale
			 * as Schema::getId()/Register::getId() above (automation-approval-
			 * steps AutomationApprovalTriggerListenerTest).
			 *
			 * @return string|null
			 */
			public function getUuid(): ?string {
				return $this->uuid;
			}//end getUuid()

			/**
			 * @param string|null $uuid The object uuid.
			 *
			 * @return void
			 */
			public function setUuid(?string $uuid): void {
				$this->uuid = $uuid;
			}//end setUuid()

			/**
			 * @return string|null
			 */
			public function getRegister(): ?string {
				return $this->register;
			}//end getRegister()

			/**
			 * @param string|null $register The register slug.
			 *
			 * @return void
			 */
			public function setRegister(?string $register): void {
				$this->register = $register;
			}//end setRegister()

			/**
			 * @return string|null
			 */
			public function getSchema(): ?string {
				return $this->schema;
			}//end getSchema()

			/**
			 * @param string|null $schema The schema slug.
			 *
			 * @return void
			 */
			public function setSchema(?string $schema): void {
				$this->schema = $schema;
			}//end setSchema()

			/**
			 * @return string|null
			 */
			/**
			 * @return string|null
			 */
			public function getOrganisation(): ?string {
				return $this->organisation ?? null;
			}

			public function getOwner(): ?string {
				return $this->owner;
			}//end getOwner()

			/**
			 * @param string|null $owner The NC uid of the object's owner/creator.
			 *
			 * @return void
			 */
			public function setOwner(?string $owner): void {
				$this->owner = $owner;
			}//end setOwner()
		}//end class
	}//end if

	if (class_exists(Register::class, autoload: false) === false) {
		/**
		 * Stub Register — declares getId()/getSlug() explicitly so PHPUnit
		 * MockObject::method() can configure them without requiring addMethods().
		 * The real OR class resolves these via Entity::__call; explicit
		 * declarations here satisfy PHPUnit 10's MethodCannotBeConfiguredException.
		 * `getSchemas()`/`setSchemas()` are real methods on the OR class.
		 */
		class Register extends \OCP\AppFramework\Db\Entity implements \OCA\OpenRegister\Kernel\Contracts\RegisterInterface {

			/**
			 * Stub slug column.
			 *
			 * @var string|null
			 */
			protected ?string $slug = null;

			/**
			 * Stub schema-id list column.
			 *
			 * @var array<int, int>|null
			 */
			protected ?array $schemas = [];

			/**
			 * Stub title column.
			 *
			 * @var string|null
			 */
			protected ?string $title = null;

			/**
			 * Stub language list column.
			 *
			 * @var array<int, string>|null
			 */
			protected ?array $languages = null;

			/**
			 * Stub configuration column.
			 *
			 * @var array<string, mixed>|null
			 */
			protected ?array $configuration = null;

			/**
			 * Stub source column: the Source (id or uuid) that serves this register's objects, or null.
			 *
			 * @var string|null
			 */
			protected ?string $source = null;

			/**
			 * Return the app that owns this register (declared so a mock can configure it; PHPUnit 13 has no addMethods()).
			 *
			 * @return string|null
			 */
			public function getApplication(): ?string {
				return null;
			}//end getApplication()

			/**
			 * Return the backing source id or uuid.
			 *
			 * @return string|null
			 */
			public function getSource(): ?string {
				return $this->source;
			}//end getSource()

			/**
			 * Return the entity id.
			 *
			 * @return int
			 */
			public function getId(): int {
				return (int)($this->id ?? 0);
			}//end getId()

			/**
			 * Return the register slug.
			 *
			 * @return string
			 */
			public function getSlug(): string {
				return (string)($this->slug ?? '');
			}//end getSlug()

			/**
			 * @return array<int, int>
			 */
			public function getSchemas(): array {
				return ($this->schemas ?? []);
			}//end getSchemas()

			/**
			 * @param array<int, int>|string $schemas Schema id list.
			 *
			 * @return static
			 */
			public function setSchemas($schemas): static {
				$this->schemas = (array)$schemas;
				return $this;
			}//end setSchemas()

			/**
			 * Add a schema id when it is not listed yet.
			 *
			 * @param int $schemaId The schema id.
			 *
			 * @return bool True when the id was added.
			 */
			public function addSchemaId(int $schemaId): bool {
				$schemas = $this->getSchemas();
				if (in_array($schemaId, array_map('intval', $schemas), true) === true) {
					return false;
				}

				$schemas[] = $schemaId;
				$this->schemas = array_values($schemas);
				return true;
			}//end addSchemaId()

			/**
			 * Whether the register's schema list holds the id (openregister's
			 * RegisterInterface::listsSchema; matches ids, not positions).
			 *
			 * @param int $schemaId The schema id.
			 *
			 * @return bool True when the list holds the id.
			 */
			public function listsSchema(int $schemaId): bool {
				return in_array($schemaId, array_map('intval', $this->getSchemas()), true);
			}//end listsSchema()

			/**
			 * @return array<int, string> The JSON-typed columns.
			 */
			public function getJsonFields(): array {
				return ['schemas', 'languages', 'configuration'];
			}//end getJsonFields()

			/**
			 * Hydrate the declared columns from an array.
			 *
			 * @param array<string, mixed> $object Data to hydrate from.
			 *
			 * @return static This register.
			 */
			public function hydrate(array $object): static {
				foreach (['id', 'slug', 'title', 'schemas', 'languages', 'configuration'] as $field) {
					if (array_key_exists($field, $object) === true) {
						$this->$field = $object[$field];
					}
				}

				return $this;
			}//end hydrate()

			/**
			 * @return array<string, mixed> The declared columns.
			 */
			public function jsonSerialize(): array {
				return [
					'id'            => $this->id,
					'slug'          => $this->slug,
					'title'         => $this->title,
					'schemas'       => $this->getSchemas(),
					'languages'     => $this->languages,
					'configuration' => $this->getConfiguration(),
				];
			}//end jsonSerialize()

			/**
			 * @return string The title, else the slug.
			 */
			public function __toString(): string {
				return (string)($this->title ?? $this->slug ?? '');
			}//end __toString()

			/**
			 * @param array<int, object> $configurations Configuration entities.
			 *
			 * @return bool Always false: the stub has no configuration link.
			 */
			public function isManagedByConfiguration(array $configurations): bool {
				return false;
			}//end isManagedByConfiguration()

			/**
			 * @return string The first language, `nl` by default.
			 */
			public function getDefaultLanguage(): string {
				return ($this->languages[0] ?? 'nl');
			}//end getDefaultLanguage()

			/**
			 * @param string $language The language code.
			 *
			 * @return bool Whether the register offers the language.
			 */
			public function hasLanguage(string $language): bool {
				return in_array($language, ($this->languages ?? ['nl']), true);
			}//end hasLanguage()

			/**
			 * @return array<string, mixed> The configuration.
			 */
			public function getConfiguration(): array {
				return ($this->configuration ?? []);
			}//end getConfiguration()

			/**
			 * @param array<string, mixed>|string|null $configuration An array or JSON string.
			 *
			 * @return void
			 */
			public function setConfiguration(array|string|null $configuration): void {
				if (is_string($configuration) === true) {
					$configuration = json_decode($configuration, true);
				}

				$this->configuration = is_array($configuration) === true ? $configuration : null;
			}//end setConfiguration()

			/**
			 * @param int         $schemaId   The schema id.
			 * @param string|null $schemaSlug The schema slug.
			 *
			 * @return bool Whether the schema's per-schema config enables magic mapping.
			 */
			public function isMagicMappingEnabledForSchema(int $schemaId, ?string $schemaSlug = null): bool {
				return ($this->schemaConfig($schemaId, $schemaSlug)['magicMapping'] ?? false) === true;
			}//end isMagicMappingEnabledForSchema()

			/**
			 * @param int         $schemaId   The schema id.
			 * @param string|null $schemaSlug The schema slug.
			 *
			 * @return bool Whether the schema's per-schema config enables table creation.
			 */
			public function isAutoCreateTableEnabledForSchema(int $schemaId, ?string $schemaSlug = null): bool {
				return ($this->schemaConfig($schemaId, $schemaSlug)['autoCreateTable'] ?? false) === true;
			}//end isAutoCreateTableEnabledForSchema()

			/**
			 * @param int                                                          $schemaId The schema id.
			 * @param \OCA\OpenRegister\Kernel\Contracts\Value\MagicMappingOptions|null $options  Table creation and note.
			 *
			 * @return static This register.
			 */
			public function enableMagicMappingForSchema(int $schemaId, ?\OCA\OpenRegister\Kernel\Contracts\Value\MagicMappingOptions $options = null): static {
				$autoCreateTable = $options?->autoCreateTable ?? true;
				$comment         = $options?->comment;
				$config = $this->getConfiguration();
				$config['schemas'][$schemaId] = array_filter(
					['magicMapping' => true, 'autoCreateTable' => $autoCreateTable, 'comment' => $comment],
					static fn ($value) => $value !== null
				);
				$this->configuration = $config;
				return $this;
			}//end enableMagicMappingForSchema()

			/**
			 * @param int $schemaId The schema id.
			 *
			 * @return static This register.
			 */
			public function disableMagicMappingForSchema(int $schemaId): static {
				$config = $this->getConfiguration();
				if (isset($config['schemas'][$schemaId]) === true) {
					$config['schemas'][$schemaId]['magicMapping'] = false;
					$this->configuration = $config;
				}

				return $this;
			}//end disableMagicMappingForSchema()

			/**
			 * @return array<int, int> The schema ids with magic mapping on.
			 */
			public function getSchemasWithMagicMapping(): array {
				$ids = [];
				foreach (($this->getConfiguration()['schemas'] ?? []) as $schemaId => $schemaConfig) {
					if (($schemaConfig['magicMapping'] ?? false) === true) {
						$ids[] = (int)$schemaId;
					}
				}

				return $ids;
			}//end getSchemasWithMagicMapping()

			/**
			 * The per-schema configuration, by slug first, then by id.
			 *
			 * @param int         $schemaId   The schema id.
			 * @param string|null $schemaSlug The schema slug.
			 *
			 * @return array<string, mixed> The schema's entry, or an empty array.
			 */
			private function schemaConfig(int $schemaId, ?string $schemaSlug): array {
				$schemas = ($this->getConfiguration()['schemas'] ?? []);
				if ($schemaSlug !== null && isset($schemas[$schemaSlug]) === true) {
					return (array)$schemas[$schemaSlug];
				}

				return (array)($schemas[$schemaId] ?? []);
			}//end schemaConfig()
		}//end class
	}//end if

	if (class_exists(Schema::class, autoload: false) === false) {
		/**
		 * Stub Schema — declares getId()/getSlug() explicitly so PHPUnit
		 * MockObject::method() can configure them (same reason as Register).
		 *
		 * getTitle()/getDescription()/getRequired()/getProperties() mirror
		 * the real OR Schema entity's own explicit/magic-getter shape
		 * (lib/Db/Schema.php) — declared here (not left to Entity's magic
		 * __call) for the same PHPUnit-10 MethodCannotBeConfiguredException
		 * reason as getId()/getSlug(). Added for data-registers-runtime's
		 * ExportService::bundleDataRegisterSchemas(), which reads a bound
		 * data register's schema definitions.
		 */
		class Schema extends \OCP\AppFramework\Db\Entity implements \OCA\OpenRegister\Kernel\Contracts\SchemaInterface {

			/**
			 * Stub slug column.
			 *
			 * @var string|null
			 */
			protected ?string $slug = null;

			/**
			 * Stub title column.
			 *
			 * @var string|null
			 */
			protected ?string $title = null;

			/**
			 * Stub description column.
			 *
			 * @var string|null
			 */
			protected ?string $description = null;

			/**
			 * Stub required-fields column.
			 *
			 * @var array<int, string>|null
			 */
			protected ?array $required = [];

			/**
			 * Stub properties column.
			 *
			 * @var array<string, mixed>|null
			 */
			protected ?array $properties = [];

			/**
			 * Stub version column.
			 *
			 * @var string|null
			 */
			protected ?string $version = null;

			/**
			 * Stub configuration column — holds `x-openregister-*` extension
			 * annotations (e.g. `x-openregister-notifications`,
			 * `x-openregister-lifecycle`) exactly like the real OR Schema
			 * entity (automation-designer AutomationCompilerService reads
			 * and rewrites this map in place).
			 *
			 * @var array<string, mixed>|null
			 */
			protected ?array $configuration = null;

			/**
			 * Stub icon column.
			 *
			 * @var string|null
			 */
			protected ?string $icon = null;

			/**
			 * Stub facet configuration column.
			 *
			 * @var array<string, mixed>|null
			 */
			protected ?array $facets = null;

			/**
			 * Stub allOf composition column.
			 *
			 * @var array<int, mixed>|null
			 */
			protected ?array $allOf = null;

			/**
			 * Stub oneOf composition column.
			 *
			 * @var array<int, mixed>|null
			 */
			protected ?array $oneOf = null;

			/**
			 * Stub anyOf composition column.
			 *
			 * @var array<int, mixed>|null
			 */
			protected ?array $anyOf = null;

			/**
			 * Stub searchable flag column.
			 *
			 * @var bool
			 */
			protected bool $searchable = true;

			/**
			 * Return the entity id.
			 *
			 * @return int
			 */
			public function getId(): int {
				return (int)($this->id ?? 0);
			}//end getId()

			/**
			 * Return the schema's `configuration` map (mirrors the real OR
			 * Schema::getConfiguration()).
			 *
			 * @return array<string, mixed>|null
			 */
			public function getConfiguration(): ?array {
				return $this->configuration;
			}//end getConfiguration()

			/**
			 * Set the schema's `configuration` map (mirrors the real OR
			 * Schema::setConfiguration() — no validation in the stub).
			 *
			 * @param array<string, mixed>|string|null $configuration Configuration payload.
			 *
			 * @return void
			 */
			public function setConfiguration($configuration): void {
				if (is_string($configuration) === true) {
					$decoded = json_decode($configuration, true);
					$configuration = (json_last_error() === JSON_ERROR_NONE) ? $decoded : null;
				}

				$this->configuration = is_array($configuration) ? $configuration : null;
			}//end setConfiguration()

			/**
			 * Return the schema slug.
			 *
			 * @return string
			 */
			public function getSlug(): string {
				return (string)($this->slug ?? '');
			}//end getSlug()

			/**
			 * Return the schema title.
			 *
			 * @return string|null
			 */
			public function getTitle(): ?string {
				return $this->title;
			}//end getTitle()

			/**
			 * Return the schema description.
			 *
			 * @return string|null
			 */
			public function getDescription(): ?string {
				return $this->description;
			}//end getDescription()

			/**
			 * Return the schema's required property names.
			 *
			 * @return array<int, string>
			 */
			public function getRequired(): array {
				return ($this->required ?? []);
			}//end getRequired()

			/**
			 * Return the schema's personal property names (real interface since OR's export work).
			 *
			 * @return array<int, string>
			 */
			public function getPersonalProperties(): array {
				return [];
			}//end getPersonalProperties()

			/**
			 * Return the schema as an associative array (real interface method).
			 *
			 * @param \OCP\IURLGenerator $urlGenerator The URL generator
			 *
			 * @return array<string, mixed>
			 */
			public function getSchemaArray(\OCP\IURLGenerator $urlGenerator): array {
				return $this->jsonSerialize();
			}//end getSchemaArray()

			/**
			 * Return the schema's JSON Schema `properties` map.
			 *
			 * @return array<string, mixed>
			 */
			public function getProperties(): array {
				return ($this->properties ?? []);
			}//end getProperties()

			/**
			 * Return the schema version (mirrors the real OR Schema::getVersion).
			 *
			 * @return string
			 */
			public function getVersion(): string {
				return (string)($this->version ?? '');
			}//end getVersion()

			/**
			 * @param array<int, string>|string|null $required A list or JSON string.
			 *
			 * @return void
			 */
			public function setRequired(array|string|null $required): void {
				if (is_string($required) === true) {
					$required = json_decode($required, true);
				}

				$this->required = is_array($required) === true ? $required : [];
			}//end setRequired()

			/**
			 * @return bool Always false: the stub carries no property authorization.
			 */
			public function hasPropertyAuthorization(): bool {
				return false;
			}//end hasPropertyAuthorization()

			/**
			 * @param string $propertyName The property name.
			 *
			 * @return array<string, mixed>|null Always null.
			 */
			public function getPropertyAuthorization(string $propertyName): ?array {
				return null;
			}//end getPropertyAuthorization()

			/**
			 * @return array<string, mixed> Always empty.
			 */
			public function getPropertiesWithAuthorization(): array {
				return [];
			}//end getPropertiesWithAuthorization()

			/**
			 * @return bool Whether a property is marked writeOnly.
			 */
			public function hasWriteOnlyProperties(): bool {
				return $this->getWriteOnlyProperties() !== [];
			}//end hasWriteOnlyProperties()

			/**
			 * @return array<int, string> The writeOnly property names.
			 */
			public function getWriteOnlyProperties(): array {
				return $this->propertyNamesWith('writeOnly');
			}//end getWriteOnlyProperties()

			/**
			 * @return bool Whether a writeOnly path exists.
			 */
			public function hasWriteOnlyPaths(): bool {
				return $this->hasWriteOnlyProperties();
			}//end hasWriteOnlyPaths()

			/**
			 * @return array<int, string> The writeOnly paths (top level only in the stub).
			 */
			public function getWriteOnlyPaths(): array {
				return $this->getWriteOnlyProperties();
			}//end getWriteOnlyPaths()

			/**
			 * @return bool Whether a property is marked encrypted.
			 */
			public function hasEncryptedProperties(): bool {
				return $this->getEncryptedProperties() !== [];
			}//end hasEncryptedProperties()

			/**
			 * @return array<int, string> The encrypted property names.
			 */
			public function getEncryptedProperties(): array {
				return $this->propertyNamesWith('encrypted');
			}//end getEncryptedProperties()

			/**
			 * @return array<string, mixed> Always empty.
			 */
			public function getArchive(): array {
				return [];
			}//end getArchive()

			/**
			 * @return array<int, string> The JSON-typed columns.
			 */
			public function getJsonFields(): array {
				return ['required', 'properties', 'configuration', 'facets', 'allOf', 'oneOf', 'anyOf'];
			}//end getJsonFields()

			/**
			 * @return bool Always true: the stub has no authorization block to reject.
			 */
			public function validateAuthorization(): bool {
				return true;
			}//end validateAuthorization()

			/**
			 * @param \OCA\OpenRegister\Kernel\Contracts\Value\GrantQuery $query The grant question.
			 *
			 * @return bool Always true: a schema without authorization is open.
			 */
			public function hasPermission(\OCA\OpenRegister\Kernel\Contracts\Value\GrantQuery $query): bool {
				return true;
			}//end hasPermission()

			/**
			 * @return bool True when the configuration marks the schema federatable.
			 */
			public function isFederatable(): bool {
				return (($this->getConfiguration() ?? [])['federatable'] ?? false) === true;
			}//end isFederatable()

			/**
			 * @return bool True when the schema declares preservation as enabled.
			 */
			public function isPreservationEnabled(): bool {
				$annotation = (($this->getConfiguration() ?? [])['x-openregister-preserve'] ?? null);
				if (is_array($annotation) === false) {
					return false;
				}

				return ($annotation['enabled'] ?? false) === true;
			}//end isPreservationEnabled()

			/**
			 * @param string $action The CRUD action.
			 *
			 * @return array<int, string> Always empty.
			 */
			public function getAuthorizedGroups(string $action): array {
				return [];
			}//end getAuthorizedGroups()

			/**
			 * @return array<string, mixed> The declared columns.
			 */
			public function jsonSerialize(): array {
				return [
					'id'            => $this->id,
					'slug'          => $this->slug,
					'title'         => $this->title,
					'description'   => $this->description,
					'version'       => $this->version,
					'icon'          => $this->icon,
					'required'      => $this->getRequired(),
					'properties'    => $this->getProperties(),
					'configuration' => $this->configuration,
				];
			}//end jsonSerialize()

			/**
			 * @param \OCP\IURLGenerator $urlGenerator Unused by the stub.
			 *
			 * @return \stdClass The schema as a JSON Schema object.
			 */
			public function getSchemaObject(\OCP\IURLGenerator $urlGenerator): \stdClass {
				return (object)[
					'type'       => 'object',
					'title'      => $this->title,
					'required'   => $this->getRequired(),
					'properties' => $this->getProperties(),
				];
			}//end getSchemaObject()

			/**
			 * @param string|null $slug The slug.
			 *
			 * @return void
			 */
			public function setSlug(?string $slug): void {
				$this->slug = $slug;
			}//end setSlug()

			/**
			 * @return string|null The icon.
			 */
			public function getIcon(): ?string {
				return $this->icon;
			}//end getIcon()

			/**
			 * @param string|null $icon The icon.
			 *
			 * @return void
			 */
			public function setIcon(?string $icon): void {
				$this->icon = $icon;
			}//end setIcon()

			/**
			 * @return array<int, string> The configured upsert keys.
			 */
			public function getUpsertKeys(): array {
				return (array)($this->configuration['upsertKeys'] ?? []);
			}//end getUpsertKeys()

			/**
			 * @return array<string, mixed>|null The calendar provider block.
			 */
			public function getCalendarProviderConfig(): ?array {
				return $this->configBlock('calendarProvider');
			}//end getCalendarProviderConfig()

			/**
			 * @return array<string, mixed>|null The object source block.
			 */
			public function getObjectSource(): ?array {
				return $this->configBlock('objectSource');
			}//end getObjectSource()

			/**
			 * @return array<int|string, mixed> The configured lenses.
			 */
			public function getLenses(): array {
				return (array)($this->configuration['lenses'] ?? []);
			}//end getLenses()

			/**
			 * @return array<string, mixed> The list presentation block.
			 */
			public function getListPresentation(): array {
				return (array)($this->configuration['listPresentation'] ?? []);
			}//end getListPresentation()

			/**
			 * @return array<string, mixed> The geo inheritance block.
			 */
			public function getGeoInheritance(): array {
				return (array)($this->configuration['geoInheritance'] ?? []);
			}//end getGeoInheritance()

			/**
			 * @return bool Whether Context Chat indexing is switched on.
			 */
			public function isContextChatIndexingEnabled(): bool {
				return ($this->configuration['contextChatIndexing'] ?? false) === true;
			}//end isContextChatIndexingEnabled()

			/**
			 * @return array<int, string> Always empty: the stub drops no annotation keys.
			 */
			public function consumeDroppedAnnotationKeys(): array {
				return [];
			}//end consumeDroppedAnnotationKeys()

			/**
			 * @return array<int|string, mixed> The configured link roles.
			 */
			public function getLinkRoles(): array {
				return (array)($this->configuration['linkRoles'] ?? []);
			}//end getLinkRoles()

			/**
			 * @return array<int|string, mixed> The configured party kinds.
			 */
			public function getPartyKinds(): array {
				return (array)($this->configuration['partyKinds'] ?? []);
			}//end getPartyKinds()

			/**
			 * @return array<string, mixed> The party annotation block.
			 */
			public function getPartyAnnotation(): array {
				return (array)($this->configuration['party'] ?? []);
			}//end getPartyAnnotation()

			/**
			 * @return array<int|string, mixed> The configured linked types.
			 */
			public function getLinkedTypes(): array {
				return (array)($this->configuration['linkedTypes'] ?? []);
			}//end getLinkedTypes()

			/**
			 * @return bool The searchable flag.
			 */
			public function isSearchable(): bool {
				return $this->searchable;
			}//end isSearchable()

			/**
			 * @param bool $searchable The searchable flag.
			 *
			 * @return void
			 */
			public function setSearchable(bool $searchable): void {
				$this->searchable = $searchable;
			}//end setSearchable()

			/**
			 * @return bool Whether the Smart Picker lists this schema.
			 */
			public function isSmartPickerEnabled(): bool {
				return ($this->configuration['smartPicker'] ?? true) !== false;
			}//end isSmartPickerEnabled()

			/**
			 * @param bool $smartPickerEnabled The Smart Picker flag.
			 *
			 * @return void
			 */
			public function setSmartPickerEnabled(bool $smartPickerEnabled): void {
				$this->configuration = array_merge(($this->configuration ?? []), ['smartPicker' => $smartPickerEnabled]);
			}//end setSmartPickerEnabled()

			/**
			 * @return bool Whether objects are append-only.
			 */
			public function isAppendOnly(): bool {
				return ($this->configuration['appendOnly'] ?? false) === true;
			}//end isAppendOnly()

			/**
			 * @return bool Always false: the stub has no archival annotation.
			 */
			public function hasArchivalAnnotation(): bool {
				return false;
			}//end hasArchivalAnnotation()

			/**
			 * @return bool Always false.
			 */
			public function isArchivingEnabled(): bool {
				return false;
			}//end isArchivingEnabled()

			/**
			 * @return array<int|string, mixed> Always empty.
			 */
			public function notSuppliedReasons(): array {
				return [];
			}//end notSuppliedReasons()

			/**
			 * @return string The title, else the slug.
			 */
			public function __toString(): string {
				return (string)($this->title ?? $this->slug ?? '');
			}//end __toString()

			/**
			 * @return array<string, mixed>|null The facet configuration.
			 */
			public function getFacets(): ?array {
				return $this->facets;
			}//end getFacets()

			/**
			 * @param array<string, mixed>|string|null $facets An array or JSON string.
			 *
			 * @return void
			 */
			public function setFacets(array|string|null $facets): void {
				if (is_string($facets) === true) {
					$facets = json_decode($facets, true);
				}

				$this->facets = is_array($facets) === true ? $facets : null;
			}//end setFacets()

			/**
			 * @return void
			 */
			public function regenerateFacetsFromProperties(): void {
				$this->facets = array_fill_keys(array_keys($this->getProperties()), []);
			}//end regenerateFacetsFromProperties()

			/**
			 * Stub of openregister's configuration-check hand-off: the stub never holds an unchecked configuration.
			 *
			 * @return array|null Always null.
			 */
			public function uncheckedConfiguration(): ?array {
				return null;
			}//end uncheckedConfiguration()

			/**
			 * Store the configuration the Core check accepted.
			 *
			 * @param array|null $configuration The checked configuration.
			 * @param array      $droppedKeys   Keys the check dropped (unused by the stub).
			 *
			 * @return void
			 */
			public function acceptCheckedConfiguration(?array $configuration, array $droppedKeys): void {
				$this->setConfiguration($configuration);
			}//end acceptCheckedConfiguration()

			/**
			 * @return bool Always false: the stub's authorization block counts as checked.
			 */
			public function authorizationUnchecked(): bool {
				return false;
			}//end authorizationUnchecked()

			/**
			 * @return void
			 */
			public function acceptCheckedAuthorization(): void {
			}//end acceptCheckedAuthorization()

			/**
			 * @return array<int, mixed>|null The allOf composition.
			 */
			public function getAllOf(): ?array {
				return $this->allOf;
			}//end getAllOf()

			/**
			 * @param array<int, mixed>|null $allOf The allOf composition.
			 *
			 * @return void
			 */
			public function setAllOf(?array $allOf): void {
				$this->allOf = $allOf;
			}//end setAllOf()

			/**
			 * @return array<int, mixed>|null The oneOf composition.
			 */
			public function getOneOf(): ?array {
				return $this->oneOf;
			}//end getOneOf()

			/**
			 * @param array<int, mixed>|null $oneOf The oneOf composition.
			 *
			 * @return void
			 */
			public function setOneOf(?array $oneOf): void {
				$this->oneOf = $oneOf;
			}//end setOneOf()

			/**
			 * @return array<int, mixed>|null The anyOf composition.
			 */
			public function getAnyOf(): ?array {
				return $this->anyOf;
			}//end getAnyOf()

			/**
			 * @param array<int, mixed>|null $anyOf The anyOf composition.
			 *
			 * @return void
			 */
			public function setAnyOf(?array $anyOf): void {
				$this->anyOf = $anyOf;
			}//end setAnyOf()

			/**
			 * @param array<int, object> $configurations Configuration entities.
			 *
			 * @return bool Always false: the stub has no configuration link.
			 */
			public function isManagedByConfiguration(array $configurations): bool {
				return false;
			}//end isManagedByConfiguration()

			/**
			 * The property names whose definition sets a flag to true.
			 *
			 * @param string $flag The property keyword, e.g. `writeOnly`.
			 *
			 * @return array<int, string> The property names.
			 */
			private function propertyNamesWith(string $flag): array {
				$names = [];
				foreach ($this->getProperties() as $name => $definition) {
					if (is_array($definition) === true && ($definition[$flag] ?? false) === true) {
						$names[] = (string)$name;
					}
				}

				return $names;
			}//end propertyNamesWith()

			/**
			 * One array block of the configuration, or null.
			 *
			 * @param string $key The configuration key.
			 *
			 * @return array<string, mixed>|null The block.
			 */
			private function configBlock(string $key): ?array {
				$block = ($this->configuration[$key] ?? null);
				return is_array($block) === true ? $block : null;
			}//end configBlock()

			/**
			 * The schema's preview URL template; the stub declares none.
			 *
			 * @return string|null Always null.
			 */
			public function getPreviewUrl(): ?string {
				return null;
			}//end getPreviewUrl()
		}//end class
	}

	if (class_exists(Flow::class, autoload: false) === false) {
		/**
		 * Stub Flow — the OpenRegister entity the flow ENGINE executes.
		 *
		 * ⚠️ Not to be confused with the `agentflow` OBJECT store in the hermiq
		 * register, which mirrors some definitions and drifts from this entity.
		 * The exporter and the seeder both address THIS.
		 *
		 * Note there is no `slug`: a flow is addressed by `uuid`, which is why
		 * `Application.flows[].flow` binds a UUID.
		 */
		class Flow extends \OCP\AppFramework\Db\Entity {

			/**
			 * The manual trigger, as OpenRegister names it.
			 */
			public const TRIGGER_MANUAL = 'manual';

			/**
			 * Stub uuid column.
			 *
			 * @var string|null
			 */
			protected ?string $uuid = null;

			/**
			 * Stub name column.
			 *
			 * @var string|null
			 */
			protected ?string $name = null;

			/**
			 * Stub description column.
			 *
			 * @var string|null
			 */
			protected ?string $description = null;

			/**
			 * Stub enabled column.
			 *
			 * @var boolean|null
			 */
			protected ?bool $enabled = false;

			/**
			 * Stub trigger column.
			 *
			 * @var string|null
			 */
			protected ?string $trigger = null;

			/**
			 * Stub triggerRegister column.
			 *
			 * @var string|null
			 */
			protected ?string $triggerRegister = null;

			/**
			 * Stub triggerSchema column.
			 *
			 * @var string|null
			 */
			protected ?string $triggerSchema = null;

			/**
			 * Stub cron column.
			 *
			 * @var string|null
			 */
			protected ?string $cron = null;

			/**
			 * Stub executionMode column.
			 *
			 * @var string|null
			 */
			protected ?string $executionMode = null;

			/**
			 * Stub nodes column.
			 *
			 * @var array|null
			 */
			protected ?array $nodes = null;

			/**
			 * Stub edges column.
			 *
			 * @var array|null
			 */
			protected ?array $edges = null;

			/**
			 * Stub limits column.
			 *
			 * @var array|null
			 */
			protected ?array $limits = null;

			/**
			 * Stub owning-app column.
			 *
			 * @var string|null
			 */
			protected ?string $app = null;

			/**
			 * Stub lifecycleStatus column: the head's draft or published state.
			 *
			 * @var string|null
			 */
			protected ?string $lifecycleStatus = 'draft';

			/**
			 * Stub application-slug column.
			 *
			 * @var string|null
			 */
			protected ?string $applicationSlug = null;
		}//end class
	}//end if

	if (class_exists(FlowMapper::class, autoload: false) === false) {
		/**
		 * Stub FlowMapper — the real one extends QBMapper, so the write surface
		 * is `insert`/`update`, NOT a `createFromArray`.
		 *
		 * Lookup is by UUID; the real mapper offers no slug lookup, because the
		 * entity has no slug.
		 */
		class FlowMapper {

			/**
			 * @param string $uuid The flow's UUID.
			 *
			 * @return Flow The flow.
			 */
			public function findByUuid(string $uuid): Flow {
				return new Flow();
			}//end findByUuid()

			/**
			 * @param Flow $entity The entity to insert.
			 *
			 * @return Flow The inserted entity.
			 */
			public function insert(Flow $entity): Flow {
				return $entity;
			}//end insert()

			/**
			 * @param Flow $entity The entity to update.
			 *
			 * @return Flow The updated entity.
			 */
			public function update(Flow $entity): Flow {
				return $entity;
			}//end update()
		}//end class
	}//end if

	if (class_exists(Source::class, autoload: false) === false) {
		/**
		 * Stub Source — `getType()` and `getAuthConfig()` declared so mocks and
		 * real stub objects agree; the real OR class resolves them via Entity::__call.
		 */
		class Source extends \OCP\AppFramework\Db\Entity {

			/**
			 * Stub type column (`database`, `api`, ...).
			 *
			 * @var string|null
			 */
			protected ?string $type = null;

			/**
			 * Stub auth configuration column.
			 *
			 * @var array<string, mixed>|null
			 */
			protected ?array $authConfig = null;

			/**
			 * Return the source type.
			 *
			 * @return string|null
			 */
			public function getType(): ?string {
				return $this->type;
			}//end getType()

			/**
			 * Return the auth configuration.
			 *
			 * @return array<string, mixed>|null
			 */
			public function getAuthConfig(): ?array {
				return $this->authConfig;
			}//end getAuthConfig()
		}//end class
	}//end if

	if (interface_exists(SourceMapperInterface::class, autoload: false) === false) {
		/**
		 * Stub SourceMapperInterface — the one method buildiq calls.
		 */
		interface SourceMapperInterface {
			/**
			 * Find a source by id or uuid without the caller's access filter.
			 *
			 * @param string $sourceId The Source id (digits) or uuid.
			 *
			 * @return Source|null
			 */
			public function findForSystem(string $sourceId): ?Source;
		}//end interface
	}//end if

	if (class_exists(Organisation::class, autoload: false) === false) {
		/**
		 * Stub Organisation — the uuid AppOrganisationGuard compares.
		 */
		class Organisation {
			/**
			 * Constructor.
			 *
			 * @param string|null $uuid The organisation uuid.
			 */
			public function __construct(private ?string $uuid = null) {
			}//end __construct()

			/**
			 * @return string|null
			 */
			public function getUuid(): ?string {
				return $this->uuid;
			}//end getUuid()
		}//end class
	}//end if

	if (class_exists(OrganisationMapper::class, autoload: false) === false) {
		/**
		 * Stub OrganisationMapper — the membership and hierarchy reads
		 * AppOrganisationGuard makes and the active-organisation read
		 * PageLayoutLayerStack makes, with the real mapper's signatures.
		 */
		class OrganisationMapper {
			/**
			 * @param string $userId The user.
			 *
			 * @return string|null The active organisation uuid.
			 */
			public function getActiveOrganisationUuidForUser(string $userId): ?string {
				return null;
			}//end getActiveOrganisationUuidForUser()

			/**
			 * @param string $userId The user.
			 *
			 * @return Organisation[]
			 */
			public function findByUserId(string $userId): array {
				return [];
			}//end findByUserId()

			/**
			 * @param string $organisationUuid The organisation.
			 *
			 * @return array<int, string> Parent uuids, direct parent first.
			 */
			public function findParentChain(string $organisationUuid): array {
				return [];
			}//end findParentChain()
		}//end class
	}//end if

	if (class_exists(RegisterMapper::class, autoload: false) === false) {
		/**
		 * Stub RegisterMapper — `find`/`createFromArray`/`update` call surface.
		 *
		 * Parameter names mirror the real OR mapper so callers passing
		 * `_multitenancy:` as a named argument resolve identically on both.
		 */
		class RegisterMapper {
			/**
			 * Signature mirrors the real OR RegisterMapper::find so callers
			 * passing `_rbac:` / `_multitenancy:` as named arguments resolve
			 * identically (the real mapper takes NO `_extend`/`published`).
			 *
			 * @return Register
			 */
			public function find(string|int $id, bool $_rbac = true, bool $_multitenancy = true): Register {
				return new Register();
			}//end find()

			/**
			 * Signature mirrors the real OR mapper (findAll(filters, _multitenancy);
			 * OpenRegister dropped the `_rbac` argument), so a caller still passing
			 * `_rbac:` fails here as it does against OpenRegister.
			 *
			 * @param array<string, mixed>|null $filters       Filter map (ignored).
			 * @param bool                      $_multitenancy Whether to scope to the active organisation (ignored).
			 *
			 * @return array<int, Register>
			 */
			public function findAll(array|null $filters = [], bool $_multitenancy = true): array {
				return [];
			}//end findAll()

			/**
			 * @param array<string, mixed> $object
			 *
			 * @return Register
			 */
			public function createFromArray(array $object): Register {
				return new Register();
			}//end createFromArray()

			/**
			 * @return \OCP\AppFramework\Db\Entity
			 */
			public function update(\OCP\AppFramework\Db\Entity $entity): \OCP\AppFramework\Db\Entity {
				return $entity;
			}//end update()
		}//end class
	}//end if

	if (class_exists(SchemaMapper::class, autoload: false) === false) {
		/**
		 * Stub SchemaMapper — `find`/`createFromArray` call surface.
		 *
		 * Parameter names mirror the real OR mapper (`_multitenancy:`, etc.).
		 */
		class SchemaMapper {
			/**
			 * Signature mirrors the real OR SchemaMapper::find (which takes
			 * `_extend` but NO `published` param), so callers passing
			 * `_multitenancy:` as a named argument resolve identically.
			 *
			 * @param array<int, string>|null $_extend Eager-load relations (ignored).
			 *
			 * @return Schema
			 */
			public function find(string|int $id, ?array $_extend = [], bool $_rbac = true, bool $_multitenancy = true): Schema {
				return new Schema();
			}//end find()

			/**
			 * @param array<string, mixed> $object
			 *
			 * @return Schema
			 */
			public function createFromArray(array $object): Schema {
				return new Schema();
			}//end createFromArray()

			/**
			 * Delete a schema (mirrors the real SchemaMapper::delete signature).
			 *
			 * @param \OCP\AppFramework\Db\Entity $entity The schema entity.
			 *
			 * @return Schema
			 */
			public function delete(\OCP\AppFramework\Db\Entity $entity): Schema {
				return new Schema();
			}//end delete()

			/**
			 * Update a schema entity (mirrors the real SchemaMapper::update
			 * signature — used by AutomationCompilerService to rewrite a
			 * schema's `configuration['x-openregister-notifications'/
			 * 'x-openregister-lifecycle']` in place).
			 *
			 * @param \OCP\AppFramework\Db\Entity $entity The schema entity.
			 *
			 * @return \OCP\AppFramework\Db\Entity
			 */
			public function update(\OCP\AppFramework\Db\Entity $entity): \OCP\AppFramework\Db\Entity {
				return $entity;
			}//end update()

			/**
			 * Resolve schema slugs to ids (mirrors the real
			 * SchemaMapper::findIdsBySlugs signature — used by
			 * ApplicationDeletionService to compare a slug-referenced schema
			 * against ids other registers hold).
			 *
			 * @param array<int, string> $slugs Schema slugs to resolve.
			 *
			 * @return array<string, array<int, string>> Lower-cased slug => matching ids.
			 */
			public function findIdsBySlugs(array $slugs): array {
				return [];
			}//end findIdsBySlugs()
		}//end class
	}//end if

	if (class_exists(AuditTrail::class, autoload: false) === false) {
		/**
		 * Stub AuditTrail entity — returned by AuditTrailMapper::createAuditTrailEntry.
		 */
		class AuditTrail extends \OCP\AppFramework\Db\Entity {
			/**
			 * The uuid of the object the row is about.
			 *
			 * @var string|null
			 */
			protected ?string $objectUuid = null;

			/**
			 * The action (create, update, delete, read, or a named event).
			 *
			 * @var string|null
			 */
			protected ?string $action = null;

			/**
			 * The user id.
			 *
			 * @var string|null
			 */
			protected ?string $user = null;

			/**
			 * The user's display name.
			 *
			 * @var string|null
			 */
			protected ?string $userName = null;

			/**
			 * When the row was written.
			 *
			 * @var \DateTime|null
			 */
			protected ?\DateTime $created = null;
		}//end class
	}

	if (class_exists(AuditTrailMapper::class, autoload: false) === false) {
		/**
		 * Stub AuditTrailMapper — call surface covering the methods used by
		 * Buildiq services. `getDistinctActorCount` is the new aggregation
		 * delivered by `openregister-distinct-actor-aggregation`; declaring
		 * it here lets the unit tests mock it before the OR floor lands.
		 */
		class AuditTrailMapper {
			/**
			 * Record a non-CRUD action on one object.
			 *
			 * @param \OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent $event The object, action and context.
			 *
			 * @return AuditTrail
			 */
			public function recordObjectEvent(\OCA\OpenRegister\Db\AuditTrail\ObjectAuditEvent $event): AuditTrail {
				return new AuditTrail();
			}//end recordObjectEvent()

			/**
			 * Audit rows matching the filters, in the given order (the real signature).
			 *
			 * @param int|null                  $limit   The most rows.
			 * @param int|null                  $offset  Rows to skip.
			 * @param array<string,mixed>|null  $filters Filters keyed by column (e.g. `object_uuid`).
			 * @param array<string,string>|null $sort    Sort keyed by column.
			 * @param string|null               $search  A search on the changed field.
			 *
			 * @return array<int,AuditTrail>
			 */
			public function findAll(
				int|null $limit=null,
				int|null $offset=null,
				array|null $filters=[],
				array|null $sort=['created' => 'DESC'],
				string|null $search=null,
			): array {
				return [];
			}//end findAll()

			/**
			 * @param array<int> $schemaIds Schema IDs to aggregate over.
			 * @param int $hours Window in hours.
			 *
			 * @return int Distinct actor count.
			 */
			public function getDistinctActorCount(array $schemaIds, int $hours): int {
				return 0;
			}//end getDistinctActorCount()

			/**
			 * @param array<int> $schemaIds Schema IDs to aggregate over.
			 *
			 * @return array<int, array<string, int>>
			 */
			public function getStatisticsGroupedBySchema(array $schemaIds): array {
				return [];
			}//end getStatisticsGroupedBySchema()

			/**
			 * @return array{labels: array<int, string>, series: array<int, array{name: string, data: array<int, int>}>}
			 */
			public function getActionChartData(?\DateTime $from = null, ?\DateTime $till = null, ?int $registerId = null, ?int $schemaId = null): array {
				return ['labels' => [], 'series' => []];
			}//end getActionChartData()
		}//end class
	}//end if

	if (class_exists(ApprovalChain::class, autoload: false) === false) {
		/**
		 * Stub ApprovalChain (automation-approval-steps) — declares
		 * getId()/getName()/getStepsArray()/getEnabled() explicitly (real
		 * methods, not Entity::__call magic) so PHPUnit 10's
		 * `createMock()->method(...)` can configure them without
		 * `addMethods()` (removed in PHPUnit 10) — same rationale as
		 * Schema/Register above.
		 */
		class ApprovalChain extends \OCP\AppFramework\Db\Entity {
			/**
			 * Stub name column.
			 *
			 * @var string|null
			 */
			protected ?string $name = null;

			/**
			 * Stub schema-id column.
			 *
			 * @var int|null
			 */
			protected ?int $schemaId = null;

			/**
			 * Stub steps column (JSON-encoded).
			 *
			 * @var string|null
			 */
			protected ?string $steps = null;

			/**
			 * Stub enabled column.
			 *
			 * @var bool
			 */
			protected bool $enabled = true;

			/**
			 * @return int
			 */
			public function getId(): int {
				return (int)($this->id ?? 0);
			}//end getId()

			/**
			 * @return string|null
			 */
			public function getName(): ?string {
				return $this->name;
			}//end getName()

			/**
			 * @param string|null $name The chain name.
			 *
			 * @return void
			 */
			public function setName(?string $name): void {
				$this->name = $name;
			}//end setName()

			/**
			 * @return int|null
			 */
			public function getSchemaId(): ?int {
				return $this->schemaId;
			}//end getSchemaId()

			/**
			 * @param int|null $schemaId The owning schema id.
			 *
			 * @return void
			 */
			public function setSchemaId(?int $schemaId): void {
				$this->schemaId = $schemaId;
			}//end setSchemaId()

			/**
			 * @return array<int, array<string, mixed>>
			 */
			public function getStepsArray(): array {
				if ($this->steps === null) {
					return [];
				}

				return (json_decode($this->steps, true) ?? []);
			}//end getStepsArray()

			/**
			 * @param array<int, array<string, mixed>>|string|null $steps The chain's step definitions.
			 *
			 * @return void
			 */
			public function setSteps($steps): void {
				$this->steps = is_array($steps) ? json_encode($steps) : $steps;
			}//end setSteps()

			/**
			 * @return bool
			 */
			public function getEnabled(): bool {
				return $this->enabled;
			}//end getEnabled()

			/**
			 * @param bool $enabled Whether the chain is active.
			 *
			 * @return void
			 */
			public function setEnabled(bool $enabled): void {
				$this->enabled = $enabled;
			}//end setEnabled()
		}//end class
	}//end if

	if (class_exists(TaskSequence::class, autoload: false) === false) {
		/**
		 * Stub TaskSequence — the openregister #3302 replacement for ApprovalChain.
		 */
		class TaskSequence extends \OCP\AppFramework\Db\Entity {

			/**
			 * Stub chain-key column.
			 *
			 * @var string|null
			 */
			protected ?string $chainKey = null;

			/**
			 * Stub anchor-object column.
			 *
			 * @var string|null
			 */
			protected ?string $anchorObjectUuid = null;

			/**
			 * Stub status column.
			 *
			 * @var string|null
			 */
			protected ?string $status = null;
		}//end class
	}//end if

	if (class_exists(Task::class, autoload: false) === false) {
		/**
		 * Stub Task — the openregister #3302 replacement for ApprovalStep.
		 */
		class Task extends \OCP\AppFramework\Db\Entity implements \OCA\OpenRegister\Kernel\Contracts\TaskInterface {

			/**
			 * Stub object column.
			 *
			 * @var string|null
			 */
			protected ?string $objectUuid = null;

			/**
			 * Stub sequence column.
			 *
			 * @var string|null
			 */
			protected ?string $sequenceUuid = null;

			/**
			 * Stub lifecycle state column.
			 *
			 * @var string|null
			 */
			protected ?string $state = null;

			/**
			 * Stub outcome column.
			 *
			 * @var string|null
			 */
			protected ?string $outcome = null;

			/**
			 * Whether the task will never move again.
			 *
			 * @return bool True for the terminal states of the real lifecycle.
			 */
			public function isInTerminalState(): bool {
				return in_array($this->state, ['completed', 'terminated', 'disabled'], true);
			}//end isInTerminalState()

			/**
			 * Hydrate the declared columns from an array.
			 *
			 * @param array<string, mixed> $object Data to hydrate from.
			 *
			 * @return self This task.
			 */
			public function hydrate(array $object): self {
				foreach (['id', 'objectUuid', 'sequenceUuid', 'state'] as $field) {
					if (array_key_exists($field, $object) === true) {
						$this->$field = $object[$field];
					}
				}

				return $this;
			}//end hydrate()

			/**
			 * Serialise the declared columns.
			 *
			 * @return array<string, mixed> The task as plain data.
			 */
			public function jsonSerialize(): array {
				return [
					'id'           => $this->id,
					'objectUuid'   => $this->objectUuid,
					'sequenceUuid' => $this->sequenceUuid,
					'state'        => $this->state,
				];
			}//end jsonSerialize()
		}//end class
	}//end if

	if (class_exists(TaskSequenceMapper::class, autoload: false) === false) {
		/**
		 * Stub TaskSequenceMapper — the openregister #3302 replacement for the
		 * retired ApprovalStepMapper's per-object lookup.
		 */
		class TaskSequenceMapper {

			/**
			 * Stub: sequences already opened for this anchor + template.
			 *
			 * @param string $anchorObjectUuid The object the approval is about.
			 * @param string $templateId       The compiled template id.
			 *
			 * @return array<int, object> The matching sequences.
			 */
			public function findForAnchor(string $anchorObjectUuid, string $templateId): array {
				return [];
			}//end findForAnchor()

			/**
			 * Stub: load one sequence by uuid.
			 *
			 * @param string $uuid The sequence uuid.
			 *
			 * @return TaskSequence The sequence.
			 */
			public function findByUuid(string $uuid): TaskSequence {
				return new TaskSequence();
			}//end findByUuid()

			/**
			 * Stub: the newest sequence for a template, across every anchor.
			 *
			 * @param string $templateId The compiled template id.
			 *
			 * @return TaskSequence|null The newest sequence, or null.
			 */
			public function findNewestForTemplate(string $templateId): ?TaskSequence {
				return null;
			}//end findNewestForTemplate()
		}//end class
	}//end if

	if (class_exists(ApprovalChainMapper::class, autoload: false) === false) {
		/**
		 * Stub ApprovalChainMapper — call surface only; tests mock the methods.
		 */
		class ApprovalChainMapper {
			/**
			 * @return ApprovalChain
			 */
			public function find(int $id): ApprovalChain {
				return new ApprovalChain();
			}//end find()

			/**
			 * @return array<int, ApprovalChain>
			 */
			public function findAll(?int $limit = null, ?int $offset = null): array {
				return [];
			}//end findAll()

			/**
			 * @return array<int, ApprovalChain>
			 */
			public function findBySchema(int $schemaId): array {
				return [];
			}//end findBySchema()

			/**
			 * @return ApprovalChain|null
			 */
			public function findBySchemaAndName(int $schemaId, string $name): ?ApprovalChain {
				return null;
			}//end findBySchemaAndName()

			/**
			 * @param array<string, mixed> $data
			 *
			 * @return ApprovalChain
			 */
			public function createFromArray(array $data): ApprovalChain {
				return new ApprovalChain();
			}//end createFromArray()

			/**
			 * @param array<string, mixed> $data
			 *
			 * @return ApprovalChain
			 */
			public function updateFromArray(int $id, array $data): ApprovalChain {
				return new ApprovalChain();
			}//end updateFromArray()

			/**
			 * @return ApprovalChain
			 */
			public function delete(\OCP\AppFramework\Db\Entity $entity): ApprovalChain {
				return new ApprovalChain();
			}//end delete()
		}//end class
	}//end if

	if (class_exists(ApprovalStep::class, autoload: false) === false) {
		/**
		 * Stub ApprovalStep (automation-approval-steps) — declares real
		 * getters (see ApprovalChain docblock above for rationale).
		 */
		class ApprovalStep extends \OCP\AppFramework\Db\Entity {
			/**
			 * Stub chain-id column.
			 *
			 * @var int|null
			 */
			protected ?int $chainId = null;

			/**
			 * Stub object-uuid column.
			 *
			 * @var string|null
			 */
			protected ?string $objectUuid = null;

			/**
			 * Stub step-order column.
			 *
			 * @var int
			 */
			protected int $stepOrder = 0;

			/**
			 * Stub role column.
			 *
			 * @var string|null
			 */
			protected ?string $role = null;

			/**
			 * Stub status column.
			 *
			 * @var string|null
			 */
			protected ?string $status = 'pending';

			/**
			 * Stub decided-by column.
			 *
			 * @var string|null
			 */
			protected ?string $decidedBy = null;

			/**
			 * Stub comment column.
			 *
			 * @var string|null
			 */
			protected ?string $comment = null;

			/**
			 * Stub requester-id column.
			 *
			 * @var string|null
			 */
			protected ?string $requesterId = null;

			/**
			 * @return int
			 */
			public function getId(): int {
				return (int)($this->id ?? 0);
			}//end getId()

			/**
			 * @return int|null
			 */
			public function getChainId(): ?int {
				return $this->chainId;
			}//end getChainId()

			/**
			 * @param int|null $chainId The owning chain id.
			 *
			 * @return void
			 */
			public function setChainId(?int $chainId): void {
				$this->chainId = $chainId;
			}//end setChainId()

			/**
			 * @return string|null
			 */
			public function getObjectUuid(): ?string {
				return $this->objectUuid;
			}//end getObjectUuid()

			/**
			 * @param string|null $objectUuid The target object's uuid.
			 *
			 * @return void
			 */
			public function setObjectUuid(?string $objectUuid): void {
				$this->objectUuid = $objectUuid;
			}//end setObjectUuid()

			/**
			 * @return int
			 */
			public function getStepOrder(): int {
				return $this->stepOrder;
			}//end getStepOrder()

			/**
			 * @param int $stepOrder The step's order within its chain.
			 *
			 * @return void
			 */
			public function setStepOrder(int $stepOrder): void {
				$this->stepOrder = $stepOrder;
			}//end setStepOrder()

			/**
			 * @return string|null
			 */
			public function getRole(): ?string {
				return $this->role;
			}//end getRole()

			/**
			 * @param string|null $role The required NC group id.
			 *
			 * @return void
			 */
			public function setRole(?string $role): void {
				$this->role = $role;
			}//end setRole()

			/**
			 * @return string|null
			 */
			public function getStatus(): ?string {
				return $this->status;
			}//end getStatus()

			/**
			 * @param string|null $status The step's decision status.
			 *
			 * @return void
			 */
			public function setStatus(?string $status): void {
				$this->status = $status;
			}//end setStatus()

			/**
			 * @return string|null
			 */
			public function getDecidedBy(): ?string {
				return $this->decidedBy;
			}//end getDecidedBy()

			/**
			 * @return string|null
			 */
			public function getComment(): ?string {
				return $this->comment;
			}//end getComment()

			/**
			 * @return string|null
			 */
			public function getRequesterId(): ?string {
				return $this->requesterId;
			}//end getRequesterId()

			/**
			 * @param string|null $requesterId Uid of the user whose transition provisioned this step.
			 *
			 * @return void
			 */
			public function setRequesterId(?string $requesterId): void {
				$this->requesterId = $requesterId;
			}//end setRequesterId()
		}//end class
	}//end if

	if (class_exists(ApprovalStepMapper::class, autoload: false) === false) {
		/**
		 * Stub ApprovalStepMapper — call surface only; tests mock the methods.
		 */
		class ApprovalStepMapper {
			/**
			 * @return ApprovalStep
			 */
			public function find(int $id): ApprovalStep {
				return new ApprovalStep();
			}//end find()

			/**
			 * @return array<int, ApprovalStep>
			 */
			public function findByChainAndObject(int $chainId, string $objectUuid): array {
				return [];
			}//end findByChainAndObject()

			/**
			 * @return array<int, ApprovalStep>
			 */
			public function findPendingByRole(string $role): array {
				return [];
			}//end findPendingByRole()

			/**
			 * @return array<int, ApprovalStep>
			 */
			public function findByObjectUuid(string $objectUuid): array {
				return [];
			}//end findByObjectUuid()

			/**
			 * @param array<string, mixed> $filters
			 *
			 * @return array<int, ApprovalStep>
			 */
			public function findAllFiltered(array $filters = [], ?int $limit = null, ?int $offset = null): array {
				return [];
			}//end findAllFiltered()

			/**
			 * @return array<int, ApprovalStep>
			 */
			public function findByChain(int $chainId): array {
				return [];
			}//end findByChain()

			/**
			 * @param array<string, mixed> $data
			 *
			 * @return ApprovalStep
			 */
			public function createFromArray(array $data): ApprovalStep {
				return new ApprovalStep();
			}//end createFromArray()

			/**
			 * @return int
			 */
			public function deleteByChainAndObject(int $chainId, string $objectUuid): int {
				return 0;
			}//end deleteByChainAndObject()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Service\Task {
	if (class_exists(ApprovalPositionForm::class, autoload: false) === false) {
		/**
		 * Stub ApprovalPositionForm — present on an OpenRegister that carries an
		 * approval position's form into the tasks it opens
		 * (approval-position-task-form). Buildiq only checks that it exists.
		 */
		final class ApprovalPositionForm {
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Service {

	use OCA\OpenRegister\Kernel\Contracts\Value\LockRequest;
	use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
	use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
	use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
	use OCA\OpenRegister\Kernel\Contracts\Value\UnlockRequest;

	if (class_exists(ObjectService::class, autoload: false) === false) {
		/**
		 * Stub ObjectService — call surface only; tests mock the methods.
		 *
		 * Method + parameter names mirror the real OR service so callers passing
		 * named arguments (`query:`, `id:`, `object:`, `register:`, `schema:`,
		 * `config:`, `filters:`, `registerSlug:`, `schemaSlug:`) resolve the same
		 * way against the stub and the real class, and so PHPUnit's return-type
		 * checks (`find(): ?ObjectEntity`, `saveObject(): ObjectEntity`) catch a
		 * test that wires those to return a plain array.
		 */
		class ObjectService {
			/**
			 * @param array<string, mixed> $query
			 * @param array<int, int>|null $ids
			 * @param array<int, string>|null $views
			 *
			 * @return array<int, mixed>|int
			 */
			public function searchObjects(array $query = [], bool $_rbac = true, bool $_multitenancy = true, ?array $ids = null, ?string $uses = null, ?array $views = null): array|int {
				return [];
			}//end searchObjects()

			/**
			 * @param array<string, mixed> $filters
			 *
			 * @return array<int, mixed>|int
			 */
			public function searchObjectsBySlug(string $registerSlug, string $schemaSlug, array $filters = [], bool $_rbac = true, bool $_multitenancy = true): array|int {
				return [];
			}//end searchObjectsBySlug()

			/**
			 * @param array<int, string>|null $_extend
			 *
			 * @return \OCA\OpenRegister\Db\ObjectEntity|null
			 */
			public function find(int|string $id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true): ?\OCA\OpenRegister\Db\ObjectEntity {
				return null;
			}//end find()

			/**
			 * @param array<string, mixed> $config
			 *
			 * @return array<int, mixed>
			 */
			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				return [];
			}//end findAll()

			/**
			 * @param array<string, mixed>|\OCA\OpenRegister\Db\ObjectEntity $object
			 * @param array<int, string>|null $extend
			 * @param array<string, mixed>|null $uploadedFiles
			 *
			 * @return \OCA\OpenRegister\Db\ObjectEntity
			 */
			public function saveObject(array|\OCA\OpenRegister\Db\ObjectEntity $object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): \OCA\OpenRegister\Db\ObjectEntity {
				return new \OCA\OpenRegister\Db\ObjectEntity();
			}//end saveObject()

			/**
			 * @return bool
			 */
			public function deleteObject(ObjectDeletion $deletion, bool $_rbac = true, bool $_multitenancy = true, bool $_retentionSweep = false): bool {
				return true;
			}//end deleteObject()

			/**
			 * @return array<string, mixed>
			 */
			public function lockObject(LockRequest $request): array {
				return [];
			}//end lockObject()

			/**
			 * @return bool
			 */
			public function unlockObject(UnlockRequest $request): bool {
				return true;
			}//end unlockObject()

			/**
			 * Stub setter for the current register context. Signature mirrors
			 * the real OR service `setRegister(Register|string|int): static`.
			 *
			 * @param \OCA\OpenRegister\Db\Register|string|int $register Register reference.
			 *
			 * @return static
			 */
			public function setRegister(\OCA\OpenRegister\Db\Register|string|int $register): static {
				return $this;
			}//end setRegister()

			/**
			 * Stub setter for the current schema context. Signature mirrors
			 * the real OR service `setSchema(Schema|string|int): static`.
			 *
			 * @param \OCA\OpenRegister\Db\Schema|string|int $schema Schema reference.
			 *
			 * @return static
			 */
			public function setSchema(\OCA\OpenRegister\Db\Schema|string|int $schema): static {
				return $this;
			}//end setSchema()

			/**
			 * Stub object count — returns 0 by default.
			 *
			 * @param array<string, mixed> $config Optional config.
			 *
			 * @return int
			 */
			public function count(array $config = []): int {
				return 0;
			}//end count()

			/**
			 * Stub system-context elevation. Mirrors the real OR
			 * `ObjectService::runAsSystem(callable): mixed` — the stub simply
			 * invokes the callable and returns its result, matching the real
			 * implementation's contract from the caller's point of view (no
			 * elevation is actually enforced by the stub since it has no RBAC
			 * to bypass).
			 *
			 * @param callable $operation The trusted operation to execute.
			 *
			 * @return mixed Whatever the callable returns.
			 */
			public function runAsSystem(callable $operation): mixed {
				return $operation();
			}//end runAsSystem()
		}//end class
	}//end if

	if (class_exists(ConfigurationService::class, autoload: false) === false) {
		/**
		 * Stub ConfigurationService — `importFromApp` call surface.
		 */
		class ConfigurationService {
			/**
			 * @param array<string, mixed> $data
			 *
			 * @return array<string, mixed>
			 */
			public function importFromApp(string $appId, array $data, string $version, bool $force = false): array {
				return [];
			}//end importFromApp()
		}//end class
	}

	if (class_exists(RegisterService::class, autoload: false) === false) {
		/**
		 * Stub RegisterService — `find`/`delete` call surface used by
		 * ApplicationVersionService and MigrateToVersionedModel.
		 */
		class RegisterService {
			/**
			 * @return \OCA\OpenRegister\Db\Register
			 */
			public function delete(\OCA\OpenRegister\Db\Register $register): \OCA\OpenRegister\Db\Register {
				return $register;
			}//end delete()

			/**
			 * @param array<int, string>|null $_extend
			 *
			 * @return \OCA\OpenRegister\Db\Register
			 */
			public function find(int|string $id, ?array $_extend = [], bool $_multitenancy = true): \OCA\OpenRegister\Db\Register {
				return new \OCA\OpenRegister\Db\Register();
			}//end find()
		}//end class
	}//end if

	if (class_exists(SecurityService::class, autoload: false) === false) {
		/**
		 * Stub SecurityService — no-op SSRF guard for unit-test isolation.
		 *
		 * NOTE (ADR-080): the store client that used to need this — this app's
		 * RemoteTemplateStoreService — has moved to OpenRegister as
		 * GenericStoreService, and StoreControllerTest now mocks that service
		 * outright, so no guard fires on the store path here any more.
		 *
		 * Keep this stub aware of what it costs: a no-op guard means any test
		 * relying on it is NOT exercising the real SSRF check, so an "SSRF
		 * negative control" written against it would pass whatever the guard
		 * does. The real guard is exercised in OpenRegister's
		 * GenericStoreServiceTest, which uses literal public IPs rather than
		 * fixture hostnames precisely so the guard can run for real (a
		 * made-up hostname does not resolve, and the guard fails CLOSED — so
		 * every case would be rejected and the negative controls would pass
		 * for the wrong reason).
		 *
		 * Other suites may still call `SecurityService::assertSafeFetchUrl()`
		 * with `.test` / `.example.test` fixture hostnames, which perform real
		 * DNS lookups that fail; the stub keeps those reaching their mock
		 * HttpClient layer.
		 *
		 * Defining the stub here (in the Service namespace, loaded by bootstrap-unit.php
		 * BEFORE the OR PSR-4 path is searched) satisfies the `class_exists()` check
		 * without triggering a DNS lookup, so the mock HttpClient layer is reached.
		 */
		class SecurityService {
			/**
			 * Scheme-only SSRF guard for unit-test isolation.
			 *
			 * Mirrors the real SecurityService logic for scheme validation (rejects
			 * non-http/https URLs with the same exception) and for a literal IP
			 * host, but skips DNS resolution of a host name, which fails for
			 * `.test` / `.example.test` hostnames used in fixtures.
			 *
			 * @param string $url The URL to guard.
			 *
			 * @return void
			 *
			 * @throws \InvalidArgumentException For non-http/https or malformed URLs.
			 */
			public static function assertSafeFetchUrl(string $url): void {
				$parts = parse_url($url);
				if ($parts === false || empty($parts['scheme']) === true || empty($parts['host']) === true) {
					throw new \InvalidArgumentException('Invalid or malformed URL.');
				}

				$scheme = strtolower($parts['scheme']);
				if (in_array($scheme, ['http', 'https'], true) === false) {
					throw new \InvalidArgumentException('Only http and https URLs are allowed.');
				}

				// A literal IP host is checked exactly as the real guard checks
				// it, since that needs no DNS: loopback, private (RFC-1918 / ULA)
				// and reserved or link-local ranges (cloud metadata) are refused.
				// The real guard also refuses a bracketed IPv6 literal, because
				// it cannot resolve it; the stub refuses it by its range instead.
				$host = trim($parts['host'], '[]');
				if (filter_var($host, FILTER_VALIDATE_IP) !== false
					&& filter_var($host, FILTER_VALIDATE_IP, (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) === false
				) {
					throw new \InvalidArgumentException('URL resolves to a non-public address and cannot be fetched.');
				}

				// DNS resolution of a host name is intentionally skipped in the unit-test stub.
			}//end assertSafeFetchUrl()
		}//end class
	}//end if

	if (class_exists(FileService::class, autoload: false) === false) {
		/**
		 * Stub FileService — `getFile` call surface used by IconService.
		 *
		 * The real OR FileService wraps Nextcloud Files and returns an
		 * OCP\Files\File node.  Tests mock `getFile()` to return a mock
		 * File node or to throw, so only the method signature needs to
		 * match here.
		 */
		class FileService {
			/**
			 * Retrieve a file attached to an object.
			 *
			 * Signature mirrors the real OCA\OpenRegister\Service\FileService::getFile:
			 * `$object` is an ObjectEntity OR a UUID string (passing the entity lets OR
			 * skip a scan of every magic table), and the return is nullable. The stub
			 * previously declared `string $object`, so passing the entity — the whole
			 * point of the performance fix — threw a TypeError in tests only while prod
			 * worked. A stub that narrows the real signature hides the bug it should catch.
			 *
			 * @param \OCA\OpenRegister\Db\ObjectEntity|string|null $object The owning object or its UUID.
			 * @param string|int $file File name / path, or NC file id.
			 *
			 * @return \OCP\Files\File|null The file node, or null when not found.
			 */
			public function getFile(\OCA\OpenRegister\Db\ObjectEntity|string|null $object = null, string|int $file = ''): ?\OCP\Files\File {
				// Stub — tests mock this method; real implementation is in OR.
				throw new \RuntimeException('FileService::getFile stub — must be mocked in tests.');
			}//end getFile()
		}//end class
	}//end if

	if (class_exists(ApprovalChainAnnotationInstaller::class, autoload: false) === false) {
		/**
		 * Stub ApprovalChainAnnotationInstaller — compiles a schema's
		 * `x-openregister-approval-chains` declaration into a task template
		 * (openregister #3302).
		 */
		class ApprovalChainAnnotationInstaller {

			/**
			 * Stub: compile one declared chain into a template.
			 *
			 * @param object $schema   The schema carrying the declaration.
			 * @param string $chainKey The declared chain name.
			 *
			 * @return array<string, mixed>|null The compiled template, or null.
			 */
			public function compile(object $schema, string $chainKey): ?array {
				return null;
			}//end compile()

			/**
			 * Stub: the deterministic template id for a schema + chain key.
			 *
			 * @param int    $schemaId The schema id.
			 * @param string $chainKey The declared chain name.
			 *
			 * @return string The template id.
			 */
			public function templateIdFor(int $schemaId, string $chainKey): string {
				return '';
			}//end templateIdFor()
		}//end class
	}//end if

	if (class_exists(ApprovalService::class, autoload: false) === false) {
		/**
		 * Stub ApprovalService (automation-approval-steps) — call surface
		 * only; tests mock the methods.
		 */
		class ApprovalService {
			/**
			 * @param array<int, array<string, mixed>>|null $stepsOverride
			 *
			 * @return array<int, \OCA\OpenRegister\Db\ApprovalStep>
			 */
			public function initializeChain(
				\OCA\OpenRegister\Db\ApprovalChain $chain,
				string $objectUuid,
				?string $requesterId = null,
				?array $stepsOverride = null,
			): array {
				return [];
			}//end initializeChain()

			/**
			 * @return array{step: \OCA\OpenRegister\Db\ApprovalStep, nextStep: \OCA\OpenRegister\Db\ApprovalStep|null, statusOnApprove: string}
			 */
			public function approveStep(int $stepId, string $userId, string $comment = ''): array {
				return ['step' => new \OCA\OpenRegister\Db\ApprovalStep(), 'nextStep' => null, 'statusOnApprove' => 'approved'];
			}//end approveStep()

			/**
			 * @return array{step: \OCA\OpenRegister\Db\ApprovalStep, statusOnReject: string}
			 */
			public function rejectStep(int $stepId, string $userId, string $comment = ''): array {
				return ['step' => new \OCA\OpenRegister\Db\ApprovalStep(), 'statusOnReject' => 'rejected'];
			}//end rejectStep()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Service\Task {

	if (class_exists(TaskState::class, autoload: false) === false) {
		/**
		 * Stub TaskState — owns which outcome values reject.
		 */
		class TaskState {

			/**
			 * Stub: is this outcome a rejecting one?
			 *
			 * @param string|null $outcome The outcome to classify.
			 *
			 * @return bool True when it rejects.
			 */
			public static function isRejectingOutcome(?string $outcome): bool {
				return in_array(strtolower(trim((string)$outcome)), ['rejected', 'denied', 'refused'], true);
			}//end isRejectingOutcome()
		}//end class
	}//end if

	if (class_exists(ResolvedChain::class, autoload: false) === false) {
		/**
		 * Stub ResolvedChain: a compiled approval template and its resolved amount tier.
		 */
		final class ResolvedChain {

			/**
			 * @param array<string, mixed>                  $template      The compiled template.
			 * @param array<int, array<string, mixed>>|null $tierPositions The resolved amount tier.
			 */
			public function __construct(
				public readonly array $template,
				public readonly ?array $tierPositions=null,
			) {
			}//end __construct()
		}//end class
	}//end if

	if (class_exists(SequenceAnchor::class, autoload: false) === false) {
		/**
		 * Stub SequenceAnchor: the object an approval is about, who asked and its register.
		 */
		final class SequenceAnchor {

			/**
			 * @param string      $objectUuid  The object the approval is about.
			 * @param string|null $requesterId Who asked.
			 * @param int|null    $registerId  The anchor's register.
			 * @param object|null $provenance  Optional flow provenance.
			 */
			public function __construct(
				public readonly string $objectUuid,
				public readonly ?string $requesterId=null,
				public readonly ?int $registerId=null,
				public readonly ?object $provenance=null,
			) {
			}//end __construct()
		}//end class
	}//end if

	if (class_exists(TaskSequenceService::class, autoload: false) === false) {
		/**
		 * Stub TaskSequenceService — opens an ordered task sequence from a
		 * compiled template; the openregister #3302 replacement for the retired
		 * ApprovalService::initializeChain().
		 */
		class TaskSequenceService {

			/**
			 * Stub: provision a sequence from a compiled template.
			 *
			 * @param ResolvedChain  $chain  The compiled template and the resolved amount tier.
			 * @param SequenceAnchor $anchor The object the approval is about and who asked.
			 *
			 * @return object The provisioned sequence.
			 */
			public function provision(ResolvedChain $chain, SequenceAnchor $anchor): object {
				return new \stdClass();
			}//end provision()
		}//end class
	}//end if

}

namespace OCA\OpenRegister\Service\Flow {

	if (class_exists(FlowService::class, autoload: false) === false) {
		/**
		 * Stub FlowService — the sanctioned single entry point for creating and
		 * reading flows (ADR-065), which FlowChannelProvisioner calls into. The
		 * `save()`/`find()` signatures mirror the real class so a caller passing
		 * the wrong argument shape fails identically against the stub and the
		 * real class.
		 */
		class FlowService {
			/**
			 * Persist a flow, creating it if `$uuid` is omitted.
			 *
			 * @param array<string, mixed> $data The flow payload.
			 * @param string|null $uuid The existing flow's uuid, when updating.
			 *
			 * @return \OCA\OpenRegister\Db\Flow The saved flow.
			 */
			public function save(array $data, ?string $uuid = null): \OCA\OpenRegister\Db\Flow {
				return new \OCA\OpenRegister\Db\Flow();
			}//end save()

			/**
			 * Look up a single flow by uuid.
			 *
			 * @param string $uuid The flow's uuid.
			 *
			 * @return \OCA\OpenRegister\Db\Flow The found flow.
			 */
			public function find(string $uuid): \OCA\OpenRegister\Db\Flow {
				return new \OCA\OpenRegister\Db\Flow();
			}//end find()

			/**
			 * Delete a flow by uuid.
			 *
			 * @param string $uuid The flow's uuid.
			 *
			 * @return void
			 */
			public function delete(string $uuid): void {
			}//end delete()

			/**
			 * Run a flow on behalf of an action whose right the caller already holds.
			 *
			 * @param string         $uuid    The flow uuid.
			 * @param FlowRunOptions $options The subject, context, sync and trigger.
			 *
			 * @return \OCA\OpenRegister\Db\FlowRun The queued run.
			 */
			public function runForAction(string $uuid, FlowRunOptions $options): \OCA\OpenRegister\Db\FlowRun {
				return new \OCA\OpenRegister\Db\FlowRun();
			}//end runForAction()
		}//end class
	}//end if

	if (class_exists(FlowRunOptions::class, autoload: false) === false) {
		/**
		 * Stub FlowRunOptions: the options of one flow run, as on OpenRegister main.
		 */
		final class FlowRunOptions {
			/**
			 * Name the options.
			 *
			 * @param array<string, mixed> $subject `{uuid, register, schema}` of the object.
			 * @param array<string, mixed> $context Run-level metadata.
			 * @param bool                 $sync    Whether the caller waits.
			 * @param string               $trigger The trigger.
			 */
			public function __construct(
				public readonly array $subject,
				public readonly array $context,
				public readonly bool $sync,
				public readonly string $trigger,
			) {
			}//end __construct()
		}//end class
	}//end if

	if (interface_exists(FlowVersionServiceInterface::class, autoload: false) === false) {
		/**
		 * Stub FlowVersionServiceInterface: the publish and draft calls a flow
		 * buildiq saves needs before its trigger is subscribed.
		 */
		interface FlowVersionServiceInterface {
			/**
			 * Publish the flow's head.
			 *
			 * @param \OCA\OpenRegister\Db\Flow $flow    The flow.
			 * @param mixed                     $options The publish options.
			 *
			 * @return mixed The published version.
			 */
			public function publish(\OCA\OpenRegister\Db\Flow $flow, mixed $options = null): mixed;

			/**
			 * Copy the published graph into a new draft.
			 *
			 * @param \OCA\OpenRegister\Db\Flow $flow The flow.
			 *
			 * @return mixed The draft version.
			 */
			public function createDraft(\OCA\OpenRegister\Db\Flow $flow): mixed;
		}//end interface
	}//end if
}

namespace OCA\OpenRegister\Service\Credential {

	if (class_exists(CredentialBrokerService::class, autoload: false) === false) {
		/**
		 * Stub CredentialBrokerService — the `request()` call surface Buildiq's
		 * GitHubAppSyncService routes every outbound GitHub call through (resolved
		 * lazily via `Server::get()`). The signature mirrors the real OR broker
		 * (`request(string $credentialId, string $appId, string $method, string
		 * $path, array $headers=[], ?string $body=null, ?string $actingUserId=null):
		 * array`) so a caller passing the wrong argument shape fails identically
		 * against the stub and the real class.
		 */
		class CredentialBrokerService {
			/**
			 * Broker a single outbound HTTP call for an allowed credential.
			 *
			 * @param string $credentialId The credential UUID.
			 * @param string $appId The calling app id.
			 * @param string $method The HTTP method.
			 * @param string $path The provider-relative path.
			 * @param array<string, string> $headers Request headers.
			 * @param string|null $body Optional request body.
			 * @param string|null $actingUserId The acting user UID (owner guard).
			 *
			 * @return array<string, mixed> The `{status, headers, body}` response shape.
			 */
			public function request(string $credentialId, string $appId, string $method, string $path, array $headers = [], ?string $body = null, ?string $actingUserId = null): array {
				return [];
			}//end request()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Service\Lifecycle {

	if (class_exists(TransitionMove::class, autoload: false) === false) {
		/**
		 * Stub TransitionMove: the action and the states a transition moved between.
		 */
		final class TransitionMove {
			public function __construct(
				public readonly string $action,
				public readonly string $from,
				public readonly string $to,
			) {
			}//end __construct()
		}//end class
	}//end if

	if (class_exists(TransitionActor::class, autoload: false) === false) {
		/**
		 * Stub TransitionActor: who made a transition.
		 */
		final class TransitionActor {
			public function __construct(
				public readonly ?string $userId = null,
				public readonly bool $automatic = false,
			) {
			}//end __construct()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Kernel\Contracts {

	if (class_exists(RegisterSchemaRef::class, autoload: false) === false) {
		/**
		 * Stub RegisterSchemaRef: a register and schema reference.
		 */
		final class RegisterSchemaRef {
			public function __construct(
				public readonly string|int $register,
				public readonly string|int $schema,
			) {
			}//end __construct()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Event {

	if (class_exists(ObjectTransitionedEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectTransitionedEvent — accessors the listener calls.
		 */
		class ObjectTransitionedEvent extends \OCP\EventDispatcher\Event {
			private string $action;

			private string $from;

			private string $to;

			private ?string $userId;

			private string $register;

			private string $schema;

			/**
			 * Constructor mirrors the real event so `disableOriginalConstructor()`
			 * is unnecessary but harmless when a test builds a mock against it.
			 *
			 * @return void
			 */
			public function __construct(
				private readonly \OCA\OpenRegister\Db\ObjectEntity $object,
				\OCA\OpenRegister\Service\Lifecycle\TransitionMove $move,
				\OCA\OpenRegister\Kernel\Contracts\RegisterSchemaRef $scope,
				?\OCA\OpenRegister\Service\Lifecycle\TransitionActor $actor = null,
			) {
				parent::__construct();
				$actor = $actor ?? new \OCA\OpenRegister\Service\Lifecycle\TransitionActor();
				$this->action = $move->action;
				$this->from = $move->from;
				$this->to = $move->to;
				$this->userId = $actor->userId;
				$this->register = (string) $scope->register;
				$this->schema = (string) $scope->schema;
			}//end __construct()

			/**
			 * @return \OCA\OpenRegister\Db\ObjectEntity
			 */
			public function getObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->object;
			}//end getObject()

			/**
			 * @return string
			 */
			public function getFrom(): string {
				return $this->from;
			}//end getFrom()

			/**
			 * @return string
			 */
			public function getTo(): string {
				return $this->to;
			}//end getTo()

			/**
			 * @return string|null
			 */
			public function getUserId(): ?string {
				return $this->userId;
			}//end getUserId()

			/**
			 * @return string
			 */
			public function getSchema(): string {
				return $this->schema;
			}//end getSchema()

			/**
			 * @return string
			 */
			public function getRegister(): string {
				return $this->register;
			}//end getRegister()

			/**
			 * @return string
			 */
			public function getAction(): string {
				return $this->action;
			}//end getAction()
		}//end class
	}//end if

	if (class_exists(ObjectCreatingEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectCreatingEvent — supports `stopPropagation`/`setErrors`/`getObject`.
		 */
		class ObjectCreatingEvent extends \OCP\EventDispatcher\Event implements \Psr\EventDispatcher\StoppableEventInterface {

			private bool $propagationStopped = false;

			/**
			 * @var array<string, mixed>
			 */
			private array $errors = [];

			public function __construct(
				private readonly \OCA\OpenRegister\Db\ObjectEntity $object,
			) {
				parent::__construct();
			}//end __construct()

			public function getObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->object;
			}//end getObject()

			public function isPropagationStopped(): bool {
				return $this->propagationStopped;
			}//end isPropagationStopped()

			public function stopPropagation(): void {
				$this->propagationStopped = true;
			}//end stopPropagation()

			/**
			 * @param array<string, mixed> $errors
			 */
			public function setErrors(array $errors): void {
				$this->errors = $errors;
			}//end setErrors()

			/**
			 * @return array<string, mixed>
			 */
			public function getErrors(): array {
				return $this->errors;
			}//end getErrors()
			/**
			 * @var array<string, mixed>
			 */
			private array $modifiedData = [];

			/**
			 * Mirrors openregister development: hooks hand back changed
			 * fields, which MagicMapper merges into the object before it saves.
			 *
			 * @param array<string, mixed> $data
			 */
			public function setModifiedData(array $data): void {
				$this->modifiedData = $data;
			}//end setModifiedData()

			/**
			 * @return array<string, mixed>
			 */
			public function getModifiedData(): array {
				return $this->modifiedData;
			}//end getModifiedData()
		}//end class
	}//end if

	if (class_exists(ObjectUpdatingEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectUpdatingEvent — exposes the new object via getNewObject()
		 * (the real OR class signature is `__construct(ObjectEntity $newObject,
		 * ?ObjectEntity $oldObject = null)`). Tests that previously called
		 * `$event->getObject()` SHALL be updated to `getNewObject()`.
		 */
		class ObjectUpdatingEvent extends \OCP\EventDispatcher\Event implements \Psr\EventDispatcher\StoppableEventInterface {

			private bool $propagationStopped = false;

			/**
			 * @var array<string, mixed>
			 */
			private array $errors = [];

			public function __construct(
				private readonly \OCA\OpenRegister\Db\ObjectEntity $newObject,
				private readonly ?\OCA\OpenRegister\Db\ObjectEntity $oldObject = null,
			) {
				parent::__construct();
			}//end __construct()

			public function getNewObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->newObject;
			}//end getNewObject()

			public function getOldObject(): ?\OCA\OpenRegister\Db\ObjectEntity {
				return $this->oldObject;
			}//end getOldObject()

			public function isPropagationStopped(): bool {
				return $this->propagationStopped;
			}//end isPropagationStopped()

			public function stopPropagation(): void {
				$this->propagationStopped = true;
			}//end stopPropagation()

			/**
			 * @param array<string, mixed> $errors
			 */
			public function setErrors(array $errors): void {
				$this->errors = $errors;
			}//end setErrors()

			/**
			 * @return array<string, mixed>
			 */
			public function getErrors(): array {
				return $this->errors;
			}//end getErrors()
			/**
			 * @var array<string, mixed>
			 */
			private array $modifiedData = [];

			/**
			 * Mirrors openregister development: hooks hand back changed
			 * fields, which MagicMapper merges into the object before it saves.
			 *
			 * @param array<string, mixed> $data
			 */
			public function setModifiedData(array $data): void {
				$this->modifiedData = $data;
			}//end setModifiedData()

			/**
			 * @return array<string, mixed>
			 */
			public function getModifiedData(): array {
				return $this->modifiedData;
			}//end getModifiedData()
		}//end class
	}//end if

	if (class_exists(ObjectDeletedEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectDeletedEvent — post-delete notification (non-cancellable,
		 * mirrors the real OR class: `__construct(ObjectEntity $object)`, only
		 * `getObject()`). Used by AutomationCleanupListener (automation-designer
		 * REQ-AUTD-005) to remove compiled artifacts after the OR object itself
		 * has already been deleted.
		 */
		class ObjectDeletedEvent extends \OCP\EventDispatcher\Event {
			public function __construct(
				private readonly \OCA\OpenRegister\Db\ObjectEntity $object,
			) {
				parent::__construct();
			}//end __construct()

			public function getObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->object;
			}//end getObject()
		}//end class
	}//end if

	if (class_exists(DeepLinkRegistrationEvent::class, autoload: false) === false) {
		/**
		 * Stub DeepLinkRegistrationEvent — `register` call surface, with the
		 * parameter names of the real OpenRegister method (callers pass them
		 * by name).
		 */
		class DeepLinkRegistrationEvent extends \OCP\EventDispatcher\Event {
			/**
			 * @return void
			 */
			public function register(
				string $appId,
				string $registerSlug,
				string $schemaSlug,
				string $urlTemplate,
				string $icon = '',
				?string $displayName = null,
			): void {
			}//end register()
		}//end class
	}

	if (class_exists(ObjectCreatedEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectCreatedEvent (automation-approval-steps trigger-fire
		 * listener) — mirrors the real OR class: `__construct(ObjectEntity $object)`.
		 */
		class ObjectCreatedEvent extends \OCP\EventDispatcher\Event {
			public function __construct(
				private readonly \OCA\OpenRegister\Db\ObjectEntity $object,
			) {
				parent::__construct();
			}//end __construct()

			public function getObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->object;
			}//end getObject()
		}//end class
	}//end if

	if (class_exists(ObjectUpdatedEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectUpdatedEvent (automation-approval-steps trigger-fire
		 * listener) — mirrors the real OR class:
		 * `__construct(ObjectEntity $newObject, ?ObjectEntity $oldObject = null)`.
		 */
		class ObjectUpdatedEvent extends \OCP\EventDispatcher\Event {
			public function __construct(
				private readonly \OCA\OpenRegister\Db\ObjectEntity $newObject,
				private readonly ?\OCA\OpenRegister\Db\ObjectEntity $oldObject = null,
			) {
				parent::__construct();
			}//end __construct()

			public function getObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->newObject;
			}//end getObject()

			public function getNewObject(): \OCA\OpenRegister\Db\ObjectEntity {
				return $this->newObject;
			}//end getNewObject()

			public function getOldObject(): ?\OCA\OpenRegister\Db\ObjectEntity {
				return $this->oldObject;
			}//end getOldObject()
		}//end class
	}//end if

	if (class_exists(TaskSequenceCompletedEvent::class, autoload: false) === false) {
		/**
		 * Stub TaskSequenceCompletedEvent — dispatched when an approval sequence
		 * completes with an approving outcome.
		 */
		class TaskSequenceCompletedEvent extends \OCP\EventDispatcher\Event {

			/**
			 * Constructor.
			 *
			 * @param \OCA\OpenRegister\Db\TaskSequence $sequence        The completed sequence.
			 * @param \OCA\OpenRegister\Db\Task         $finalTask       The task whose decision closed it.
			 * @param string|null                       $decider         Who decided.
			 * @param string                            $statusOnApprove The status the anchor moves to.
			 */
			public function __construct(
				private readonly \OCA\OpenRegister\Db\TaskSequence $sequence,
				private readonly \OCA\OpenRegister\Db\Task $finalTask,
				private readonly ?string $decider,
				private readonly string $statusOnApprove,
			) {
				parent::__construct();
			}//end __construct()

			/**
			 * The task whose decision closed the sequence.
			 *
			 * @return \OCA\OpenRegister\Db\Task The task.
			 */
			public function getFinalTask(): \OCA\OpenRegister\Db\Task {
				return $this->finalTask;
			}//end getFinalTask()

			/**
			 * Who decided.
			 *
			 * @return string|null The decider.
			 */
			public function getDecider(): ?string {
				return $this->decider;
			}//end getDecider()

			/**
			 * The status the anchor moves to.
			 *
			 * @return string The status.
			 */
			public function getStatusOnApprove(): string {
				return $this->statusOnApprove;
			}//end getStatusOnApprove()

			/**
			 * The completed sequence.
			 *
			 * @return \OCA\OpenRegister\Db\TaskSequence The sequence.
			 */
			public function getSequence(): \OCA\OpenRegister\Db\TaskSequence {
				return $this->sequence;
			}//end getSequence()
		}//end class
	}//end if

	if (class_exists(TaskTerminalEvent::class, autoload: false) === false) {
		/**
		 * Stub TaskTerminalEvent — dispatched when a task reaches a terminal state.
		 */
		class TaskTerminalEvent extends \OCP\EventDispatcher\Event {

			/**
			 * Constructor.
			 *
			 * @param \OCA\OpenRegister\Db\Task $task      The terminal task.
			 * @param bool                      $committed Whether the terminal write has committed.
			 */
			public function __construct(
				private readonly \OCA\OpenRegister\Db\Task $task,
				private readonly bool $committed=true,
			) {
				parent::__construct();
			}//end __construct()

			/**
			 * Whether the terminal write has committed.
			 *
			 * @return bool True after commit.
			 */
			public function isCommitted(): bool {
				return $this->committed;
			}//end isCommitted()

			/**
			 * The terminal task.
			 *
			 * @return \OCA\OpenRegister\Db\Task The task.
			 */
			public function getTask(): \OCA\OpenRegister\Db\Task {
				return $this->task;
			}//end getTask()

			/**
			 * The terminal task's outcome.
			 *
			 * @return string|null The outcome.
			 */
			public function getOutcome(): ?string {
				return $this->task->getOutcome();
			}//end getOutcome()
		}//end class
	}//end if

	if (class_exists(ApprovalStepApprovedEvent::class, autoload: false) === false) {
		/**
		 * Stub ApprovalStepApprovedEvent (automation-approval-steps
		 * ApprovalOutcomeListener) — mirrors the real OR class's accessors.
		 */
		class ApprovalStepApprovedEvent extends \OCP\EventDispatcher\Event {
			public function __construct(
				private readonly \OCA\OpenRegister\Db\ApprovalChain $chain,
				private readonly \OCA\OpenRegister\Db\ApprovalStep $step,
				private readonly string $userId,
				private readonly string $statusOnApprove,
				private readonly ?\OCA\OpenRegister\Db\ApprovalStep $nextStep = null,
			) {
				parent::__construct();
			}//end __construct()

			public function getChain(): \OCA\OpenRegister\Db\ApprovalChain {
				return $this->chain;
			}//end getChain()

			public function getStep(): \OCA\OpenRegister\Db\ApprovalStep {
				return $this->step;
			}//end getStep()

			public function getUserId(): string {
				return $this->userId;
			}//end getUserId()

			public function getStatusOnApprove(): string {
				return $this->statusOnApprove;
			}//end getStatusOnApprove()

			public function getNextStep(): ?\OCA\OpenRegister\Db\ApprovalStep {
				return $this->nextStep;
			}//end getNextStep()

			public function isFinalStep(): bool {
				return $this->nextStep === null;
			}//end isFinalStep()

			public function getObjectUuid(): string {
				return ($this->step->getObjectUuid() ?? '');
			}//end getObjectUuid()
		}//end class
	}//end if

	if (class_exists(ApprovalStepRejectedEvent::class, autoload: false) === false) {
		/**
		 * Stub ApprovalStepRejectedEvent (automation-approval-steps
		 * ApprovalOutcomeListener) — mirrors the real OR class's accessors.
		 */
		class ApprovalStepRejectedEvent extends \OCP\EventDispatcher\Event {
			public function __construct(
				private readonly \OCA\OpenRegister\Db\ApprovalChain $chain,
				private readonly \OCA\OpenRegister\Db\ApprovalStep $step,
				private readonly string $userId,
				private readonly string $statusOnReject,
			) {
				parent::__construct();
			}//end __construct()

			public function getChain(): \OCA\OpenRegister\Db\ApprovalChain {
				return $this->chain;
			}//end getChain()

			public function getStep(): \OCA\OpenRegister\Db\ApprovalStep {
				return $this->step;
			}//end getStep()

			public function getUserId(): string {
				return $this->userId;
			}//end getUserId()

			public function getStatusOnReject(): string {
				return $this->statusOnReject;
			}//end getStatusOnReject()

			public function getObjectUuid(): string {
				return ($this->step->getObjectUuid() ?? '');
			}//end getObjectUuid()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Lifecycle {

	if (class_exists(GuardResult::class, autoload: false) === false) {
		/**
		 * Stub GuardResult — allow/deny verdict value object returned by guards.
		 *
		 * Mirrors the real OR value object so the ApplicationVersionOwnerGuard
		 * under test can build verdicts and callers can inspect `isAllowed()` /
		 * `getMessage()`.
		 */
		final class GuardResult {
			/**
			 * Construct a verdict value object.
			 *
			 * @param bool $allowed Whether the transition is allowed.
			 * @param string|null $message Optional deny message.
			 *
			 * @return void
			 */
			private function __construct(
				private bool $allowed,
				private ?string $message,
			) {
			}//end __construct()

			/**
			 * Return an allow verdict.
			 *
			 * @return self Allow verdict.
			 */
			public static function allow(): self {
				return new self(true, null);
			}//end allow()

			/**
			 * Return a deny verdict with the given message.
			 *
			 * @param string $message Deny reason.
			 *
			 * @return self Deny verdict.
			 */
			public static function deny(string $message): self {
				return new self(false, $message);
			}//end deny()

			/**
			 * Return whether the verdict allows the transition.
			 *
			 * @return bool True when allowed.
			 */
			public function isAllowed(): bool {
				return $this->allowed;
			}//end isAllowed()

			/**
			 * Return the deny message, or null for allow verdicts.
			 *
			 * @return string|null Deny message, or null.
			 */
			public function getMessage(): ?string {
				return $this->message;
			}//end getMessage()
		}//end class
	}//end if

	if (interface_exists(LifecycleGuardInterface::class, autoload: false) === false) {
		/**
		 * Stub LifecycleGuardInterface — the contract apps implement to
		 * authorise a lifecycle transition.
		 */
		interface LifecycleGuardInterface {
			/**
			 * Authorise a lifecycle transition.
			 *
			 * @param array<string, mixed> $object The object payload.
			 * @param string $action The transition action.
			 * @param string $userId The acting user UID.
			 *
			 * @return GuardResult Allow or deny verdict.
			 */
			public function check(array $object, string $action, string $userId): GuardResult;
		}//end interface
	}

	if (class_exists(LifecycleGuardContext::class, autoload: false) === false) {
		/**
		 * Stub LifecycleGuardContext — the payload and the stored object a transition guard sees.
		 */
		final class LifecycleGuardContext {
			/**
			 * @param array<string, mixed>               $object The incoming payload.
			 * @param \OCA\OpenRegister\Db\ObjectEntity $stored The object as stored before this write.
			 * @param string                             $action The transition action.
			 * @param string                             $userId The acting user UID.
			 */
			public function __construct(
				public readonly array $object,
				public readonly \OCA\OpenRegister\Db\ObjectEntity $stored,
				public readonly string $action,
				public readonly string $userId,
			) {
			}//end __construct()

			/**
			 * The stored object's data.
			 *
			 * @return array<string, mixed>
			 */
			public function storedData(): array {
				return ($this->stored->getObject() ?? []);
			}//end storedData()
		}//end class
	}

	if (interface_exists(LifecycleTransitionGuardInterface::class, autoload: false) === false) {
		/**
		 * Stub LifecycleTransitionGuardInterface — a guard that decides on the stored object.
		 */
		interface LifecycleTransitionGuardInterface extends LifecycleGuardInterface {
			/**
			 * @param LifecycleGuardContext $context Payload, stored object, action and user.
			 *
			 * @return GuardResult Allow or deny verdict.
			 */
			public function checkTransition(LifecycleGuardContext $context): GuardResult;
		}
	}
}

namespace OCA\OpenRegister\Exception {

	if (class_exists('OCA\OpenRegister\Exception\ObjectExistsException', false) === false) {
		/**
		 * Insert-only save conflict — thrown by ObjectService::saveObject() when
		 * $failIfExists is true and the identifier is already taken.
		 *
		 * Stubbed as a TYPE because Buildiq's channel applier catches it by
		 * type. Matching on message text instead let a plain PHP "Unknown named
		 * parameter $failIfExists" error masquerade as a benign collision, so a
		 * wiring bug reported itself as "already exists" and the test went green.
		 */
		class ObjectExistsException extends \Exception {
		}//end class
	}

	if (class_exists('OCA\OpenRegister\Exception\ValidationException', false) === false) {
		/**
		 * Schema validation refusal: thrown by ObjectService::saveObject() when
		 * the object does not satisfy its schema.
		 */
		class ValidationException extends \Exception {
		}//end class
	}
}

namespace OCA\OpenRegister\Lifecycle {

	if (class_exists(GuardResult::class, autoload: false) === false) {
		/**
		 * Stub GuardResult — allow/deny verdict value object returned by guards.
		 *
		 * Mirrors the real OR value object so the ApplicationVersionOwnerGuard
		 * under test can build verdicts and callers can inspect `isAllowed()` /
		 * `getMessage()`.
		 */
		final class GuardResult {
			/**
			 * @param bool $allowed Whether the transition is allowed.
			 * @param string|null $message Optional deny message.
			 *
			 * @return void
			 */
			private function __construct(
				private bool $allowed,
				private ?string $message,
			) {
			}

			/**
			 * @return self Allow verdict.
			 */
			public static function allow(): self {
				return new self(true, null);
			}

			/**
			 * @param string $message Deny reason.
			 *
			 * @return self Deny verdict.
			 */
			public static function deny(string $message): self {
				return new self(false, $message);
			}

			/**
			 * @return bool True when allowed.
			 */
			public function isAllowed(): bool {
				return $this->allowed;
			}

			/**
			 * @return string|null Deny message, or null.
			 */
			public function getMessage(): ?string {
				return $this->message;
			}
		}
	}

	if (interface_exists(LifecycleGuardInterface::class, autoload: false) === false) {
		/**
		 * Stub LifecycleGuardInterface — the contract apps implement to
		 * authorise a lifecycle transition.
		 */
		interface LifecycleGuardInterface {
			/**
			 * @param array<string, mixed> $object The object payload.
			 * @param string $action The transition action.
			 * @param string $userId The acting user UID.
			 *
			 * @return GuardResult Allow or deny verdict.
			 */
			public function check(array $object, string $action, string $userId): GuardResult;
		}
	}
}

namespace OCA\OpenRegister\AppHost {

	if (class_exists(Bootstrap::class, autoload: false) === false) {
		/**
		 * Stub AppHost Bootstrap — the real engine wires every standard
		 * plumbing class from the leaf app's Application::register(). The stub
		 * is a no-op so unit tests that instantiate Application do not fatal
		 * when the sibling openregister app is off the autoload path.
		 */
		class Bootstrap {
			/**
			 * No-op stub of the one-call registrar.
			 *
			 * @param mixed        $context  Registration context.
			 * @param LeafAdoption $adoption Leaf app id and its overrides.
			 *
			 * @return void
			 */
			public static function register($context, LeafAdoption $adoption): void {
			}
		}
	}

	if (class_exists(LeafAdoption::class, autoload: false) === false) {
		/**
		 * Stub LeafAdoption: one leaf app's adoption request.
		 */
		final class LeafAdoption {

			/**
			 * @param string               $appId   Leaf app id.
			 * @param array<string, mixed> $options Namespaces and feature switches.
			 */
			public function __construct(
				public readonly string $appId,
				private readonly array $options=[],
			) {
			}//end __construct()
		}
	}

	if (class_exists(Routes::class, autoload: false) === false) {
		/**
		 * Stub AppHost Routes — pure array builder. The stub returns just the
		 * passed $extra wrapped in the NC routes shape so a routes.php require
		 * under the unit harness does not fatal.
		 */
		class Routes {
			/**
			 * Stub of the canonical route table builder.
			 *
			 * @param array<int, array<string, mixed>> $extra App-specific routes.
			 *
			 * @return array{routes: array<int, array<string, mixed>>}
			 */
			public static function standard(array $extra = []): array {
				return ['routes' => $extra];
			}
		}
	}
}

namespace OCA\OpenRegister\AppHost\Listener {

	if (class_exists(GenericDeepLinkRegistrationListener::class, autoload: false) === false) {
		/**
		 * Stub GenericDeepLinkRegistrationListener — mirrors the real AppHost
		 * listener: `handle()` registers every entry of the overridable
		 * `loadDeepLinks()` hook that names a register, schema and URL
		 * template; the hook reads `deepLinks` from the app's src/manifest.json.
		 *
		 * @implements \OCP\EventDispatcher\IEventListener<\OCP\EventDispatcher\Event>
		 */
		class GenericDeepLinkRegistrationListener implements \OCP\EventDispatcher\IEventListener {
			/**
			 * @param string                   $appId      Leaf app id.
			 * @param \OCP\App\IAppManager     $appManager App path resolution.
			 * @param \Psr\Log\LoggerInterface $logger     PSR logger.
			 */
			public function __construct(
				protected readonly string $appId,
				protected readonly \OCP\App\IAppManager $appManager,
				protected readonly \Psr\Log\LoggerInterface $logger,
			) {
			}//end __construct()

			/**
			 * @param \OCP\EventDispatcher\Event $event The dispatched event.
			 *
			 * @return void
			 */
			public function handle(\OCP\EventDispatcher\Event $event): void {
				if ($event instanceof \OCA\OpenRegister\Event\DeepLinkRegistrationEvent === false) {
					return;
				}

				foreach ($this->loadDeepLinks() as $link) {
					$registerSlug = (string)($link['registerSlug'] ?? '');
					$schemaSlug = (string)($link['schemaSlug'] ?? '');
					$urlTemplate = (string)($link['urlTemplate'] ?? '');
					if ($registerSlug === '' || $schemaSlug === '' || $urlTemplate === '') {
						continue;
					}

					$displayName = ($link['displayName'] ?? null);
					if (is_string($displayName) === false) {
						$displayName = null;
					}

					$event->register(
						appId: $this->appId,
						registerSlug: $registerSlug,
						schemaSlug: $schemaSlug,
						urlTemplate: $urlTemplate,
						icon: (string)($link['icon'] ?? ''),
						displayName: $displayName
					);
				}//end foreach
			}//end handle()

			/**
			 * @return array<int, array<string, mixed>>
			 */
			protected function loadDeepLinks(): array {
				try {
					$path = $this->appManager->getAppPath(appId: $this->appId) . '/src/manifest.json';
				} catch (\Throwable $e) {
					return [];
				}

				if (is_readable($path) === false) {
					return [];
				}

				$manifest = json_decode((string)file_get_contents($path), associative: true);
				$links = (is_array($manifest) === true) ? ($manifest['deepLinks'] ?? []) : [];
				if (is_array($links) === false) {
					return [];
				}

				return array_values(array_filter($links, 'is_array'));
			}//end loadDeepLinks()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\AppHost\Service {

	if (class_exists(StoreListing::class, autoload: false) === false) {
		/**
		 * Stub StoreListing — the read side of a store descriptor
		 * (openregister 793afd3d): registry app, remote schema and register,
		 * card field map.
		 */
		final class StoreListing {
			/**
			 * Constructor.
			 *
			 * @param string $appId Owning app id.
			 * @param string $schema Remote schema slug.
			 * @param string $defaultRegister Remote register segment.
			 * @param array<string, string> $cardFields Card field => remote property.
			 *
			 * @return void
			 */
			public function __construct(
				public readonly string $appId,
				public readonly string $schema,
				public readonly string $defaultRegister,
				public readonly array $cardFields = [],
			) {
			}//end __construct()
		}
	}

	if (class_exists(StoreSharing::class, autoload: false) === false) {
		/**
		 * Stub StoreSharing — the share side of a store descriptor.
		 */
		final class StoreSharing {
			/**
			 * Constructor.
			 *
			 * @param array<int, string> $types Shareable configuration type ids.
			 * @param array<int, string> $publishFields Properties a publish may send.
			 * @param array<int, string> $publishGroups Groups whose members may publish.
			 *
			 * @return void
			 */
			public function __construct(
				public readonly array $types = [],
				public readonly array $publishFields = [],
				public readonly array $publishGroups = [],
			) {
			}//end __construct()
		}
	}

	if (class_exists(StoreDescriptor::class, autoload: false) === false) {
		/**
		 * Stub StoreDescriptor — the ADR-080 per-app store parameters, built
		 * from a listing and a sharing part as OpenRegister builds it
		 * (openregister 793afd3d); readers keep the flat properties. A leaf
		 * app's descriptor() must construct it the same way, so this stub
		 * mirrors the real constructor rather than an older one.
		 */
		final class StoreDescriptor {
			/** @var string */
			public readonly string $appId;

			/** @var string */
			public readonly string $schema;

			/** @var string */
			public readonly string $defaultRegister;

			/** @var array<string, string> */
			public readonly array $cardFields;

			/**
			 * Constructor.
			 *
			 * @param StoreListing $listing Where the store reads from.
			 * @param StoreSharing $sharing What it shares; nothing by default.
			 *
			 * @return void
			 */
			public function __construct(
				public readonly StoreListing $listing,
				public readonly StoreSharing $sharing = new StoreSharing(),
			) {
				$this->appId           = $listing->appId;
				$this->schema          = $listing->schema;
				$this->defaultRegister = $listing->defaultRegister;
				$this->cardFields      = $listing->cardFields;
			}//end __construct()
		}
	}

	if (class_exists(GenericStoreService::class, autoload: false) === false) {
		/**
		 * Stub GenericStoreService — the ADR-080 store DISCOVERY client that
		 * OpenRegister owns. Leaf-app unit tests mock this class outright, so
		 * the stub only needs the real method signatures and outcome constants
		 * for `createMock()` to produce a faithful double.
		 *
		 * Deliberately NOT a working implementation: the real SSRF guard,
		 * redirect refusal and outcome mapping are exercised in OpenRegister's
		 * own GenericStoreServiceTest against the REAL SecurityService. A
		 * behaving stub here would invite leaf apps to "test" store security
		 * against a fake, which proves nothing.
		 */
		class GenericStoreService {
			public const OUTCOME_OK = 'ok';

			public const OUTCOME_NOT_CONFIGURED = 'not_configured';

			public const OUTCOME_UNREACHABLE = 'store_unreachable';

			public const OUTCOME_INVALID = 'store_invalid_response';

			/** Outcome: the descriptor or payload cannot be published. */
			public const OUTCOME_NOT_PUBLISHABLE = 'not_publishable';

			/**
			 * Stub: whether a registry is configured.
			 *
			 * @param StoreDescriptor $descriptor Store parameters.
			 *
			 * @return bool
			 */
			public function isConfigured(StoreDescriptor $descriptor): bool {
				return false;
			}//end isConfigured()

			/**
			 * Stub: search the remote store.
			 *
			 * @param StoreDescriptor $descriptor Store parameters.
			 * @param string|null $query Free-text term.
			 * @param string|null $kind Kind discriminator.
			 *
			 * @return array{outcome: string, cards: array<int, array<string, mixed>>}
			 */
			public function search(StoreDescriptor $descriptor, ?string $query = null, ?string $kind = null): array {
				return ['outcome' => self::OUTCOME_NOT_CONFIGURED, 'cards' => []];
			}//end search()

			/**
			 * Stub: resolve one remote item by slug.
			 *
			 * @param StoreDescriptor $descriptor Store parameters.
			 * @param string $slug Item slug.
			 *
			 * @return array<string, mixed>|null
			 */
			public function resolve(StoreDescriptor $descriptor, string $slug): ?array {
				return null;
			}//end resolve()

			/**
			 * Publish one object of the descriptor's schema.
			 *
			 * @param StoreDescriptor      $descriptor The app's store descriptor.
			 * @param array<string, mixed> $payload    The object to publish; carries `slug`.
			 *
			 * @return array{outcome: string, slug: string}
			 */
			public function publish(StoreDescriptor $descriptor, array $payload): array {
				return ['outcome' => 'not_publishable', 'slug' => ''];
			}//end publish()
		}
	}
}

namespace OCA\OpenRegister\AppHost\Store {

	if (class_exists(StoreActionAuthorizer::class, autoload: false) === false) {
		/**
		 * Stub StoreActionAuthorizer: whether a user may publish to an app's store.
		 */
		class StoreActionAuthorizer {
			/**
			 * Whether the user may publish.
			 *
			 * @param \OCA\OpenRegister\AppHost\Service\StoreDescriptor $descriptor The app's store descriptor.
			 * @param \OCP\IUser                                          $user       The signed-in user.
			 *
			 * @return bool
			 */
			public function canPublish(\OCA\OpenRegister\AppHost\Service\StoreDescriptor $descriptor, \OCP\IUser $user): bool {
				return false;
			}//end canPublish()
		}
	}
}

namespace OCA\OpenRegister\AppHost\Settings {

	if (class_exists(GenericAdminSettings::class, autoload: false) === false) {
		/**
		 * Stub GenericAdminSettings — Buildiq's AdminSettings extends this.
		 * Implements IDelegatedSettings so the subclass satisfies the NC
		 * settings framework's type expectations under the unit harness.
		 */
		class GenericAdminSettings implements \OCP\Settings\IDelegatedSettings {

			/**
			 * Constructor mirroring the real engine signature.
			 *
			 * @param string $appId Leaf app id.
			 * @param string $sectionId Section id.
			 * @param int $priority Priority.
			 * @param mixed $appManager App manager.
			 * @param mixed $initialState Initial state service.
			 * @param mixed $appConfig App config (optional in the engine).
			 */
			public function __construct(
				protected readonly string $appId = '',
				protected readonly string $sectionId = '',
				protected readonly int $priority = 10,
				protected readonly mixed $appManager = null,
				protected readonly mixed $initialState = null,
				protected readonly mixed $appConfig = null,
			) {
			}

			/**
			 * @return mixed
			 */
			public function getForm() {
				return null;
			}

			/**
			 * @return string
			 */
			public function getSection(): string {
				return $this->sectionId;
			}

			/**
			 * @return int
			 */
			public function getPriority(): int {
				return $this->priority;
			}

			/**
			 * @return string|null
			 */
			public function getName(): ?string {
				return null;
			}

			/**
			 * @return array<string, string[]>
			 */
			public function getAuthorizedAppConfig(): array {
				return [];
			}
		}
	}

	if (class_exists(GenericSettingsSection::class, autoload: false) === false) {
		/**
		 * Stub GenericSettingsSection — Buildiq's SettingsSection extends this.
		 */
		class GenericSettingsSection implements \OCP\Settings\IIconSection {

			/**
			 * Constructor mirroring the real engine signature.
			 *
			 * @param string $sectionId Section id.
			 * @param string $name Display name.
			 * @param string $appId Owning app id.
			 * @param string $iconFile Icon file.
			 * @param int $priority Priority.
			 * @param mixed $urlGenerator URL generator.
			 */
			public function __construct(
				protected readonly string $sectionId = '',
				protected readonly string $name = '',
				protected readonly string $appId = '',
				protected readonly string $iconFile = '',
				protected readonly int $priority = 75,
				protected readonly mixed $urlGenerator = null,
			) {
			}

			/**
			 * @return string
			 */
			public function getID(): string {
				return $this->sectionId;
			}

			/**
			 * @return string
			 */
			public function getName(): string {
				return $this->name;
			}

			/**
			 * @return int
			 */
			public function getPriority(): int {
				return $this->priority;
			}

			/**
			 * @return string
			 */
			public function getIcon(): string {
				return '';
			}
		}
	}
}

namespace OCA\OpenRegister\Service\Dmn {

	if (class_exists(DecisionEvaluationException::class, autoload: false) === false) {
		/**
		 * Stub DecisionEvaluationException — buildiq catches this by type and
		 * branches on getErrorCode(), so both accessors have to be real.
		 */
		class DecisionEvaluationException extends \RuntimeException {

			/**
			 * @param string               $errorCode Stable machine-readable code.
			 * @param array<string, mixed> $details   Structured details.
			 */
			public function __construct(
				private readonly string $errorCode,
				private readonly array $details = [],
			) {
				parent::__construct($errorCode);
			}

			/**
			 * @return string
			 */
			public function getErrorCode(): string {
				return $this->errorCode;
			}

			/**
			 * @return array<string, mixed>
			 */
			public function getDetails(): array {
				return $this->details;
			}
		}
	}

	if (class_exists(UnaryTestEvaluator::class, autoload: false) === false) {
		/**
		 * Stub UnaryTestEvaluator — a constructor argument of the evaluator below.
		 */
		class UnaryTestEvaluator {

			/**
			 * @var array<int, string>
			 */
			public const VALID_TYPES = ['string', 'number', 'boolean', 'date'];
		}
	}

	if (class_exists(DecisionTableEvaluator::class, autoload: false) === false) {
		/**
		 * Stub DecisionTableEvaluator — OpenRegister's shared rule matcher.
		 *
		 * The grammar and the hit policies are NOT reimplemented here. They are
		 * proven in openregister against the real class. What buildiq's suite
		 * proves is its own adapter: that the table it hands over is translated
		 * correctly, and that the answer coming back is mapped onto buildiq's
		 * result shape. Both are asserted against a mock of this type, so the
		 * signature is the part that has to be right.
		 */
		class DecisionTableEvaluator {

			/**
			 * @param UnaryTestEvaluator|null $evaluator The cell evaluator.
			 */
			public function __construct(private readonly ?UnaryTestEvaluator $evaluator = null) {
			}

			/**
			 * @param array<string, mixed> $decisionTable The table.
			 * @param array<string, mixed> $inputs        Named input values.
			 *
			 * @return array{outputs: array<string, mixed>, matchedRuleIds: array<int, string>, hitPolicy: string}
			 */
			public function evaluate(array $decisionTable, array $inputs): array {
				return ['outputs' => [], 'matchedRuleIds' => [], 'hitPolicy' => 'UNIQUE'];
			}
		}
	}
	if (class_exists(DecisionTableStore::class, autoload: false) === false) {
		/**
		 * Stub DecisionTableStore: OpenRegister's reader of stored decision
		 * tables (openregister#4572). Lookup and validation are proven in
		 * openregister against the real class; buildiq's suite mocks this type
		 * to prove its own mapping, so the signature is the part that matters.
		 */
		class DecisionTableStore {

			/**
			 * The register the tables live in.
			 */
			public const REGISTER = 'decision-tables';

			/**
			 * The schema of one table.
			 */
			public const SCHEMA = 'decision-table';

			/**
			 * @param string $reference The table's key or uuid.
			 *
			 * @return array<string, mixed> The stored table.
			 *
			 * @throws \UnexpectedValueException When no table carries the reference.
			 */
			public function find(string $reference): array {
				throw new \UnexpectedValueException('No decision table has the key or id "' . $reference . '".');
			}

			/**
			 * @param string               $reference The table's key or uuid.
			 * @param array<string, mixed> $inputs    Named input values.
			 *
			 * @return array{outputs: array<string, mixed>, matchedRuleIds: array<int, string>, hitPolicy: string, tableKey: string}
			 */
			public function evaluate(string $reference, array $inputs): array {
				return ['outputs' => [], 'matchedRuleIds' => [], 'hitPolicy' => 'UNIQUE', 'tableKey' => $reference];
			}
		}
	}
}

namespace OCA\OpenRegister\Db\AuditTrail {

	if (class_exists(NamedActor::class, autoload: false) === false) {
		/**
		 * Stub NamedActor: an explicit actor for an audit row.
		 */
		final class NamedActor {

			/**
			 * @param string|null $id   Actor id; null uses the session user.
			 * @param string|null $name Actor display name.
			 */
			public function __construct(
				public readonly ?string $id=null,
				public readonly ?string $name=null,
			) {
			}//end __construct()
		}//end class
	}//end if

	if (class_exists(ObjectAuditEventOptions::class, autoload: false) === false) {
		/**
		 * Stub ObjectAuditEventOptions: the explicit actor and address of an audit row.
		 */
		final class ObjectAuditEventOptions {

			/**
			 * @param NamedActor  $actor     The actor.
			 * @param string|null $ipAddress The calling address.
			 */
			public function __construct(
				public readonly NamedActor $actor=new NamedActor(),
				public readonly ?string $ipAddress=null,
			) {
			}//end __construct()
		}//end class
	}//end if

	if (class_exists(ObjectAuditEvent::class, autoload: false) === false) {
		/**
		 * Stub ObjectAuditEvent: one non-CRUD action on one object.
		 */
		final class ObjectAuditEvent {

			/**
			 * @param \OCA\OpenRegister\Db\ObjectEntity $object  The object.
			 * @param string                            $action  The action.
			 * @param array<string, mixed>              $context Additional context.
			 * @param ObjectAuditEventOptions           $options Actor and address.
			 */
			public function __construct(
				public readonly \OCA\OpenRegister\Db\ObjectEntity $object,
				public readonly string $action,
				public readonly array $context=[],
				public readonly ObjectAuditEventOptions $options=new ObjectAuditEventOptions(),
			) {
			}//end __construct()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Db {

	if (class_exists(FlowRun::class, autoload: false) === false) {
		/**
		 * Stub FlowRun: one run of a flow.
		 */
		class FlowRun extends \OCP\AppFramework\Db\Entity implements \JsonSerializable {

			/**
			 * Stub uuid column.
			 *
			 * @var string|null
			 */
			protected ?string $uuid = null;

			/**
			 * Stub status column (queued, running, completed, failed, ...).
			 *
			 * @var string|null
			 */
			protected ?string $status = null;

			/**
			 * Stub error column.
			 *
			 * @var string|null
			 */
			protected ?string $error = null;

			/**
			 * Stub log column: one entry per node execution.
			 *
			 * @var array|null
			 */
			protected ?array $log = null;

			/**
			 * The run as JSON.
			 *
			 * @return array<string, mixed>
			 */
			public function jsonSerialize(): array {
				return ['uuid' => $this->uuid];
			}//end jsonSerialize()
		}//end class
	}//end if

	if (class_exists(FlowRunMapper::class, autoload: false) === false) {
		/**
		 * Stub FlowRunMapper: the one read buildiq makes of a flow run.
		 */
		class FlowRunMapper {
			/**
			 * One run by uuid.
			 *
			 * @param string $uuid The run.
			 *
			 * @return FlowRun
			 *
			 * @throws \OCP\AppFramework\Db\DoesNotExistException When there is none.
			 */
			public function findByUuid(string $uuid): FlowRun {
				throw new \OCP\AppFramework\Db\DoesNotExistException('Stub FlowRunMapper has no run ' . $uuid);
			}//end findByUuid()
		}//end class
	}//end if
}

namespace OCA\OpenRegister\Listener {

	if (class_exists(ChangeGateListener::class, autoload: false) === false) {
		/**
		 * Stub ChangeGateListener — present on an OpenRegister that holds a
		 * change behind an approval chain (records-change-held-for-approval).
		 * The compiler only asks whether the class exists.
		 */
		final class ChangeGateListener {
		}
	}
}

namespace OCA\OpenRegister\Exception {
	if (class_exists(NotAuthorizedException::class, autoload: false) === false) {
		/**
		 * OpenRegister's refusal of an action for the caller's role (stub).
		 */
		class NotAuthorizedException extends \Exception {
		}
	}
}

namespace OCA\OpenRegister\Service\Flow {
	if (interface_exists(FlowLifecycleRefusedInterface::class, autoload: false) === false) {
		/**
		 * OpenRegister's refusal of a flow lifecycle change, such as deleting a flow
		 * while one of its runs has not finished (stub).
		 */
		interface FlowLifecycleRefusedInterface extends \Throwable {
		}
	}

	if (class_exists(FlowNodeRightRefused::class, autoload: false) === false) {
		/**
		 * OpenRegister's refusal of a flow step the author lacks the right for (stub).
		 */
		class FlowNodeRightRefused extends \RuntimeException {
			public function __construct(
				public readonly string $nodeType,
				public readonly string $step,
				public readonly string $right,
			) {
				parent::__construct(
					message: sprintf('The step "%s" (%s) needs the "%s" right, which you do not have. Ask an administrator to grant it.', $step, $nodeType, $right)
				);
			}
		}
	}
}
