<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\Vaultwarden\VaultwardenClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesVaultwarden;
use Tests\TestCase;

/**
 * The Vaultwarden admin client against a fake admin API (Http::fake(), never a real server).
 */
class VaultwardenClientTest extends TestCase
{
    use FakesVaultwarden;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeVaultwarden();
    }

    private function client(string $token = self::VAULTWARDEN_TOKEN): VaultwardenClient
    {
        return new VaultwardenClient(self::VAULTWARDEN_URL, $token);
    }

    public function test_it_logs_in_once_and_reuses_the_encrypted_session_cookie(): void
    {
        $this->addVaultwardenUser('anna@example.test');

        $this->assertCount(1, $this->client()->users());
        $this->assertCount(1, $this->client()->users());

        $this->assertSame(1, $this->vaultwardenLogins);
        $this->assertSame(['POST /admin', 'GET /admin/users', 'GET /admin/users'], $this->vaultwardenCalls());

        // The token goes only as the form field of the login, the cookie with the other calls.
        $login = Http::recorded()->first()[0];
        $this->assertSame(self::VAULTWARDEN_TOKEN, $login->data()['token']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://vault.test/admin/users' && $request->header('Cookie') === ['VW_ADMIN=jwt-1']);
        Http::assertNotSent(fn (Request $request): bool => $request->url() !== 'https://vault.test/admin' && str_contains(json_encode($request->headers()).$request->body(), self::VAULTWARDEN_TOKEN));

        // The cached cookie is encrypted.
        $key = 'connectors.vaultwarden.session.'.hash('sha256', self::VAULTWARDEN_URL."\n".self::VAULTWARDEN_TOKEN);
        $this->assertIsString(Cache::get($key));
        $this->assertStringNotContainsString('jwt-1', (string) Cache::get($key));
    }

    public function test_an_expired_session_logs_in_again_once(): void
    {
        $this->client()->users();
        $this->vaultwardenSessions = [];

        $this->client()->users();

        $this->assertSame(2, $this->vaultwardenLogins);
        $this->assertSame(['POST /admin', 'GET /admin/users', 'GET /admin/users', 'POST /admin', 'GET /admin/users'], $this->vaultwardenCalls());
    }

    public function test_a_wrong_token_fails_for_good_without_the_token_in_the_message(): void
    {
        try {
            $this->client('wrong-token-123')->users();
            $this->fail('Expected an exception.');
        } catch (ConnectorException $exception) {
            $this->assertTrue($exception->permanent);
            $this->assertStringContainsString('rejected the admin token', $exception->getMessage());
            $this->assertStringNotContainsString('wrong-token-123', $exception->getMessage());
        }

        $this->assertSame(1, $this->vaultwardenLogins);
    }

    public function test_forbidden_is_permanent_and_server_errors_and_rate_limits_are_retried(): void
    {
        $this->addVaultwardenUser('anna@example.test');

        $this->vaultwardenFailures['GET /admin/users'] = 403;
        $this->assertFailure(fn () => $this->client()->users(), permanent: true, contains: 'HTTP 403');

        $this->vaultwardenFailures['GET /admin/users'] = 502;
        $this->assertFailure(fn () => $this->client()->users(), permanent: false, contains: 'HTTP 502');

        $this->vaultwardenFailures['GET /admin/users'] = 429;
        $this->assertFailure(fn () => $this->client()->users(), permanent: false, contains: 'HTTP 429');

        Cache::flush();
        $this->vaultwardenFailures['POST /admin'] = 429;
        $this->assertFailure(fn () => $this->client()->users(), permanent: false, contains: 'too many logins');
    }

    public function test_a_session_that_is_still_rejected_after_a_new_login_fails_for_good(): void
    {
        $this->vaultwardenFailures['GET /admin/users'] = [401, 401];
        $this->client()->forgetSession();

        $this->assertFailure(fn () => $this->client()->users(), permanent: true, contains: 'HTTP 401');
        // A fresh session is not retried: one login only (Vaultwarden limits them).
        $this->assertSame(1, $this->vaultwardenLogins);
    }

    public function test_connection_errors_are_retried(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 7: Failed to connect to vault.test')]);

        $this->assertFailure(fn () => $this->client()->users(), permanent: false, contains: 'not reachable');
    }

    public function test_redirects_are_never_followed(): void
    {
        $this->vaultwardenFailures['POST /admin'] = [302];
        $this->assertFailure(fn () => $this->client()->users(), permanent: true, contains: 'redirects are not followed');

        $this->vaultwardenFailures['GET /admin/users'] = 307;
        $this->assertFailure(fn () => $this->client()->users(), permanent: true, contains: 'HTTP 307');

        $this->assertSame(['POST /admin', 'POST /admin', 'GET /admin/users'], $this->vaultwardenCalls());
    }

    public function test_only_http_urls_without_credentials_are_accepted(): void
    {
        foreach (['ftp://vault.test', 'file:///etc/passwd', 'https://user:pass@vault.test', 'https://vault.test/?x=1', 'https://vault.test/#a', 'vault.test', ''] as $url) {
            $this->assertFalse(VaultwardenClient::validBaseUrl($url), $url);
        }

        $this->assertTrue(VaultwardenClient::validBaseUrl('http://vaultwarden:80'));
        $this->assertTrue(VaultwardenClient::validBaseUrl('https://vault.example.com/vault'));

        $this->expectException(ConnectorException::class);
        new VaultwardenClient('gopher://vault.test', self::VAULTWARDEN_TOKEN);
    }

    public function test_user_objects_never_carry_the_vault_keys(): void
    {
        $anna = $this->addVaultwardenUser('Anna@Example.test');
        $this->addVaultwardenUser('ben@example.test', registered: false);

        $users = $this->client()->users();

        $this->assertSame([$anna['id']], array_values(array_map(fn ($user) => $user->id, array_filter($users, fn ($user) => ! $user->invited))));
        $this->assertSame('anna@example.test', $users[0]->email);
        $this->assertSame('Anna', $users[0]->name);
        $this->assertTrue($users[0]->enabled);
        $this->assertSame('2026-03-04', $users[0]->createdAt?->toDateString());
        $this->assertSame('2026-12-20', $users[0]->lastActiveAt?->toDateString());
        $this->assertTrue($users[1]->invited);
        $this->assertNull($users[1]->name);

        $serialized = serialize($users);
        $this->assertStringNotContainsString('secret', $serialized);
    }

    public function test_lookups_invitations_and_user_actions(): void
    {
        $anna = $this->addVaultwardenUser('anna@example.test');
        $client = $this->client();

        $this->assertSame($anna['id'], $client->userByMail('ANNA@example.test')?->id);
        $this->assertNull($client->userByMail('nobody@example.test'));
        $this->assertNull($client->userByMail('../users'));
        $this->assertSame($anna['id'], $client->user($anna['id'])?->id);
        $this->assertNull($client->user('00000000-0000-0000-0000-000000000001'));
        $this->assertNull($client->user('../../config'));

        $ben = $client->invite('Ben@example.test');
        $this->assertNotNull($ben);
        $this->assertTrue($ben->invited);
        $this->assertSame('ben@example.test', $this->vaultwardenUsers[$ben->id]['email']);
        // Already there: no second invitation.
        $this->assertNull($client->invite('ben@example.test'));

        $this->assertTrue($client->resendInvitation($ben->id));
        $this->assertFalse($client->resendInvitation($anna['id']));

        $client->disable($anna['id']);
        $client->deauthorize($anna['id']);
        $this->assertFalse($this->vaultwardenUsers[$anna['id']]['userEnabled']);
        $client->enable($anna['id']);
        $this->assertTrue($this->vaultwardenUsers[$anna['id']]['userEnabled']);

        $this->assertTrue($client->deleteUser($ben->id));
        $this->assertFalse($client->deleteUser($ben->id));

        $this->expectException(ConnectorException::class);
        $client->disable('not-a-uuid');
    }

    public function test_post_calls_send_json(): void
    {
        $anna = $this->addVaultwardenUser('anna@example.test');

        $this->client()->disable($anna['id']);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/disable')
            && $request->header('Content-Type') === ['application/json']
            && $request->body() === '{}');
    }

    private function assertFailure(callable $call, bool $permanent, string $contains): void
    {
        try {
            $call();
            $this->fail('Expected a ConnectorException.');
        } catch (ConnectorException $exception) {
            $this->assertSame($permanent, $exception->permanent, $exception->getMessage());
            $this->assertStringContainsString($contains, $exception->getMessage());
            $this->assertStringNotContainsString(self::VAULTWARDEN_TOKEN, $exception->getMessage());
            $this->assertStringNotContainsString('jwt-', $exception->getMessage());
        }
    }
}
