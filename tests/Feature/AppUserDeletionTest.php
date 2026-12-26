<?php

namespace Tests\Feature;

use App\Enums\AppUserDeletionOutcome;
use App\Enums\AppUserRefusal;
use App\Enums\AuditAction;
use App\Enums\SharedContentOnDeletion;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Webhooks\AppUserDeletion;
use App\Webhooks\AppUserDeletionResult;
use App\Webhooks\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * app_user.deleted (App\Webhooks\AppUserDeletion): the synchronous call to the app and what each
 * answer does to the reported row and the audit log.
 */
class AppUserDeletionTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://shopping.example.test/api/account-manager/webhook';

    private Service $shopping;

    private string $secret;

    private ServiceUser $local;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist', 'webhook_url' => self::URL]);
        $this->secret = $this->shopping->rotateSecret();
        $this->local = $this->report('17', 'Test.Local@Example.test');
    }

    private function report(string $id, ?string $email, ?string $sub = null): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => $this->shopping->id,
            'external_id' => $id,
            'email' => $email,
            'name' => 'Test Local',
            'oidc_sub' => $sub,
            'synced_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    private function answer(int $status, array|string $body): void
    {
        Http::fake([self::URL => Http::response($body, $status)]);
    }

    private function deleteInApp(?ServiceUser $serviceUser = null, ?SharedContentOnDeletion $sharedContent = null): AppUserDeletionResult
    {
        return app(AppUserDeletion::class)->delete($serviceUser ?? $this->local, $sharedContent);
    }

    private function exists(?ServiceUser $serviceUser = null): bool
    {
        return ServiceUser::query()->whereKey(($serviceUser ?? $this->local)->id)->exists();
    }

    private function lastAudit(): AuditLog
    {
        return AuditLog::query()->latest('id')->firstOrFail();
    }

    public function test_it_posts_the_signed_event_synchronously(): void
    {
        $this->answer(200, ['result' => 'deleted']);
        $this->actingAs($admin = User::factory()->admin()->create());

        $result = $this->deleteInApp(sharedContent: SharedContentOnDeletion::Transfer);

        $this->assertSame(AppUserDeletionOutcome::Deleted, $result->outcome);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($result): bool {
            $body = (array) json_decode($request->body(), true);

            $this->assertSame(self::URL, $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame('app_user.deleted', $request->header(WebhookSignature::EVENT_HEADER)[0]);
            $this->assertSame($result->eventId, $request->header(WebhookSignature::EVENT_ID_HEADER)[0]);
            $this->assertTrue(WebhookSignature::verify(
                $this->secret,
                $request->header(WebhookSignature::TIMESTAMP_HEADER)[0],
                $request->body(),
                $request->header(WebhookSignature::SIGNATURE_HEADER)[0],
            ));
            $this->assertSame($result->eventId, $body['event_id']);
            $this->assertSame('app_user.deleted', $body['type']);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $body['occurred_at']);
            $this->assertSame([
                'user' => ['external_id' => '17', 'email' => 'test.local@example.test'],
                'shared_content' => 'transfer',
            ], $body['data']);

            return true;
        });

        // Not queued: no delivery row, nothing the queue could retry.
        $this->assertSame(0, WebhookDelivery::query()->count());
        $this->assertFalse($this->exists());

        $audit = $this->lastAudit();
        $this->assertSame(AuditAction::AppUserDeleted, $audit->action);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame([
            'service_id' => $this->shopping->id,
            'service' => 'shoppinglist',
            'external_id' => '17',
            'result' => 'deleted',
            'reason' => null,
            'status' => 200,
            'shared_content' => 'transfer',
            'event_id' => $result->eventId,
        ], $audit->context);
        $this->assertStringNotContainsString('example.test', (string) json_encode($audit->context));
        $this->assertStringNotContainsString('Test Local', (string) json_encode($audit->context));
    }

    public function test_the_app_default_omits_shared_content_and_a_missing_address_is_null(): void
    {
        $this->answer(200, ['result' => 'deleted']);
        $withoutEmail = $this->report('18', null);

        $this->deleteInApp($withoutEmail);

        Http::assertSent(function (Request $request): bool {
            $data = ((array) json_decode($request->body(), true))['data'];

            return $data === ['user' => ['external_id' => '18', 'email' => null]];
        });
        $this->assertSame('default', $this->lastAudit()->context['shared_content'] ?? null);
    }

    public function test_not_found_counts_as_done(): void
    {
        $this->answer(200, ['result' => 'not_found']);

        $result = $this->deleteInApp();

        $this->assertSame(AppUserDeletionOutcome::NotFound, $result->outcome);
        $this->assertFalse($this->exists());
        $this->assertSame(AuditAction::AppUserDeleted, $this->lastAudit()->action);
        $this->assertSame('not_found', $this->lastAudit()->context['result'] ?? null);
    }

    /**
     * @return array<string, array{string, AppUserRefusal}>
     */
    public static function refusals(): array
    {
        return [
            'linked' => ['linked', AppUserRefusal::Linked],
            'protected' => ['protected', AppUserRefusal::Protected],
            'mismatch' => ['mismatch', AppUserRefusal::Mismatch],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_keeps_the_row_and_names_the_reason(string $reason, AppUserRefusal $expected): void
    {
        $this->answer(409, ['result' => 'refused', 'reason' => $reason]);

        $result = $this->deleteInApp();

        $this->assertSame(AppUserDeletionOutcome::Refused, $result->outcome);
        $this->assertSame($expected, $result->reason);
        $this->assertSame($expected->getLabel(), $result->message);
        $this->assertTrue($this->exists());
        $this->assertSame(AuditAction::AppUserDeletionRefused, $this->lastAudit()->action);
        $this->assertSame($reason, $this->lastAudit()->context['reason'] ?? null);
    }

    public function test_the_german_refusal_texts(): void
    {
        app()->setLocale('de');

        $this->assertSame('Mit dem Anmeldedienst verknüpft – über die Person löschen.', AppUserRefusal::Linked->getLabel());
        $this->assertSame('Geschützt (Notfall-Admin oder letzter Admin der App).', AppUserRefusal::Protected->getLabel());
        $this->assertSame('Die E-Mail-Adresse stimmt nicht mit der in der App überein.', AppUserRefusal::Mismatch->getLabel());
    }

    public function test_a_refusal_with_an_unknown_reason_stays_a_refusal(): void
    {
        $this->answer(409, ['result' => 'refused', 'reason' => 'later']);

        $result = $this->deleteInApp();

        $this->assertSame(AppUserDeletionOutcome::Refused, $result->outcome);
        $this->assertNull($result->reason);
        $this->assertSame('The app refused the deletion.', $result->message);
        $this->assertTrue($this->exists());
    }

    /**
     * @return array<string, array{int, array<string, mixed>|string, string}>
     */
    public static function failures(): array
    {
        return [
            'server error' => [500, ['message' => 'Server Error'], 'The app answered with an error (HTTP 500).'],
            'unauthorized' => [401, ['message' => 'Invalid signature'], 'The app rejected the signature (HTTP 401): check the secret of the service.'],
            'forbidden' => [403, '', 'The app rejected the signature (HTTP 403): check the secret of the service.'],
            'invalid json' => [200, 'deleted', 'The app gave no valid answer (HTTP 200, no JSON).'],
            'unknown result' => [200, ['result' => 'maybe'], 'The app gave an unknown answer (HTTP 200).'],
            'app without support (5.3)' => [200, ['ok' => true], 'The app did not confirm the deletion (HTTP 200 without result); it probably does not support app_user.deleted yet.'],
            'other 2xx' => [202, ['result' => 'deleted'], 'The app gave an unknown answer (HTTP 202).'],
            '409 without refusal' => [409, ['result' => 'deleted'], 'The app gave an unknown answer (HTTP 409).'],
            'not found route' => [404, ['message' => 'Not Found'], 'The app answered with an error (HTTP 404).'],
        ];
    }

    /**
     * @param  array<string, mixed>|string  $body
     */
    #[DataProvider('failures')]
    public function test_failures_keep_the_row(int $status, array|string $body, string $message): void
    {
        $this->answer($status, $body);

        $result = $this->deleteInApp();

        $this->assertSame(AppUserDeletionOutcome::Failed, $result->outcome);
        $this->assertSame($message, $result->message);
        $this->assertSame($status, $result->status);
        $this->assertTrue($this->exists());
        $this->assertSame(AuditAction::AppUserDeletionFailed, $this->lastAudit()->action);
        // Never the body of the app's answer in the audit log.
        $this->assertStringNotContainsString('Server Error', (string) json_encode($this->lastAudit()->context));
        Http::assertSentCount(1);
    }

    public function test_a_timeout_fails_without_retry(): void
    {
        Http::fake([self::URL => fn () => throw new ConnectionException('cURL error 28: Operation timed out after 10001 milliseconds')]);

        $result = $this->deleteInApp();

        $this->assertSame(AppUserDeletionOutcome::Failed, $result->outcome);
        $this->assertSame('The app did not answer (timeout or no connection).', $result->message);
        $this->assertNull($result->status);
        $this->assertTrue($this->exists());
        $this->assertSame(AuditAction::AppUserDeletionFailed, $this->lastAudit()->action);
        $this->assertSame(0, WebhookDelivery::query()->count());
    }

    public function test_every_call_gets_a_new_event_id(): void
    {
        $this->answer(500, ['message' => 'down']);

        $first = $this->deleteInApp();
        $second = $this->deleteInApp();

        $this->assertNotNull($first->eventId);
        $this->assertNotSame($first->eventId, $second->eventId);
        Http::assertSentCount(2);
    }

    public function test_linked_users_are_refused_without_calling_the_app(): void
    {
        Http::fake();
        $linked = $this->report('19', 'linked@example.test', 'sub-linked');

        $result = $this->deleteInApp($linked);

        $this->assertSame(AppUserDeletionOutcome::Refused, $result->outcome);
        $this->assertSame(AppUserRefusal::Linked, $result->reason);
        Http::assertNothingSent();
        $this->assertTrue($this->exists($linked));
        $this->assertSame(AuditAction::AppUserDeletionRefused, $this->lastAudit()->action);
    }

    public function test_services_without_webhook_fail_with_a_clear_message(): void
    {
        Http::fake();
        $this->shopping->forceFill(['webhook_url' => null])->save();

        $result = $this->deleteInApp($this->local->fresh());

        $this->assertSame(AppUserDeletionOutcome::Failed, $result->outcome);
        $this->assertSame('The service Shoppinglist has no webhook URL or secret, so the app cannot be asked.', $result->message);
        Http::assertNothingSent();
        $this->assertTrue($this->exists());
    }

    public function test_the_person_stays(): void
    {
        $this->answer(200, ['result' => 'deleted']);
        $person = User::factory()->create(['email' => 'test.local@example.test']);
        $this->assertSame($person->id, $this->local->linkedUser()?->id);

        $this->deleteInApp();

        $this->assertFalse($this->exists());
        $this->assertNotNull($person->fresh());
    }
}
