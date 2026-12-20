<?php

/**
 * Registration Form Leaf Provider
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * `buildiq-registration-form`. A consuming app places this leaf on its own type
 * object and asks: which form should I show, for this audience and this
 * channel. Buildiq answers with the form, its presets and the person's own
 * drafts, and never touches the object the form will create (ADR-066).
 *
 * THE SERVING SHAPE IS THE POINT
 * ------------------------------
 * A hidden preset is REMOVED from `fields[]` and travels beside the form in
 * `presets[]`. Not marked hidden, not styled away: removed. A field that is
 * merely hidden in the markup is still in the payload and still readable by
 * anybody who opens the network tab, and "the citizen never sees the channel
 * field" has to mean the citizen is never sent it.
 *
 * The fields come back in the order the administrator arranged, grouped by the
 * sections the form declares. There is deliberately no fall-back to the target
 * schema's property order: a form that quietly reordered itself the day
 * somebody added a property is worse than one that shows nothing.
 *
 * @category Integration
 * @package  OCA\Buildiq\Integration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-005, REQ-OBRF-006, REQ-OBRF-009)
 */

declare(strict_types=1);

namespace OCA\Buildiq\Integration;

use OCA\Buildiq\Kernel\Contracts\RegistrationFormPresenterInterface;
use OCA\Buildiq\Service\HelperFactory;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\Integration\DeclaresListExtraKeys;
use OCP\IAppConfig;
use OCP\IUserSession;
use RuntimeException;

/**
 * Serves the registration forms bound to a type, and appends drafts.
 *
 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
 */
final class RegistrationFormLeafProvider extends AppLocalLeafProvider implements DeclaresListExtraKeys {
	/**
	 * The leaf id, equal on both halves so gate-24 can pair them.
	 *
	 * @var string
	 */
	public const LEAF_ID = 'buildiq-registration-form';

	/**
	 * The schema holding registration forms.
	 *
	 * @var string
	 */
	private const SCHEMA_FORM = 'registrationForm';

	/**
	 * The schema holding drafts.
	 *
	 * @var string
	 */
	private const SCHEMA_DRAFT = 'formDraft';

	/**
	 * The shape a form takes on its way out.
	 *
	 * @var RegistrationFormPresenterInterface
	 */
	private readonly RegistrationFormPresenterInterface $presenter;

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface                  $objectService OpenRegister's object service.
	 * @param IAppConfig                              $appConfig     App config, for the register slug.
	 * @param IUserSession                            $userSession   The calling user, who owns the drafts.
	 * @param RegistrationFormPresenterInterface|null $presenter     How a form is shaped on its way out; null: the default.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly IAppConfig $appConfig,
		private readonly IUserSession $userSession,
		?RegistrationFormPresenterInterface $presenter = null,
	) {
		$this->presenter = ($presenter ?? (new HelperFactory())->registrationFormPresenter());
	}//end __construct()

	/**
	 * The leaf id.
	 *
	 * @return string The id.
	 */
	#[\Override]
	public function getId(): string {
		return self::LEAF_ID;
	}//end getId()

	/**
	 * The label shown on the leaf.
	 *
	 * @return string The label.
	 */
	#[\Override]
	public function getLabel(): string {
		return 'Registration forms';
	}//end getLabel()

	/**
	 * The MDI icon name.
	 *
	 * @return string The icon.
	 */
	#[\Override]
	public function getIcon(): string {
		return 'FormSelect';
	}//end getIcon()

	/**
	 * The group the leaf sorts under.
	 *
	 * @return string The group.
	 */
	#[\Override]
	public function getGroup(): string {
		return 'Forms';
	}//end getGroup()

	/**
	 * The published forms bound to this type object, defaults first, with the
	 * calling user's own drafts beside them.
	 *
	 * @param string $register The host object's register.
	 * @param string $schema The host object's schema.
	 * @param string $objectId The host object's id, read as the type value.
	 * @param array<string, mixed> $filters Optional `audience`, `name` and `channel`; unknown keys are ignored.
	 *
	 * @return array<string, mixed> The `{items, total, nextCursor, drafts}` envelope.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006, REQ-OBRF-009)
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $schema is mandated by the
	 *   IntegrationProvider leaf signature; forms are bound by register and type object only.
	 *
	 * @psalm-suppress UnusedParam $schema keeps the leaf call shape OpenRegister invokes.
	 */
	public function list(string $register, string $schema, string $objectId, array $filters = []): array {
		$forms = $this->publishedFormsFor(register: $register, objectId: $objectId);

		$forms = self::matchingFilters(forms: $forms, filters: $filters);

		$channel = (string)($filters['channel'] ?? '');
		if ($channel !== '') {
			$forms = self::channelFirst(forms: $forms, channel: $channel);
		}

		$forms = $this->presenter->defaultsFirst(forms: $forms);

		$items = [];
		foreach ($forms as $form) {
			$items[] = $this->presenter->serve(form: $form);
		}

		return [
			'items' => $items,
			'total' => count($items),
			'nextCursor' => null,
			'drafts' => $this->draftsOfCaller(forms: $items),
		];
	}//end list()

	/**
	 * The forms whose `audience` and `name` equal the filter's, for each of the two the filter sets.
	 *
	 * @param array<int, array<string, mixed>> $forms   The forms.
	 * @param array<string, mixed>             $filters Optional `audience` and `name`.
	 *
	 * @return array<int, array<string, mixed>> The matching forms, in their order.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006, REQ-OBRF-009)
	 */
	private static function matchingFilters(array $forms, array $filters): array {
		foreach (['audience', 'name'] as $key) {
			$wanted = (string)($filters[$key] ?? '');
			if ($wanted !== '') {
				$forms = array_values(
					array_filter($forms, static fn (array $form): bool => (string)($form[$key] ?? '') === $wanted)
				);
			}
		}

		return $forms;
	}//end matchingFilters()

	/**
	 * The channel's own forms first, then the forms that declare no channel.
	 *
	 * A channel with no form of its own must fall back rather than answer
	 * nothing, or adding a channel silently removes the form from every
	 * application that arrives through it.
	 *
	 * @param array<int, array<string, mixed>> $forms   The forms.
	 * @param string                           $channel The channel asked for.
	 *
	 * @return array<int, array<string, mixed>> The forms on the channel, then the channel-less ones.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006, REQ-OBRF-009)
	 */
	private static function channelFirst(array $forms, string $channel): array {
		$onChannel = [];
		$channelless = [];
		foreach ($forms as $form) {
			$formChannel = (string)($form['channel'] ?? '');
			if ($formChannel === $channel) {
				$onChannel[] = $form;
			} elseif ($formChannel === '') {
				$channelless[] = $form;
			}
		}

		return array_merge($onChannel, $channelless);
	}//end channelFirst()

	/**
	 * One form by id, scoped to the type object it is bound to.
	 *
	 * @param string $register The host object's register.
	 * @param string $schema The host object's schema.
	 * @param string $objectId The host object's id.
	 * @param string $entityId The form id.
	 *
	 * @return array<string, mixed> The served form.
	 *
	 * @throws RuntimeException When no such form is bound to this type.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $schema is mandated by the
	 *   IntegrationProvider leaf signature; forms are bound by register and type object only.
	 *
	 * @psalm-suppress UnusedParam $schema keeps the leaf call shape OpenRegister invokes.
	 */
	public function get(string $register, string $schema, string $objectId, string $entityId): array {
		$published = $this->publishedFormsFor(register: $register, objectId: $objectId);
		foreach ($published as $form) {
			if ((string)($form['id'] ?? '') === $entityId) {
				return $this->presenter->serve(form: $form);
			}
		}

		throw new RuntimeException('404 No published registration form with that id is bound to this type.');
	}//end get()

	/**
	 * Append a draft for the calling user.
	 *
	 * This is the one append ADR-066 allows here: it writes buildiq's own data
	 * and nothing else's. The owner is taken from the SESSION and never from the
	 * payload, because a draft is the one object whose whole protection is whose
	 * name is on it.
	 *
	 * @param string $register The host object's register.
	 * @param string $schema The host object's schema.
	 * @param string $objectId The host object's id.
	 * @param array<string, mixed> $payload `registrationFormId`, `values`, `step`.
	 *
	 * @return array<string, mixed> The created draft.
	 *
	 * @throws RuntimeException When there is no session, or no form is named.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The parameters are mandated by the
	 *   IntegrationProvider interface. A draft is scoped to the form it answers and to
	 *   the person who owns it, never to the host object, so the host coordinates are
	 *   deliberately not read here.
	 *
	 * @psalm-suppress UnusedParam Refuse-only: the parameters keep the leaf call shape OpenRegister invokes.
	 */
	public function create(string $register, string $schema, string $objectId, array $payload): array {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw new RuntimeException('403 A draft belongs to somebody; there is no signed-in user to own this one.');
		}

		$formId = (string)($payload['registrationFormId'] ?? '');
		if ($formId === '') {
			throw new RuntimeException('A draft has to say which form it is an answer to.');
		}

		$values = [];
		if (is_array($payload['values'] ?? null) === true) {
			$values = $payload['values'];
		}

		$draft = [
			'registrationFormId' => $formId,
			'userId' => $user->getUID(),
			'values' => $values,
			'step' => (int)($payload['step'] ?? 0),
			'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
		];

		$saved = $this->objectService->saveObject(
			object: $draft,
			options: new ObjectSaveOptions(target: new ObjectFindTarget(register: $this->registerSlug(), schema: self::SCHEMA_DRAFT))
		);

		$created = $saved->getObject();
		if ($saved->getUuid() !== null) {
			$created['id'] = $saved->getUuid();
		}

		return $created;
	}//end create()

	/**
	 * A form is edited in buildiq's builder, where its validation is.
	 *
	 * @param string $register The host object's register.
	 * @param string $schema The host object's schema.
	 * @param string $objectId The host object's id.
	 * @param string $entityId The entity id.
	 * @param array<string, mixed> $payload Ignored.
	 *
	 * @return array<string, mixed> Never returns.
	 *
	 * @throws RuntimeException Always.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The parameters are mandated by the
	 *   IntegrationProvider interface; this method refuses the call, and a provider that
	 *   dropped them could not be registered as a leaf at all.
	 *
	 * @psalm-suppress UnusedParam Refuse-only: the parameters keep the leaf call shape OpenRegister invokes.
	 */
	public function update(string $register, string $schema, string $objectId, string $entityId, array $payload): array {
		throw new RuntimeException('A registration form is edited in buildiq, where the rules that validate it live.');
	}//end update()

	/**
	 * The same for a delete.
	 *
	 * @param string $register The host object's register.
	 * @param string $schema The host object's schema.
	 * @param string $objectId The host object's id.
	 * @param string $entityId The entity id.
	 *
	 * @return void
	 *
	 * @throws RuntimeException Always.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) The parameters are mandated by the
	 *   IntegrationProvider interface; this method refuses the call, and a provider that
	 *   dropped them could not be registered as a leaf at all.
	 *
	 * @psalm-suppress UnusedParam Refuse-only: the parameters keep the leaf call shape OpenRegister invokes.
	 */
	public function delete(string $register, string $schema, string $objectId, string $entityId): void {
		throw new RuntimeException('A registration form is retired in buildiq, not deleted from a consuming app.');
	}//end delete()

	/**
	 * Health of the leaf.
	 *
	 * @return array<string, mixed> The health report.
	 */
	#[\Override]
	public function health(): array {
		return ['status' => 'ok', 'leaf' => self::LEAF_ID];
	}//end health()





	/**
	 * The top-level keys of list() OpenRegister passes through beside its envelope.
	 *
	 * Without this the object-integration route drops `drafts`, and a consumer
	 * never sees the half-written answers the leaf appends.
	 *
	 * @return array<int, string> The key names.
	 *
	 * @spec openspec/specs/registration-form-builder/spec.md (REQ-OBRF-006)
	 */
	#[\Override]
	public function listExtraKeys(): array {
		return ['drafts'];
	}//end listExtraKeys()

	/**
	 * The calling user's own drafts for the listed forms.
	 *
	 * @param array<int, array<string, mixed>> $forms The served forms.
	 *
	 * @return array<int, array<string, mixed>> The drafts.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function draftsOfCaller(array $forms): array {
		$user = $this->userSession->getUser();
		if ($user === null || $forms === []) {
			return [];
		}

		$uid = $user->getUID();
		$formIds = array_map(static fn (array $form): string => (string)$form['id'], $forms);

		return self::draftsForForms(rows: self::rowsOwnedBy(rows: $this->draftRowsOf(uid: $uid), uid: $uid), formIds: $formIds);
	}//end draftsOfCaller()

	/**
	 * The stored drafts filtered on this user.
	 *
	 * @param string $uid The user id.
	 *
	 * @return iterable<mixed>
	 */
	private function draftRowsOf(string $uid): iterable {
		return $this->objectService
			->setRegister($this->registerSlug())
			->setSchema(self::SCHEMA_DRAFT)
			->findAll(['filters' => ['userId' => $uid], 'limit' => 100]);
	}//end draftRowsOf()

	/**
	 * The draft rows that answer one of these forms.
	 *
	 * @param array<int,array<string,mixed>> $rows    The draft rows.
	 * @param array<int,string>              $formIds The form ids.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function draftsForForms(array $rows, array $formIds): array {
		$mine = [];
		foreach ($rows as $row) {
			if (in_array((string)($row['registrationFormId'] ?? ''), $formIds, true) === true) {
				$mine[] = $row;
			}
		}

		return $mine;
	}//end draftsForForms()

	/**
	 * The draft rows, as arrays, that belong to this user.
	 *
	 * The owner check is repeated here rather than trusted to the filter.
	 * A filter the store quietly ignores would hand one person's
	 * half-written answers to the next caller, and nothing would say so.
	 *
	 * @param iterable<mixed> $rows The rows the store returned.
	 * @param string          $uid  The caller's user id.
	 *
	 * @return array<int,array<string,mixed>>
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private static function rowsOwnedBy(iterable $rows, string $uid): array {
		$owned = [];
		foreach ($rows as $row) {
			$row = ObjectRecord::toArray(object: $row);
			if ($row !== [] && (string)($row['userId'] ?? '') === $uid) {
				$owned[] = $row;
			}
		}

		return $owned;
	}//end rowsOwnedBy()

	/**
	 * Every published form bound to the type this host object represents.
	 *
	 * @param string $register The host object's register.
	 * @param string $objectId The host object's id, read as the type value.
	 *
	 * @return array<int, array<string, mixed>> The forms.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function publishedFormsFor(string $register, string $objectId): array {
		// No `register` filter: findAll() reads `filters.register` as the register
		// to query, not as a property, so it would look for these rows in the
		// host's register. The loop below matches the property instead.
		$rows = $this->objectService
			->setRegister($this->registerSlug())
			->setSchema(self::SCHEMA_FORM)
			->findAll(['limit' => 500]);

		$mine = [];
		foreach ($rows as $row) {
			$row = ObjectRecord::toArray(object: $row);
			// The host is the type object the form is bound to: its id is the
			// form's typeValue. The form's `schema` names the object the form
			// creates (dossiq `case`), not the host's (`caseType`), and
			// OpenRegister's integration route only reaches a host that exists, so
			// the schema is not compared; the register and the type value are.
			if ((string)($row['status'] ?? '') !== 'published'
				|| (string)($row['register'] ?? '') !== $register
				|| (string)($row['typeValue'] ?? '') !== $objectId
			) {
				continue;
			}

			$mine[] = $row;
		}

		return $mine;
	}//end publishedFormsFor()

	/**
	 * The register slug holding buildiq's own objects.
	 *
	 * @return string The slug.
	 */
	private function registerSlug(): string {
		return $this->appConfig->getValueString('buildiq', 'register', 'buildiq');
	}//end registerSlug()
}//end class
