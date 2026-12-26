<?php

namespace Tests\Feature;

use App\Connectors\ConnectorException;
use App\Connectors\Emby\EmbyClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Emby REST client (App\Connectors\Emby\EmbyClient), only against Http::fake().
 */
class EmbyClientTest extends TestCase
{
    private const ID = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private function client(): EmbyClient
    {
        return new EmbyClient('http://emby.test:8096/', 'emby-key');
    }

    public function test_requests_carry_the_key_only_to_the_configured_host(): void
    {
        Http::fake(['emby.test:8096/Users' => Http::response([['Name' => 'anna.muster', 'Id' => self::ID]])]);

        $this->assertSame([['Name' => 'anna.muster', 'Id' => self::ID]], $this->client()->users());

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://emby.test:8096/Users'
            && $request->hasHeader('X-Emby-Token', 'emby-key')
            && $request->hasHeader('Authorization', 'MediaBrowser Token="emby-key"')
            && $request->method() === 'GET');
    }

    public function test_user_lists_wrapped_in_items_are_accepted(): void
    {
        Http::fake(['emby.test:8096/Users' => Http::response(['Items' => [['Name' => 'bob', 'Id' => '12'], ['Name' => 'no id']], 'TotalRecordCount' => 2])]);

        $this->assertSame([['Name' => 'bob', 'Id' => '12']], $this->client()->users());
    }

    public function test_it_creates_users_and_sets_policy_configuration_and_password(): void
    {
        Http::fake([
            'emby.test:8096/Users/New' => Http::response(['Name' => 'anna.muster', 'Id' => self::ID]),
            'emby.test:8096/Users/*' => Http::response('', 204),
        ]);

        $client = $this->client();
        $this->assertSame(self::ID, $client->createUser('anna.muster')['Id']);
        $client->updatePolicy(self::ID, ['IsAdministrator' => false]);
        $client->updateConfiguration(self::ID, ['AudioLanguagePreference' => 'ger']);
        $client->setPassword(self::ID, 'correct horse battery');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://emby.test:8096/Users/New' && $request->data() === ['Name' => 'anna.muster']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://emby.test:8096/Users/'.self::ID.'/Policy' && $request->data() === ['IsAdministrator' => false]);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://emby.test:8096/Users/'.self::ID.'/Configuration' && $request->data() === ['AudioLanguagePreference' => 'ger']);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://emby.test:8096/Users/'.self::ID.'/Password'
            && $request->data() === ['Id' => self::ID, 'CurrentPw' => '', 'NewPw' => 'correct horse battery', 'ResetPassword' => false]);
    }

    public function test_missing_users_are_null_or_false(): void
    {
        Http::fake(['emby.test:8096/Users/*' => Http::response('User not found', 404)]);

        $this->assertNull($this->client()->user(self::ID));
        $this->assertFalse($this->client()->deleteUser(self::ID));
    }

    public function test_find_by_name_ignores_case_and_needs_a_unique_match(): void
    {
        Http::fake(['emby.test:8096/Users' => Http::response([['Name' => 'Anna.Muster', 'Id' => '1'], ['Name' => 'bob', 'Id' => '2']])]);

        $this->assertSame('1', $this->client()->findByName('anna.muster')['Id'] ?? null);
        $this->assertNull($this->client()->findByName('carla'));
        $this->assertNull($this->client()->findByName(' '));
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function statuses(): array
    {
        return [
            'unauthorized' => [401, true],
            'forbidden' => [403, true],
            'bad request' => [400, true],
            'server error' => [500, false],
            'unavailable' => [503, false],
            'too many requests' => [429, false],
        ];
    }

    #[DataProvider('statuses')]
    public function test_errors_are_permanent_or_retried(int $status, bool $permanent): void
    {
        Http::fake(['emby.test:8096/*' => Http::response('Nope', $status)]);

        try {
            $this->client()->systemInfo();
            $this->fail('An error status must throw.');
        } catch (ConnectorException $exception) {
            $this->assertSame($permanent, $exception->permanent);
            $this->assertStringContainsString("HTTP {$status}", $exception->getMessage());
        }
    }

    public function test_connection_errors_are_retried(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        try {
            $this->client()->users();
            $this->fail('A connection error must throw.');
        } catch (ConnectorException $exception) {
            $this->assertFalse($exception->permanent);
            $this->assertStringContainsString('Emby is not reachable', $exception->getMessage());
        }
    }

    public function test_redirects_are_never_followed(): void
    {
        Http::fake([
            'emby.test:8096/*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.com/collect']),
            'elsewhere.example.com/*' => Http::response(['stolen' => true]),
        ]);

        try {
            $this->client()->users();
            $this->fail('A redirect must throw.');
        } catch (ConnectorException $exception) {
            $this->assertTrue($exception->permanent);
        }

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'elsewhere.example.com'));
    }

    public function test_password_errors_never_contain_the_password_or_the_answer(): void
    {
        Http::fake(['emby.test:8096/Users/*' => Http::response('echo: correct horse battery', 500)]);

        try {
            $this->client()->setPassword(self::ID, 'correct horse battery');
            $this->fail('An error status must throw.');
        } catch (ConnectorException $exception) {
            $this->assertStringNotContainsString('correct horse battery', $exception->getMessage());
            $this->assertStringContainsString('HTTP 500', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidUrls(): array
    {
        return [
            'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://emby.test'],
            'credentials' => ['http://user:pass@emby.test'],
            'query' => ['http://emby.test/?api_key=x'],
            'no host' => ['http:///Users'],
            'empty' => [''],
        ];
    }

    #[DataProvider('invalidUrls')]
    public function test_only_http_base_urls_are_accepted(string $url): void
    {
        Http::fake();

        $this->assertFalse(EmbyClient::validBaseUrl($url));
        $this->expectException(ConnectorException::class);

        new EmbyClient($url, 'emby-key');
    }

    public function test_ids_that_are_no_emby_ids_never_reach_a_path(): void
    {
        Http::fake();

        $this->assertNull($this->client()->user('../System/Info'));
        $this->assertTrue(EmbyClient::validBaseUrl('https://emby.example.com/emby'));

        try {
            $this->client()->deleteUser('a/b');
            $this->fail('An invalid id must throw.');
        } catch (ConnectorException $exception) {
            $this->assertTrue($exception->permanent);
        }

        Http::assertNothingSent();
    }

    public function test_sessions_are_filtered_by_user_and_playback_is_stopped(): void
    {
        Http::fake([
            'emby.test:8096/Sessions' => Http::response([['Id' => 's1', 'UserId' => self::ID], ['Id' => 's2', 'UserId' => 'other']]),
            'emby.test:8096/Sessions/*' => Http::response('', 204),
        ]);

        $sessions = $this->client()->sessionsOf(self::ID);
        $this->assertSame(['s1'], array_column($sessions, 'Id'));

        $this->client()->stopPlayback('s1');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === 'http://emby.test:8096/Sessions/s1/Playing/Stop');
    }
}
