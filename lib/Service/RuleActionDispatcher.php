<?php

/**
 * Buildiq RuleActionDispatcher
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Completes the ADR-031 §Exceptions rules-engine code path: the concrete
 * side-effect dispatcher `ConditionActionExecutor` has always accepted as an
 * optional `?callable $dispatcher` but that `RuleEngineService` never wired
 * (verified defect at `RuleEngineService.php:142`, spec REQ-AUTD-010). This
 * class is that dispatcher, invoked as `$dispatcher($type, $params,
 * $payload)` for every non-dry-run side-effecting action.
 *
 * Supported action types (`ConditionActionExecutor::SIDE_EFFECT_ACTIONS`):
 *   - `send-notification` — creates a Nextcloud notification via
 *     `OCP\Notification\IManager`. Params: `subject` (string, required),
 *     `recipientUid` (string, single NC user) and/or `recipientUids`
 *     (string[]). A recipient-less call is a no-op (logged), not an error —
 *     mirrors the executor's tolerant-by-design posture.
 *   - `object-op` — writes through OpenRegister's real `ObjectService`
 *     (ADR-022), never a bespoke persistence path. Params: `schema`
 *     (required), `operation` (`create`|`update`, default `create`),
 *     `object` (the field-mapped payload, required), `register` (default
 *     `buildiq`), `id` (required when `operation: update`). When no NC
 *     session user is active (background/dry-evaluation contexts),
 *     {@see JobOwnerImpersonator} is used so the write is attributed the
 *     same way OR attributes any other write.
 *   - `webhook` — POSTs the compiled target via `OCP\Http\Client\IClientService`.
 *     Params: `url` (required), `payload` (object, default `[]`). The URL is
 *     typed by a maker, so it passes OpenRegister's shared egress guard
 *     (`SecurityService::assertSafeFetchUrl()`, ADR-067) first: only http(s)
 *     to a public address, and redirects are never followed.
 *   - `start-workflow` — reserved: no workflow engine exists in buildiq
 *     (design.md non-goal); logged and treated as a no-op so the action type
 *     stays declaratively valid without inventing a new imperative engine.
 *   - `call-rule-set` — recursively invokes `RuleEngineService::evaluate()`
 *     for the referenced RuleSet. Resolved lazily through the PSR container
 *     (mirrors {@see JobOwnerImpersonator}) to avoid a constructor cycle
 *     between this class and RuleEngineService.
 *
 * Any other action type logs a warning and is treated as a no-op — the
 * caller (`ConditionActionExecutor`) already separates "unknown action type"
 * errors from dispatched side effects; this class never throws for an
 * unrecognised type so one bad action cannot abort a rule's remaining
 * actions when `continueOnError` is false but the type itself is merely
 * unsupported rather than a hard failure.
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
 * @spec openspec/changes/archive/2026-07-11-automation-designer/tasks.md#2.3
 * @spec openspec/specs/automation-designer/spec.md#req-autd-010
 */

declare(strict_types=1);

namespace OCA\Buildiq\Service;

use DateTime;
use OCA\Buildiq\Kernel\Contracts\RuleActionDispatcherInterface;
use OCA\Buildiq\Service\Connection\ConnectionReporter;
use OCA\Buildiq\Support\ObjectRecord;
use OCA\OpenRegister\Contract\ObjectServiceInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\SecurityService;
use OCP\Http\Client\IClientService;
use OCP\IUserSession;
use OCP\Notification\IManager;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Wired dispatcher for ConditionActionExecutor side-effecting actions.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects) One dispatcher per action type is
 *   the point of this class: each side effect brings its own boundary (notifications,
 *   OpenRegister objects, the HTTP client and its egress guard, the rule engine), and
 *   the egress guard ADR-067 requires on the webhook is what tipped the count over.
 */
class RuleActionDispatcher implements RuleActionDispatcherInterface {
	/**
	 * App identifier stamped on every created NC notification.
	 */
	private const NOTIFICATION_APP = 'buildiq';

	/**
	 * Constructor.
	 *
	 * @param ObjectServiceInterface $objectService OpenRegister object service (object-op).
	 * @param IManager $notificationManager NC notification manager (send-notification).
	 * @param IClientService $httpClientService NC HTTP client factory (webhook).
	 * @param IUserSession $userSession Current NC user session (notification actor + object-op attribution).
	 * @param JobOwnerImpersonator $ownerImpersonator Impersonates an object's owner for owner-less write contexts.
	 * @param ContainerInterface $container PSR container — lazily resolves RuleEngineService
	 *                                      for `call-rule-set` to avoid a constructor cycle.
	 * @param LoggerInterface $logger PSR logger.
	 * @param ConnectionReporter|null $connectionReporter Tells integriq what a webhook call met, or nothing when absent.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 */
	public function __construct(
		private readonly ObjectServiceInterface $objectService,
		private readonly IManager $notificationManager,
		private readonly IClientService $httpClientService,
		private readonly IUserSession $userSession,
		private readonly JobOwnerImpersonator $ownerImpersonator,
		private readonly ContainerInterface $container,
		private readonly LoggerInterface $logger,
		private readonly ?ConnectionReporter $connectionReporter = null,
	) {

	}//end __construct()

	/**
	 * Dispatch one side-effecting action.
	 *
	 * @param string $type Action type (see class docblock).
	 * @param array<string,mixed> $params Action-specific parameters.
	 * @param array<string,mixed> $payload The working payload at dispatch time.
	 *
	 * @return mixed Action-specific result (ignored by the executor); never throws.
	 */
	#[\Override]
	public function __invoke(string $type, array $params, array $payload): mixed {
		try {
			return match ($type) {
				'send-notification' => $this->dispatchNotification(params: $params),
				'object-op' => $this->dispatchObjectOp(params: $params),
				'webhook' => $this->dispatchWebhook(params: $params),
				'start-workflow' => $this->dispatchStartWorkflow(params: $params),
				'call-rule-set' => $this->dispatchCallRuleSet(params: $params, payload: $payload),
				default => $this->logUnknown(type: $type),
			};
		} catch (Throwable $e) {
			$this->logger->error(
				'Buildiq: RuleActionDispatcher failed for action "' . $type . '": ' . $e->getMessage(),
				['exception' => $e]
			);
			return null;
		}//end try

	}//end __invoke()

	/**
	 * Send-notification — create an NC notification for the resolved recipient(s).
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * @return int Number of notifications created.
	 */
	private function dispatchNotification(array $params): int {
		$subject = (string)($params['subject'] ?? '');
		if ($subject === '') {
			$subject = 'Automation notification';
		}

		$recipients = $this->notificationRecipients(params: $params);
		if ($recipients === []) {
			$this->logger->info('Buildiq: send-notification action had no resolvable recipient — skipped.');
			return 0;
		}

		$sent = 0;
		foreach (array_unique($recipients) as $uid) {
			$notification = $this->notificationManager->createNotification();
			$notification->setApp(self::NOTIFICATION_APP)
				->setUser($uid)
				->setDateTime(new DateTime())
				->setObject('automation', (string)($params['objectId'] ?? 'n/a'))
				->setSubject('automation-action', ['subject' => $subject]);

			$this->notificationManager->notify($notification);
			$sent++;
		}

		return $sent;
	}//end dispatchNotification()

	/**
	 * The recipients of a send-notification action: `recipientUid`, then every `recipientUids` entry.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * @return array<int,string> The non-empty uids, in order, duplicates kept.
	 */
	private function notificationRecipients(array $params): array {
		$candidates = [$params['recipientUid'] ?? null];
		if (is_array($params['recipientUids'] ?? null) === true) {
			$candidates = array_merge($candidates, array_values($params['recipientUids']));
		}

		return array_values(
			array_filter(
				$candidates,
				static fn (mixed $uid): bool => is_string($uid) === true && $uid !== ''
			)
		);
	}//end notificationRecipients()

	/**
	 * Object-op — create or update an object via OpenRegister's ObjectService.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * @return array<string,mixed>|null The saved object, normalised, or null on skip.
	 * @SuppressWarnings(PHPMD.StaticAccess) ObjectRecord is a pure coercion with no collaborators.
	 */
	private function dispatchObjectOp(array $params): ?array {
		$skipped = $this->objectOpSkipReason(params: $params);
		if ($skipped !== null) {
			$this->logger->warning($skipped);
			return null;
		}

		return ObjectRecord::arrayOrNull(object: $this->saveObject(params: $params, id: (string)($params['id'] ?? '')));
	}//end dispatchObjectOp()

	/**
	 * Why an object-op action is skipped (no schema, or an update without an id), or null to run it.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * @return string|null
	 */
	private function objectOpSkipReason(array $params): ?string {
		if ((string)($params['schema'] ?? '') === '') {
			return 'Buildiq: object-op action missing "schema" — skipped.';
		}

		if ((string)($params['operation'] ?? 'create') === 'update' && (string)($params['id'] ?? '') === '') {
			return 'Buildiq: object-op update action missing "id" — skipped.';
		}

		return null;
	}//end objectOpSkipReason()

	/**
	 * Write the object; without a signed-in user an existing object is written as its owner.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 * @param string              $id     The object to update; '' for a create.
	 *
	 * @return mixed The saved object.
	 */
	private function saveObject(array $params, string $id): mixed {
		$write = fn () => $this->writeObject(params: $params);
		if ($this->userSession->getUser() === null && $id !== '') {
			return $this->ownerImpersonator->runAsOwner(objectId: $id, work: $write);
		}

		return $write();
	}//end saveObject()

	/**
	 * Create the object an object-op action describes, or update it when the operation says so.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * @return mixed The saved object as OpenRegister returns it.
	 */
	private function writeObject(array $params): mixed {
		$target = new ObjectFindTarget(register: (string)($params['register'] ?? 'buildiq'), schema: (string)($params['schema'] ?? ''));
		$object = [];
		if (is_array($params['object'] ?? null) === true) {
			$object = $params['object'];
		}

		if ((string)($params['operation'] ?? 'create') === 'update') {
			return $this->objectService->saveObject(
				object: $object,
				options: new ObjectSaveOptions(target: $target, uuid: (string)($params['id'] ?? ''))
			);
		}

		return $this->objectService->saveObject(object: $object, options: new ObjectSaveOptions(target: $target));
	}//end writeObject()

	/**
	 * Webhook — POST the compiled target via NC's HTTP client service.
	 *
	 * What the call met is reported to integriq's connection registry as the
	 * one `rule-webhooks` family row, at most once an hour while it stays the
	 * same (adopt-connection-registry). A failed post still throws, exactly as
	 * before, into {@see __invoke()}.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * The URL is typed by a maker, so it goes through OpenRegister's shared
	 * egress guard before anything is sent (ADR-067, buildiq#987): a scheme
	 * other than http(s), or a host that resolves to a loopback, private,
	 * link-local (cloud metadata) or reserved address, throws here and no
	 * request leaves the server. The guard checks the address once, so the
	 * post does not follow redirects: a public URL cannot bounce the request
	 * on to an address the guard would have refused.
	 *
	 * @return int|null The response status code, or null on skip/failure.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) SecurityService::assertSafeFetchUrl is static upstream;
	 *   OpenRegister's store plane calls it the same way.
	 *
	 * @spec openspec/changes/adopt-connection-registry/specs/app-connections/spec.md#requirement-req-biq-conn-003-buildiq-reports-what-its-connection-calls-met
	 * @spec openspec/specs/automation-designer/spec.md#req-autd-010
	 */
	private function dispatchWebhook(array $params): ?int {
		$url = (string)($params['url'] ?? '');
		if ($url === '') {
			$this->logger->warning('Buildiq: webhook action missing "url" — skipped.');
			return null;
		}

		SecurityService::assertSafeFetchUrl($url);

		$payload = [];
		if (is_array($params['payload'] ?? null) === true) {
			$payload = $params['payload'];
		}

		$client = $this->httpClientService->newClient();
		try {
			$response = $client->post($url, ['json' => $payload, 'timeout' => 10, 'allow_redirects' => false]);
		} catch (Throwable $e) {
			$this->connectionReporter?->reportWebhookCall(url: $url, httpStatus: $this->connectionReporter->httpStatusOf(exception: $e));
			throw $e;
		}

		$status = $response->getStatusCode();
		$this->connectionReporter?->reportWebhookCall(url: $url, httpStatus: $status);

		return $status;
	}//end dispatchWebhook()

	/**
	 * Start-workflow — reserved: no workflow engine exists in buildiq
	 * (design.md non-goal). Logged, never throws.
	 *
	 * @param array<string,mixed> $params Action parameters.
	 *
	 * @return null
	 */
	private function dispatchStartWorkflow(array $params): null {
		$this->logger->info(
			'Buildiq: start-workflow action dispatched but no workflow engine is wired in buildiq — no-op.',
			['workflowId' => ($params['workflowId'] ?? null)]
		);
		return null;
	}//end dispatchStartWorkflow()

	/**
	 * Call-rule-set — recursively evaluate the referenced RuleSet.
	 *
	 * Resolved lazily via the PSR container to avoid a constructor cycle
	 * with RuleEngineService (mirrors JobOwnerImpersonator's pattern).
	 *
	 * @param array<string,mixed> $params Action parameters (`ruleSetSlug`).
	 * @param array<string,mixed> $payload The payload to forward.
	 *
	 * @return array<string,mixed>|null The nested evaluation result, or null on skip/failure.
	 */
	private function dispatchCallRuleSet(array $params, array $payload): ?array {
		$ruleSetSlug = (string)($params['ruleSetSlug'] ?? '');
		if ($ruleSetSlug === '') {
			$this->logger->warning('Buildiq: call-rule-set action missing "ruleSetSlug" — skipped.');
			return null;
		}

		if ($this->container->has(RuleEngineService::class) === false) {
			$this->logger->warning('Buildiq: call-rule-set could not resolve RuleEngineService — skipped.');
			return null;
		}

		// phpcs:ignore -- inline @var hint for the container's untyped get().
		/* @var RuleEngineService $engine */

		$engine = $this->container->get(RuleEngineService::class);
		return $engine->evaluate(ruleSetSlug: $ruleSetSlug, payload: $payload);
	}//end dispatchCallRuleSet()

	/**
	 * Log and no-op an unrecognised action type.
	 *
	 * @param string $type The unrecognised action type.
	 *
	 * @return null
	 */
	private function logUnknown(string $type): null {
		$this->logger->warning('Buildiq: RuleActionDispatcher received an unrecognised action type "' . $type . '".');
		return null;
	}//end logUnknown()
}//end class
