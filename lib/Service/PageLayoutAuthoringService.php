<?php

/**
 * Page Layout Authoring Service
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The write half of the page-layout and screen-override feature. The leaf
 * provider refuses every write with "a page layout is authored in buildiq,
 * where the rules that validate it live"; this is where they live.
 *
 * IT STAMPS THE FINGERPRINT, AND NEVER TAKES ONE
 * ----------------------------------------------
 * An override says which base it was cut against, and resolution withholds it
 * when that base has since moved. A fingerprint sent by a caller would be a
 * claim about a base nobody checked, so the payload's `baseFingerprint` is
 * discarded and the one stamped here is computed from the layouts actually
 * published, by the class that later checks it.
 *
 * AN OVERRIDE WITH NOTHING BENEATH IT IS REFUSED
 * ----------------------------------------------
 * A patch cut against an empty base is internally consistent: it pins to the
 * fingerprint of nothing, passes the drift check, and is applied to nothing.
 * What reaches the screen is then the patch alone, which is a page made of the
 * two tabs somebody meant to add to a design, not the design. That is the one
 * way a stale override could still blank a screen, so it is refused at the
 * door rather than reported afterwards.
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
 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-002, REQ-OBSO-003)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use InvalidArgumentException;
use OCA\Buildiq\Kernel\Contracts\PageLayoutAuthoringServiceInterface;
use OCA\Buildiq\Kernel\Contracts\PageLayoutLeafProviderInterface;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Exception\ValidationException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCP\IAppConfig;
use RuntimeException;

/**
 * Saves and re-cuts page layouts and the overrides that patch them.
 *
 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-002, REQ-OBSO-003)
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) Most of the count is OpenRegister's value objects and
 *     exceptions; the collaborators are injected.
 */
class PageLayoutAuthoringService implements PageLayoutAuthoringServiceInterface {
	/**
	 * The schema holding layouts, equal to the leaf provider's.
	 *
	 * @var string
	 */
	private const SCHEMA = 'pageLayout';

	/**
	 * OpenRegister's integration registry, which knows every leaf id an
	 * installed app offers. Resolved by name so buildiq still loads without it.
	 *
	 * @var string
	 */
	public const REGISTRY_CLASS = 'OCA\\OpenRegister\\Service\\Integration\\IntegrationRegistry';

	/**
	 * The stored rows of this service's schema.
	 *
	 * @var AuthoredRowReader
	 */
	private readonly AuthoredRowReader $rows;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister's object service.
	 * @param IAppConfig $appConfig App config, for the register slug.
	 * @param PageLayoutValidator $validator The rules a layout has to pass.
	 * @param LayoutDeltaService $deltas The fingerprint and the orphan report.
	 * @param PageLayoutLeafProviderInterface $provider The resolver, which owns what the base is.
	 * @param ContainerLocator|null $locator Resolves OpenRegister's integration registry when it is installed.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly IAppConfig $appConfig,
		private readonly PageLayoutValidator $validator,
		private readonly LayoutDeltaService $deltas,
		private readonly PageLayoutLeafProviderInterface $provider,
		private readonly ?ContainerLocator $locator=null,
	) {
		$this->rows = new AuthoredRowReader(objectService: $objectService, appConfig: $appConfig, schema: self::SCHEMA);
	}//end __construct()

	/**
	 * Save a layout or an override.
	 *
	 * @param array<string, mixed> $layout The layout to store.
	 * @param string $author The uid saving it, recorded as the maintainer of a new override.
	 *
	 * @return array<string, mixed> `{layout, warnings}`.
	 *
	 * @throws InvalidArgumentException When a rule refuses it.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-001)
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-002)
	 */
	#[\Override]
	public function save(array $layout, string $author): array {
		[$register, $schema] = self::targetOf(layout: $layout);
		$layout = $this->settled(layout: $layout, author: $author);

		$warnings = $this->validator->validate(
			$layout,
			$this->storedFor(register: $register, schema: $schema, exceptId: (string)($layout['id'] ?? '')),
			$this->knownLeafIds()
		);

		return ['layout' => $this->store(layout: $layout), 'warnings' => $warnings];
	}//end save()

	/**
	 * The register and schema a layout is for.
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return array{0: string, 1: string} The register and the schema.
	 *
	 * @throws InvalidArgumentException When the layout names no register or no schema.
	 */
	private static function targetOf(array $layout): array {
		$register = (string)($layout['register'] ?? '');
		$schema = (string)($layout['schema'] ?? '');
		if ($register === '' || $schema === '') {
			throw new InvalidArgumentException('A layout has to say which register and schema it is for.');
		}

		return [$register, $schema];
	}//end targetOf()

	/**
	 * The layout as it is stored: a whole layout carries no pin, an override is pinned and has a maintainer.
	 *
	 * @param array<string, mixed> $layout The layout.
	 * @param string               $author Who saves it.
	 *
	 * @return array<string, mixed>
	 */
	private function settled(array $layout, string $author): array {
		$delta = ($layout['layoutDelta'] ?? null);
		if (is_array($delta) === false || $delta === []) {
			// A whole layout is not pinned to anything, and a fingerprint left
			// on it from an earlier save would make it read as a patch.
			unset($layout['baseFingerprint'], $layout['baseCutAt']);
			return $layout;
		}

		$layout = $this->pin(override: $layout);
		if ((string)($layout['maintainer'] ?? '') === '') {
			// Who to tell when this override drifts. Without it the
			// notification has no addressee and the override is one nobody
			// will ever re-cut.
			$layout['maintainer'] = $author;
		}

		return $layout;
	}//end settled()

	/**
	 * The leaf ids the integration registry knows, or null when it cannot be read.
	 *
	 * Null keeps the save silent rather than warning on every leaf tab: a
	 * registry that is not there says nothing about whether a leaf exists.
	 *
	 * @return array<int, string>|null The ids.
	 *
	 * @spec openspec/specs/page-layout-per-type/spec.md (REQ-OBPL-002)
	 */
	private function knownLeafIds(): ?array {
		if ($this->locator === null) {
			return null;
		}

		$registry = $this->locator->get(self::REGISTRY_CLASS);
		if ($registry === null || method_exists($registry, 'listIds') === false) {
			return null;
		}

		try {
			$ids = $registry->listIds();
		} catch (\Throwable) {
			return null;
		}

		if (is_array($ids) === false) {
			return null;
		}

		return array_values(array_map('strval', $ids));
	}//end knownLeafIds()

	/**
	 * Re-cut a drifted override against the base it has now.
	 *
	 * The parts of the patch that still name something the base has are kept
	 * exactly as the maintainer wrote them. The orphans are dropped, because a
	 * patch that removes a tab the base no longer has is a patch that will never
	 * do anything again, and carrying it forward would make the next drift
	 * report list it once more.
	 *
	 * What was dropped is returned rather than logged: a re-cut that quietly
	 * loses half an override is the same surprise as an override that quietly
	 * stops applying.
	 *
	 * @param string $layoutId The override's id.
	 *
	 * @return array<string, mixed> `{layout, dropped}` where dropped lists the orphaned paths.
	 *
	 * @throws RuntimeException When no such override is stored.
	 * @throws InvalidArgumentException When the re-cut result would not be a valid override.
	 *
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-003)
	 */
	#[\Override]
	public function recut(string $layoutId): array {
		$override = $this->byId(layoutId: $layoutId);
		if ($override === null) {
			throw new RuntimeException('No layout with that id.');
		}

		$delta = ($override['layoutDelta'] ?? null);
		if (is_array($delta) === false || $delta === []) {
			throw new InvalidArgumentException('That layout is not an override, so there is nothing to re-cut.');
		}

		$base = $this->baseOrRefuse(override: $override);
		$dropped = $this->deltas->orphanedPaths($base, $delta);

		$override['layoutDelta'] = $this->withoutPaths(delta: $delta, paths: $dropped);
		$override['baseFingerprint'] = $this->deltas->fingerprint($base);
		$override['baseCutAt'] = gmdate('Y-m-d\TH:i:s\Z');
		$override['status'] = 'published';

		$this->validator->validate(
			$override,
			$this->storedFor(
				register: (string)($override['register'] ?? ''),
				schema: (string)($override['schema'] ?? ''),
				exceptId: $layoutId
			),
			null
		);

		return ['layout' => $this->store(layout: $override), 'dropped' => $dropped];
	}//end recut()

	/**
	 * Every stored layout for a register and schema, with drift resolved, so the
	 * editor can show which overrides are waiting to be re-cut.
	 *
	 * @param string $register The consuming app's register.
	 * @param string $schema The schema.
	 *
	 * @return array<int, array<string, mixed>> The layouts, each with `drifted` and `orphanedPaths`.
	 *
	 * @spec openspec/changes/screen-overrides-as-a-patch-with-fall-through/specs/screen-override-layers/spec.md (REQ-OBSO-003)
	 */
	#[\Override]
	public function listFor(string $register, string $schema): array {
		$out = [];
		foreach ($this->storedFor(register: $register, schema: $schema, exceptId: '') as $layout) {
			$delta = ($layout['layoutDelta'] ?? null);
			if (is_array($delta) === false || $delta === []) {
				$layout['drifted'] = false;
				$layout['orphanedPaths'] = [];
				$out[] = $layout;
				continue;
			}

			$base = $this->provider->baseForOverride($layout);
			$layout['drifted'] = ($this->deltas->isCurrent($base, (string)($layout['baseFingerprint'] ?? '')) === false);
			$layout['orphanedPaths'] = $this->deltas->orphanedPaths($base, $delta);
			$out[] = $layout;
		}

		return $out;
	}//end listFor()

	/**
	 * Stamp an override with the base it is being cut against.
	 *
	 * @param array<string, mixed> $override The override.
	 *
	 * @return array<string, mixed> The override, pinned.
	 *
	 * @throws InvalidArgumentException When there is no base to pin to.
	 */
	private function pin(array $override): array {
		$base = $this->baseOrRefuse(override: $override);

		$override['baseFingerprint'] = $this->deltas->fingerprint($base);
		$override['baseCutAt'] = gmdate('Y-m-d\TH:i:s\Z');

		return $override;
	}//end pin()

	/**
	 * The base an override patches, or a refusal.
	 *
	 * @param array<string, mixed> $override The override.
	 *
	 * @return array<string, mixed> The composed base.
	 *
	 * @throws InvalidArgumentException When nothing published lies beneath it.
	 */
	private function baseOrRefuse(array $override): array {
		$base = $this->provider->baseForOverride($override);
		if ($base === []) {
			throw new InvalidArgumentException(
				'There is no published layout for this schema to patch, so this override would be served on its own '
				. 'and the page would show only what the patch names.'
			);
		}

		return $base;
	}//end baseOrRefuse()

	/**
	 * Remove the orphaned entries a re-cut drops.
	 *
	 * @param array<string, mixed> $delta The patch.
	 * @param array<int, string> $paths The orphaned paths, as `tabs.documenten`.
	 *
	 * @return array<string, mixed> The patch without them.
	 */
	private function withoutPaths(array $delta, array $paths): array {
		foreach ($paths as $path) {
			$delta = $this->withoutPath(delta: $delta, path: $path);
		}

		return $delta;
	}//end withoutPaths()

	/**
	 * Remove one orphaned entry, and its section when nothing else is left in it.
	 *
	 * @param array<string, mixed> $delta The patch.
	 * @param string $path The orphaned path, as `tabs.documenten`.
	 *
	 * @return array<string, mixed> The patch without the entry.
	 */
	private function withoutPath(array $delta, string $path): array {
		$parts = explode('.', $path, 2);
		if (count($parts) !== 2 || is_array($delta[$parts[0]] ?? null) === false) {
			return $delta;
		}

		[$key, $id] = $parts;
		$section = $this->sectionWithout(section: $delta[$key], id: $id);
		if ($section === null) {
			unset($delta[$key]);
			return $delta;
		}

		$delta[$key] = $section;
		return $delta;
	}//end withoutPath()

	/**
	 * A patch section without one entry; null when nothing but its order is left.
	 *
	 * @param array<string, mixed> $section The section of the patch.
	 * @param string $id The entry to drop.
	 *
	 * @return array<string, mixed>|null The section, or null when it is empty.
	 */
	private function sectionWithout(array $section, string $id): ?array {
		unset($section[$id]);

		// An order that still names a dropped entry is harmless to the
		// merge, which skips ids it cannot find, but it keeps a name on
		// screen in the editor that nothing answers to.
		if (is_array($section[LayoutDeltaService::ORDER_KEY] ?? null) === true) {
			$section[LayoutDeltaService::ORDER_KEY] = array_values(
				array_filter(
					$section[LayoutDeltaService::ORDER_KEY],
					static fn (mixed $entry): bool => ($entry !== $id)
				)
			);
		}

		if ($section === [] || array_keys($section) === [LayoutDeltaService::ORDER_KEY]) {
			return null;
		}

		return $section;
	}//end sectionWithout()

	/**
	 * The layouts already stored for a register and schema, minus the one being
	 * saved, which is what the uniqueness rule is checked against.
	 *
	 * @param string $register The register.
	 * @param string $schema The schema.
	 * @param string $exceptId The id being saved, excluded so an edit is not its own collision.
	 *
	 * @return array<int, array<string, mixed>> The stored layouts.
	 */
	private function storedFor(string $register, string $schema, string $exceptId): array {
		$mine = [];
		foreach ($this->rows->storedFor(register: $register, schema: $schema) as $row) {
			if ($exceptId !== '' && (string)($row['id'] ?? '') === $exceptId) {
				continue;
			}

			$mine[] = $row;
		}

		return $mine;
	}//end storedFor()

	/**
	 * One stored layout by id.
	 *
	 * @param string $layoutId The id.
	 *
	 * @return array<string, mixed>|null The layout, or null.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function byId(string $layoutId): ?array {
		$rows = $this->objectService
			->setRegister($this->registerSlug())
			->setSchema(self::SCHEMA)
			->findAll(['limit' => 500]);

		foreach ($rows as $row) {
			$row = ObjectRecord::toArray(object: $row);
			if ((string)($row['id'] ?? '') === $layoutId) {
				return $row;
			}
		}

		return null;
	}//end byId()

	/**
	 * Write a layout back.
	 *
	 * @param array<string, mixed> $layout The layout.
	 *
	 * @return array<string, mixed> The layout as stored.
	 *
	 * @throws InvalidArgumentException When the schema refuses it.
	 */
	private function store(array $layout): array {
		try {
			$saved = $this->objectService->saveObject(
				object: $layout,
				options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $this->registerSlug(), schema: self::SCHEMA))
			);
		} catch (ValidationException $e) {
			throw new InvalidArgumentException($e->getMessage(), 0, $e);
		}

		// A new layout gets its id from OpenRegister: hand it back, or the caller
		// cannot address (rename, re-cut) the layout it just created.
		$uuid = $saved->getUuid();
		if ((string)($layout['id'] ?? '') === '' && is_string($uuid) === true && $uuid !== '') {
			$layout['id'] = $uuid;
		}

		return $layout;
	}//end store()

	/**
	 * The register slug holding buildiq's own objects.
	 *
	 * @return string The slug.
	 */
	private function registerSlug(): string {
		return $this->rows->registerSlug();
	}//end registerSlug()
}//end class
