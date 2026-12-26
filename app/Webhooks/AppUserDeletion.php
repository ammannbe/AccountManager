<?php

namespace App\Webhooks;

use App\Audit\Audit;
use App\Enums\AppUserDeletionOutcome;
use App\Enums\AppUserRefusal;
use App\Enums\AuditAction;
use App\Enums\SharedContentOnDeletion;
use App\Models\ServiceUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

/**
 * Deletes a local app user (a reported service user without `oidc_sub`) in its app: posts
 * `app_user.deleted` synchronously to the service's webhook URL (same signature and headers as all
 * events, 10 s timeout, no retries, not queued; docs/ENTITLEMENTS-API.md 5.3) and reads the answer.
 * On `deleted`/`not_found` the reported row goes (the person stays); otherwise it stays. Every call
 * is audited (ids and the result only). Linked users are deleted through the person (user.deleted).
 * The caller checks the permission (Permissions::DELETE_PERSONS).
 */
class AppUserDeletion
{
    public const EVENT = 'app_user.deleted';

    public function __construct(private readonly Audit $audit) {}

    public function delete(ServiceUser $serviceUser, ?SharedContentOnDeletion $sharedContent = null): AppUserDeletionResult
    {
        $result = $this->call($serviceUser, $sharedContent);

        if ($result->done()) {
            $serviceUser->delete();
        }

        $this->audit($serviceUser, $sharedContent, $result);

        return $result;
    }

    private function call(ServiceUser $serviceUser, ?SharedContentOnDeletion $sharedContent): AppUserDeletionResult
    {
        if ($serviceUser->oidc_sub !== null) {
            return new AppUserDeletionResult(AppUserDeletionOutcome::Refused, reason: AppUserRefusal::Linked, message: AppUserRefusal::Linked->getLabel());
        }

        $service = $serviceUser->service;

        // Listed by a connector (e.g. an Emby user): not an app user, deleted through the access.
        if ($serviceUser->listedByConnector()) {
            return new AppUserDeletionResult(AppUserDeletionOutcome::Failed, message: __(':service users are not app users: remove the access of the person to delete them.', ['service' => $service->name]));
        }

        if (! $service->receivesWebhooks()) {
            return new AppUserDeletionResult(AppUserDeletionOutcome::Failed, message: __('The service :service has no webhook URL or secret, so the app cannot be asked.', ['service' => $service->name]));
        }

        $data = ['user' => [
            'external_id' => $serviceUser->external_id,
            'email' => $serviceUser->email === null ? null : mb_strtolower($serviceUser->email),
        ]];

        if ($sharedContent !== null) {
            $data['shared_content'] = $sharedContent->value;
        }

        [$eventId, $payload] = Webhooks::payload(self::EVENT, $data);

        try {
            $response = WebhookRequest::post($service, self::EVENT, $eventId, $payload);
        } catch (ConnectionException) {
            return new AppUserDeletionResult(AppUserDeletionOutcome::Failed, $eventId, message: __('The app did not answer (timeout or no connection).'));
        }

        return $this->interpret($response, $eventId);
    }

    private function interpret(Response $response, string $eventId): AppUserDeletionResult
    {
        $status = $response->status();
        $json = json_decode($response->body(), true);
        $answer = is_array($json) && is_string($json['result'] ?? null) ? $json['result'] : null;

        if ($status === 200 && ($outcome = AppUserDeletionOutcome::tryFrom((string) $answer))?->done()) {
            return new AppUserDeletionResult($outcome, $eventId, status: $status);
        }

        if ($status === 409 && $answer === AppUserDeletionOutcome::Refused->value) {
            $reason = is_string($json['reason'] ?? null) ? AppUserRefusal::tryFrom($json['reason']) : null;

            return new AppUserDeletionResult(AppUserDeletionOutcome::Refused, $eventId, $reason, $reason?->getLabel() ?? __('The app refused the deletion.'), $status);
        }

        $message = match (true) {
            $status === 401 || $status === 403 => __('The app rejected the signature (HTTP :status): check the secret of the service.', ['status' => $status]),
            $response->successful() && ! is_array($json) => __('The app gave no valid answer (HTTP :status, no JSON).', ['status' => $status]),
            $response->successful() && $answer === null => __('The app did not confirm the deletion (HTTP :status without result); it probably does not support app_user.deleted yet.', ['status' => $status]),
            $response->successful() || $status === 409 => __('The app gave an unknown answer (HTTP :status).', ['status' => $status]),
            default => __('The app answered with an error (HTTP :status).', ['status' => $status]),
        };

        return new AppUserDeletionResult(AppUserDeletionOutcome::Failed, $eventId, message: $message, status: $status);
    }

    private function audit(ServiceUser $serviceUser, ?SharedContentOnDeletion $sharedContent, AppUserDeletionResult $result): void
    {
        $action = match ($result->outcome) {
            AppUserDeletionOutcome::Deleted, AppUserDeletionOutcome::NotFound => AuditAction::AppUserDeleted,
            AppUserDeletionOutcome::Refused => AuditAction::AppUserDeletionRefused,
            AppUserDeletionOutcome::Failed => AuditAction::AppUserDeletionFailed,
        };

        $this->audit->record($action, $serviceUser, [
            'service_id' => $serviceUser->service_id,
            'service' => $serviceUser->service->key,
            'external_id' => $serviceUser->external_id,
            'result' => $result->outcome->value,
            'reason' => $result->reason?->value,
            'status' => $result->status,
            'shared_content' => $sharedContent->value ?? 'default',
            'event_id' => $result->eventId,
        ]);
    }
}
