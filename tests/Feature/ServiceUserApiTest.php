<?php

namespace Tests\Feature;

use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ServiceUserApiTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-11-14 10:00:00'));
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist']);
        $this->secret = $this->shopping->rotateSecret();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function api(string $method, string $uri, array $data = [], ?string $secret = null, string $key = 'shoppinglist', array $headers = []): TestResponse
    {
        return $this->json($method, $uri, $data, ['Authorization' => 'Basic '.base64_encode($key.':'.($secret ?? $this->secret)), ...$headers]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function user(string $id, array $overrides = []): array
    {
        return [
            'id' => $id,
            'email' => "user{$id}@example.test",
            'name' => "User {$id}",
            'oidc_sub' => null,
            'last_login_at' => '2026-11-14T09:00:00+00:00',
            'created_at' => '2026-01-01T00:00:00+00:00',
            ...$overrides,
        ];
    }

    public function test_requests_without_valid_credentials_are_rejected(): void
    {
        $other = Service::factory()->create(['key' => 'recipes']);
        $otherSecret = $other->rotateSecret();

        $this->postJson('/api/service-users', $this->user('1'))->assertUnauthorized()->assertHeader('WWW-Authenticate');
        $this->api('POST', '/api/service-users', $this->user('1'), secret: 'wrong')->assertUnauthorized();
        $this->api('PUT', '/api/service-users', ['users' => []], secret: $otherSecret)->assertUnauthorized();
        $this->deleteJson('/api/service-users/1')->assertUnauthorized();

        $this->assertSame(0, ServiceUser::query()->count());
    }

    public function test_a_single_user_is_upserted(): void
    {
        $this->api('POST', '/api/service-users', $this->user('42', ['email' => ' Anna@Example.TEST ', 'name' => 'Anna']))
            ->assertOk()
            ->assertExactJson(['ok' => true]);

        $user = ServiceUser::query()->sole();
        $this->assertSame([$this->shopping->id, '42', 'anna@example.test', 'Anna', null], [$user->service_id, $user->external_id, $user->email, $user->name, $user->oidc_sub]);
        $this->assertSame('2026-11-14 10:00:00', $user->last_login_at?->setTimezone('Europe/Zurich')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-01', $user->external_created_at?->toDateString());

        // Linked later: same row, numeric ids are accepted.
        $this->api('POST', '/api/service-users', [...$this->user('42'), 'id' => 42, 'oidc_sub' => 'sub-anna', 'name' => null, 'last_login_at' => null])->assertOk();

        $user = ServiceUser::query()->sole();
        $this->assertSame(['sub-anna', null, null], [$user->oidc_sub, $user->name, $user->last_login_at]);
    }

    public function test_invalid_users_answer_422(): void
    {
        $this->api('POST', '/api/service-users', ['email' => 'no-mail'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id', 'email']);

        $this->api('POST', '/api/service-users', $this->user(str_repeat('x', 101), ['last_login_at' => 'gestern']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['id', 'last_login_at']);

        $this->api('PUT', '/api/service-users', [])->assertUnprocessable()->assertJsonValidationErrors('users');
        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1'), $this->user('1')]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('users.1.id');
        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1'), ['id' => '2']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('users.1.email');
        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1')]], headers: ['X-Sync-Started-At' => 'soon'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('X-Sync-Started-At');

        $this->assertSame(0, ServiceUser::query()->count());
    }

    public function test_the_full_sync_upserts_and_removes_the_missing_users(): void
    {
        $recipes = Service::factory()->create(['key' => 'recipes']);
        ServiceUser::query()->create(['service_id' => $recipes->id, 'external_id' => '1', 'email' => 'other@example.test', 'synced_at' => now()->subDay()]);

        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1'), $this->user('2'), $this->user('3')]])
            ->assertOk()
            ->assertExactJson(['upserted' => 3, 'removed' => 0]);

        $this->travel(1)->hours();

        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1', ['name' => 'Renamed']), $this->user('4')]])
            ->assertOk()
            ->assertExactJson(['upserted' => 2, 'removed' => 2]);

        $this->assertSame(['1', '4'], $this->shopping->serviceUsers()->orderBy('external_id')->pluck('external_id')->all());
        $this->assertSame('Renamed', $this->shopping->serviceUsers()->where('external_id', '1')->value('name'));
        // Other services are untouched.
        $this->assertSame(1, $recipes->serviceUsers()->count());

        $this->travel(1)->hours();
        $this->api('PUT', '/api/service-users', ['users' => []])->assertOk()->assertExactJson(['upserted' => 0, 'removed' => 2]);
    }

    public function test_a_chunked_sync_removes_only_with_the_complete_request(): void
    {
        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1'), $this->user('2'), $this->user('3')]])->assertOk();
        $this->travel(1)->hours();

        $startedAt = now()->toIso8601String();
        $headers = ['X-Sync-Started-At' => $startedAt];

        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1')], 'complete' => false], headers: $headers)
            ->assertOk()
            ->assertExactJson(['upserted' => 1, 'removed' => 0]);

        $this->travel(2)->minutes();
        // A single upsert during the sync counts as reported.
        $this->api('POST', '/api/service-users', $this->user('3'))->assertOk();

        $this->travel(2)->minutes();
        $this->api('PUT', '/api/service-users', ['users' => [$this->user('5')], 'complete' => true], headers: $headers)
            ->assertOk()
            ->assertExactJson(['upserted' => 1, 'removed' => 1]);

        $this->assertSame(['1', '3', '5'], $this->shopping->serviceUsers()->orderBy('external_id')->pluck('external_id')->all());
    }

    public function test_a_sync_start_in_the_future_removes_nothing_just_reported(): void
    {
        $this->api('PUT', '/api/service-users', ['users' => [$this->user('1')]], headers: ['X-Sync-Started-At' => now()->addDay()->toIso8601String()])
            ->assertOk()
            ->assertExactJson(['upserted' => 1, 'removed' => 0]);

        $this->assertSame(1, ServiceUser::query()->count());
    }

    public function test_the_full_sync_accepts_5000_users_at_most(): void
    {
        $users = array_map(fn (int $i): array => ['id' => (string) $i, 'email' => "u{$i}@example.test"], range(1, 5001));

        $this->api('PUT', '/api/service-users', ['users' => $users])->assertUnprocessable()->assertJsonValidationErrors('users');
        $this->api('PUT', '/api/service-users', ['users' => array_slice($users, 0, 5000)])->assertOk()->assertJson(['upserted' => 5000]);

        $this->assertSame(5000, ServiceUser::query()->count());
    }

    public function test_deleted_users_are_removed(): void
    {
        $this->api('POST', '/api/service-users', $this->user('7'))->assertOk();
        $recipes = Service::factory()->create(['key' => 'recipes']);
        ServiceUser::query()->create(['service_id' => $recipes->id, 'external_id' => '7', 'email' => 'other@example.test', 'synced_at' => now()]);

        $this->api('DELETE', '/api/service-users/7')->assertNoContent();
        $this->api('DELETE', '/api/service-users/unknown')->assertNoContent();

        $this->assertSame(0, $this->shopping->serviceUsers()->count());
        $this->assertSame(1, $recipes->serviceUsers()->count());
    }

    public function test_reported_users_are_matched_by_sub_then_by_email(): void
    {
        $anna = User::factory()->create(['email' => 'Anna@Example.test', 'oidc_sub' => 'sub-anna']);
        $ben = User::factory()->create(['email' => 'ben@example.test', 'oidc_sub' => 'sub-ben']);

        $this->api('PUT', '/api/service-users', ['users' => [
            $this->user('1', ['email' => 'ANNA@example.test']),
            $this->user('2', ['email' => 'anna@example.test', 'oidc_sub' => 'sub-ben']),
            $this->user('3', ['email' => 'nobody@example.test', 'oidc_sub' => 'sub-unknown']),
        ]])->assertOk();

        $rows = ServiceUser::query()->withMatchedUser()->orderBy('external_id')->get();
        $this->assertSame([$anna->id, $ben->id, null], $rows->pluck('matched_user_id')->all());
        $this->assertTrue($rows[1]->linkedUser()?->is($ben));
        $this->assertTrue(ServiceUser::query()->where('external_id', '1')->sole()->linkedUser()?->is($anna));
        $this->assertNull(ServiceUser::query()->where('external_id', '3')->sole()->linkedUser());
        $this->assertSame(['1', '2'], ServiceUser::query()->matched()->orderBy('external_id')->pluck('external_id')->all());
        $this->assertSame(['3'], ServiceUser::query()->matched(false)->pluck('external_id')->all());
    }

    public function test_deleting_a_service_deletes_its_reported_users(): void
    {
        $this->api('POST', '/api/service-users', $this->user('1'))->assertOk();

        $this->shopping->delete();

        $this->assertSame(0, ServiceUser::query()->count());
    }
}
