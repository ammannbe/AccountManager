<?php

namespace Tests\Concerns;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A small Vaultwarden admin API behind Http::fake() (only the calls of
 * App\Connectors\Vaultwarden\VaultwardenClient, shaped like src/api/admin.rs): the login with the
 * admin token sets the VW_ADMIN cookie, the user JSON holds the vault keys like the real one (so
 * tests can check they are dropped), failures per call ("POST /admin/users/{id}/disable" => 500).
 */
trait FakesVaultwarden
{
    public const VAULTWARDEN_HOST = 'vault.test';

    public const VAULTWARDEN_URL = 'https://vault.test';

    public const VAULTWARDEN_TOKEN = 'vw-admin-token';

    /**
     * Vaultwarden users by id.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $vaultwardenUsers = [];

    /**
     * Status per call, e.g. ['POST /admin/users/{id}/disable' => 500] ({id} matches any id).
     *
     * @var array<string, int|list<int>>
     */
    protected array $vaultwardenFailures = [];

    /**
     * Session cookies the fake accepts.
     *
     * @var list<string>
     */
    protected array $vaultwardenSessions = [];

    protected int $vaultwardenLogins = 0;

    protected function fakeVaultwarden(): void
    {
        Http::fake(fn (Request $request): PromiseInterface => $this->vaultwardenAnswer($request));
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function addVaultwardenUser(string $email, bool $registered = true, array $extra = []): array
    {
        $id = (string) Str::uuid();

        return $this->vaultwardenUsers[$id] = $extra + [
            '_status' => $registered ? 0 : 1,
            'id' => $id,
            'name' => $registered ? Str::before($email, '@') : '',
            'email' => mb_strtolower($email),
            'emailVerified' => $registered,
            'userEnabled' => true,
            'twoFactorEnabled' => false,
            'key' => $registered ? '2.secret-encrypted-user-key' : null,
            'privateKey' => $registered ? '2.secret-encrypted-private-key' : null,
            'accountKeys' => $registered ? ['publicKeyEncryptionKeyPair' => ['wrappedPrivateKey' => '2.secret-wrapped']] : null,
            'securityStamp' => 'secret-security-stamp',
            'creationDate' => '2026-03-04T05:06:07.000000Z',
            'createdAt' => '2026-03-04 06:06:07 CET',
            'lastActive' => $registered ? '2026-12-20 09:30:00 CET' : null,
            'object' => 'profile',
        ];
    }

    /**
     * The user registers (sets the master password) after the invitation.
     */
    protected function registerVaultwardenUser(string $id): void
    {
        $this->vaultwardenUsers[$id]['_status'] = 0;
        $this->vaultwardenUsers[$id]['name'] = Str::before((string) $this->vaultwardenUsers[$id]['email'], '@');
        $this->vaultwardenUsers[$id]['key'] = '2.secret-encrypted-user-key';
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function vaultwardenUserWithMail(string $email): ?array
    {
        foreach ($this->vaultwardenUsers as $user) {
            if ($user['email'] === mb_strtolower($email)) {
                return $user;
            }
        }

        return null;
    }

    /**
     * "METHOD /path" of every call to the fake, in order.
     *
     * @return list<string>
     */
    protected function vaultwardenCalls(): array
    {
        return array_values(array_map(
            fn (array $pair): string => $pair[0]->method().' '.(parse_url($pair[0]->url(), PHP_URL_PATH) ?: '/'),
            Http::recorded()->all(),
        ));
    }

    private function vaultwardenAnswer(Request $request): PromiseInterface
    {
        $parts = parse_url($request->url());

        if (($parts['host'] ?? '') !== self::VAULTWARDEN_HOST || ($parts['scheme'] ?? '') !== 'https') {
            return Http::response('Unexpected host '.($parts['host'] ?? ''), 599);
        }

        $method = $request->method();
        $path = $parts['path'] ?? '/';
        $pattern = preg_replace('#^/admin/users/(?!by-mail/)[^/]+#', '/admin/users/{id}', $path) ?? $path;
        $pattern = preg_replace('#^/admin/users/by-mail/.+$#', '/admin/users/by-mail/{mail}', $pattern) ?? $pattern;

        if (($status = $this->vaultwardenFailure("{$method} {$pattern}")) !== null) {
            return Http::response(['message' => "Fake failure {$status}", 'object' => 'error'], $status);
        }

        if ($method === 'POST' && $path === '/admin') {
            return $this->vaultwardenLogin($request);
        }

        if (! in_array($this->vaultwardenCookie($request), $this->vaultwardenSessions, true)) {
            return Http::response(['message' => 'Authorization failed.', 'object' => 'error'], 401);
        }

        // Rocket only routes the admin POST/DELETE calls with a JSON body.
        if ($method !== 'GET' && ! str_starts_with($request->header('Content-Type')[0] ?? '', 'application/json')) {
            return Http::response('Not found', 404);
        }

        $id = preg_match('#^/admin/users/([^/]+)#', $path, $match) === 1 ? $match[1] : null;
        $user = $id !== null ? ($this->vaultwardenUsers[$id] ?? null) : null;

        return match ("{$method} {$pattern}") {
            'GET /admin/users' => Http::response(array_values($this->vaultwardenUsers)),
            'GET /admin/users/by-mail/{mail}' => ($found = $this->vaultwardenUserWithMail(rawurldecode(substr($path, strlen('/admin/users/by-mail/'))))) !== null
                ? Http::response($this->vaultwardenWithoutLastActive($found))
                : $this->vaultwardenMissing(),
            'GET /admin/users/{id}' => $user !== null ? Http::response($this->vaultwardenWithoutLastActive($user)) : $this->vaultwardenMissing(),
            'POST /admin/invite' => $this->vaultwardenInvite($request),
            'POST /admin/users/{id}/disable' => $this->vaultwardenSet($id, ['userEnabled' => false]),
            'POST /admin/users/{id}/enable' => $this->vaultwardenSet($id, ['userEnabled' => true]),
            'POST /admin/users/{id}/deauth' => $this->vaultwardenSet($id, ['securityStamp' => 'secret-new-stamp']),
            'POST /admin/users/{id}/invite/resend' => match (true) {
                $user === null => $this->vaultwardenMissing(),
                (int) $user['_status'] === 0 => Http::response(['message' => 'User already accepted invitation', 'object' => 'error'], 400),
                default => Http::response(),
            },
            'POST /admin/users/{id}/delete' => $this->vaultwardenDelete($id),
            default => Http::response('Not found', 404),
        };
    }

    private function vaultwardenLogin(Request $request): PromiseInterface
    {
        $this->vaultwardenLogins++;

        if (($request->data()['token'] ?? null) !== self::VAULTWARDEN_TOKEN) {
            return Http::response('<html>Invalid admin token, please try again.</html>', 401);
        }

        $cookie = 'jwt-'.$this->vaultwardenLogins;
        $this->vaultwardenSessions[] = $cookie;

        return Http::response('<html>admin settings</html>', 200, [
            'Set-Cookie' => 'VW_ADMIN'.'='.$cookie.'; HttpOnly; SameSite=Strict; Secure; Path=/admin; Max-Age=1200',
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    private function vaultwardenCookie(Request $request): ?string
    {
        foreach (explode(';', $request->header('Cookie')[0] ?? '') as $pair) {
            [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, null);

            if ($name === 'VW_ADMIN') {
                return $value;
            }
        }

        return null;
    }

    private function vaultwardenInvite(Request $request): PromiseInterface
    {
        $email = mb_strtolower((string) ($request->data()['email'] ?? ''));

        if ($this->vaultwardenUserWithMail($email) !== null) {
            return Http::response(['message' => 'User already exists', 'object' => 'error'], 409);
        }

        return Http::response($this->addVaultwardenUser($email, registered: false));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function vaultwardenSet(?string $id, array $values): PromiseInterface
    {
        if ($id === null || ! isset($this->vaultwardenUsers[$id])) {
            return $this->vaultwardenMissing();
        }

        $this->vaultwardenUsers[$id] = $values + $this->vaultwardenUsers[$id];

        return Http::response();
    }

    private function vaultwardenDelete(?string $id): PromiseInterface
    {
        if ($id === null || ! isset($this->vaultwardenUsers[$id])) {
            return $this->vaultwardenMissing();
        }

        unset($this->vaultwardenUsers[$id]);

        return Http::response();
    }

    /**
     * by-mail and users/{id} answer without lastActive (only /admin/users has it).
     *
     * @param  array<string, mixed>  $user
     * @return array<string, mixed>
     */
    private function vaultwardenWithoutLastActive(array $user): array
    {
        unset($user['lastActive']);

        return $user;
    }

    private function vaultwardenMissing(): PromiseInterface
    {
        return Http::response(['message' => "User doesn't exist", 'object' => 'error'], 404);
    }

    private function vaultwardenFailure(string $call): ?int
    {
        if (! isset($this->vaultwardenFailures[$call])) {
            return null;
        }

        $failure = $this->vaultwardenFailures[$call];

        if (is_array($failure)) {
            $status = array_shift($failure);
            $this->vaultwardenFailures[$call] = $failure;

            if ($failure === []) {
                unset($this->vaultwardenFailures[$call]);
            }

            return $status;
        }

        return $failure;
    }
}
