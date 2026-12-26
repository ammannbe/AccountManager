<?php

namespace App\Connectors\Vaultwarden;

use App\Connectors\ConnectorException;
use GuzzleHttp\Cookie\SetCookie;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * Admin API of a Vaultwarden server (src/api/admin.rs, needs ADMIN_TOKEN): POST /admin with the
 * form field token sets the session cookie VW_ADMIN (a JWT, ADMIN_SESSION_LIFETIME minutes, default
 * 20); every other call sends that cookie. The endpoints and what is still unverified are listed in
 * docs/vaultwarden.md.
 *
 * Vaultwarden limits admin logins (ADMIN_RATELIMIT_SECONDS 300, burst 3), so the cookie is cached
 * (encrypted) per server and token and only renewed when Vaultwarden answers 401. Only http(s) base
 * URLs, no redirects (neither the token nor the cookie go to another host), 10 s timeout. The user
 * objects are reduced to the fields below: Vaultwarden also returns the encrypted vault keys
 * (key, privateKey, accountKeys) and the security stamp, which never leave this class. Errors that
 * a retry cannot fix (wrong token, rejected values, redirects) are permanent; connection errors,
 * 429 and 5xx are retried. Neither the token nor the cookie are ever part of a message.
 */
class VaultwardenClient
{
    public const TIMEOUT = 10;

    public const COOKIE = 'VW_ADMIN';

    /**
     * Vaultwarden's UserStatus: Enabled = 0 (has a master password), Invited = 1.
     */
    public const STATUS_INVITED = 1;

    private readonly string $baseUrl;

    public function __construct(
        string $baseUrl,
        #[SensitiveParameter] private readonly string $adminToken,
        private readonly int $timeout = self::TIMEOUT,
    ) {
        $baseUrl = trim($baseUrl);

        if (! self::validBaseUrl($baseUrl)) {
            throw ConnectorException::permanent('The Vaultwarden URL must be an http(s) address without credentials, query or fragment.');
        }

        if (trim($adminToken) === '') {
            throw ConnectorException::permanent('The Vaultwarden connector needs the admin token.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * http or https with a host; no user info, query or fragment (a path like /vault is fine).
     */
    public static function validBaseUrl(string $url): bool
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            && ! isset($parts['user'])
            && ! isset($parts['pass'])
            && ! isset($parts['query'])
            && ! isset($parts['fragment']);
    }

    /**
     * Vaultwarden user ids are UUIDs: nothing else goes into a path.
     */
    public static function validId(string $id): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1;
    }

    /**
     * GET /admin/users → all users (JSON; /admin/users/overview is the HTML page).
     *
     * @return list<VaultwardenUser>
     */
    public function users(): array
    {
        $users = $this->send('get', 'users')->json();

        if (! is_array($users)) {
            throw new ConnectorException('Vaultwarden answered /admin/users without a list.');
        }

        return array_values(array_filter(array_map(fn (mixed $user): ?VaultwardenUser => is_array($user) ? VaultwardenUser::from($user) : null, $users)));
    }

    /**
     * GET /admin/users/by-mail/{mail}; null if Vaultwarden has no user with that address
     * (Vaultwarden compares in lower case).
     */
    public function userByMail(string $email): ?VaultwardenUser
    {
        $email = mb_strtolower(trim($email));

        if ($email === '' || ! str_contains($email, '@') || str_contains($email, '/')) {
            return null;
        }

        $user = $this->send('get', 'users/by-mail/'.rawurlencode($email), allowMissing: true)?->json();

        return is_array($user) ? VaultwardenUser::from($user) : null;
    }

    /**
     * GET /admin/users/{id}; null if Vaultwarden does not know the id.
     */
    public function user(string $id): ?VaultwardenUser
    {
        if (! self::validId($id)) {
            return null;
        }

        $user = $this->send('get', 'users/'.$id, allowMissing: true)?->json();

        return is_array($user) ? VaultwardenUser::from($user) : null;
    }

    /**
     * POST /admin/invite {email}: creates the invited user and lets Vaultwarden mail the invitation
     * (needs SMTP). Null if a user with that address exists already (409).
     */
    public function invite(string $email): ?VaultwardenUser
    {
        $response = $this->send('post', 'invite', ['email' => mb_strtolower(trim($email))], allowConflict: true);

        if ($response === null) {
            return null;
        }

        $user = $response->json();
        $user = is_array($user) ? VaultwardenUser::from($user) : null;

        if ($user === null) {
            throw new ConnectorException('Vaultwarden answered the invitation without the new user.');
        }

        return $user;
    }

    /**
     * POST /admin/users/{id}/invite/resend; false if the user already registered (400) or
     * does not exist (404).
     */
    public function resendInvitation(string $id): bool
    {
        return $this->send('post', 'users/'.$this->id($id).'/invite/resend', allowMissing: true, allowBadRequest: true) !== null;
    }

    /**
     * POST /admin/users/{id}/disable: Vaultwarden also resets the security stamp and removes the devices.
     */
    public function disable(string $id): void
    {
        $this->send('post', 'users/'.$this->id($id).'/disable');
    }

    public function enable(string $id): void
    {
        $this->send('post', 'users/'.$this->id($id).'/enable');
    }

    /**
     * POST /admin/users/{id}/deauth: ends all sessions (devices, security stamp).
     */
    public function deauthorize(string $id): void
    {
        $this->send('post', 'users/'.$this->id($id).'/deauth');
    }

    /**
     * POST /admin/users/{id}/delete: deletes the user with the whole vault, irrevocably. Only called
     * by the explicit panel action «Delete vault in Vaultwarden». False if the user was gone already.
     */
    public function deleteUser(string $id): bool
    {
        return $this->send('post', 'users/'.$this->id($id).'/delete', allowMissing: true) !== null;
    }

    /**
     * Forgets the cached admin session (e.g. after the token changed).
     */
    public function forgetSession(): void
    {
        Cache::forget($this->cacheKey());
    }

    private function id(string $id): string
    {
        if (! self::validId($id)) {
            throw ConnectorException::permanent('Invalid Vaultwarden user id.');
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return ($allowMissing is true ? Response|null : ($allowConflict is true ? Response|null : ($allowBadRequest is true ? Response|null : Response)))
     */
    private function send(string $method, string $path, array $data = [], bool $allowMissing = false, bool $allowConflict = false, bool $allowBadRequest = false): ?Response
    {
        [$cookie, $fresh] = $this->session();
        $response = $this->call($method, $path, $data, $cookie);

        // The cached session expired: log in once more (a fresh session is not retried, logins are limited).
        if ($response->status() === 401 && ! $fresh) {
            $this->forgetSession();
            $response = $this->call($method, $path, $data, $this->session()[0]);
        }

        if ($response->successful()) {
            return $response;
        }

        if (($response->status() === 404 && $allowMissing) || ($response->status() === 409 && $allowConflict) || ($response->status() === 400 && $allowBadRequest)) {
            return null;
        }

        $error = 'HTTP '.$response->status();

        if (! $response->redirect() && ($message = self::errorMessage($response)) !== '') {
            $error .= ' '.$message;
        }

        $call = strtoupper($method).' /admin/'.self::pathForMessage($path);

        if ($response->redirect() || in_array($response->status(), [400, 401, 403, 404, 405, 409, 415, 422], true)) {
            throw ConnectorException::permanent("Vaultwarden rejected {$call}: {$error}");
        }

        throw new ConnectorException("Vaultwarden failed on {$call}: {$error}");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function call(string $method, string $path, array $data, #[SensitiveParameter] string $cookie): Response
    {
        try {
            $request = $this->request()->withHeaders(['Cookie' => self::COOKIE.'='.$cookie]);

            // The admin POST/DELETE endpoints only accept JSON bodies (format = "application/json"), also when empty.
            if ($method !== 'get') {
                $request = $request->withBody($data === [] ? '{}' : (string) json_encode($data), 'application/json');
            }

            $response = $request->send(strtoupper($method), $path);
        } catch (ConnectionException $exception) {
            throw new ConnectorException('Vaultwarden is not reachable: '.self::connectionError($exception));
        }

        return $response;
    }

    /**
     * The admin session cookie: cached (encrypted) or a new login (fresh).
     *
     * @return array{0: string, 1: bool}
     */
    private function session(): array
    {
        $cached = Cache::get($this->cacheKey());

        if (is_string($cached)) {
            try {
                return [Crypt::decryptString($cached), false];
            } catch (DecryptException) {
                $this->forgetSession();
            }
        }

        return [$this->login(), true];
    }

    /**
     * POST /admin (form field token): 200 with Set-Cookie VW_ADMIN on success, 401 for a wrong
     * token, 429 when Vaultwarden's login limit is reached. The answer (an HTML page) is never kept.
     */
    private function login(): string
    {
        try {
            $response = Http::baseUrl($this->baseUrl.'/')
                ->withoutRedirecting()
                ->withUserAgent('AccountManager-Connectors')
                ->timeout($this->timeout)
                ->connectTimeout(5)
                ->asForm()
                ->post('admin', ['token' => $this->adminToken]);
        } catch (ConnectionException $exception) {
            throw new ConnectorException('Vaultwarden is not reachable: '.self::connectionError($exception));
        }

        if ($response->status() === 429) {
            throw new ConnectorException('Vaultwarden refused the admin login for now (too many logins, ADMIN_RATELIMIT_SECONDS); retried later.');
        }

        if (in_array($response->status(), [401, 403], true)) {
            throw ConnectorException::permanent('Vaultwarden rejected the admin token (HTTP '.$response->status().'): enter the plain ADMIN_TOKEN, not its Argon2 hash.');
        }

        if ($response->status() === 404) {
            throw ConnectorException::permanent('Vaultwarden has no admin panel at this URL (HTTP 404): is ADMIN_TOKEN set and the URL right?');
        }

        if ($response->redirect() || ! $response->successful()) {
            $permanent = $response->redirect() || $response->clientError();
            $message = 'Vaultwarden admin login failed (HTTP '.$response->status().($response->redirect() ? ', redirects are not followed' : '').').';

            throw new ConnectorException($message, $permanent);
        }

        [$cookie, $lifetime] = self::sessionCookie($response);

        if ($cookie === null) {
            throw ConnectorException::permanent('Vaultwarden answered the admin login without the VW_ADMIN cookie (is DISABLE_ADMIN_TOKEN on, or is a proxy dropping Set-Cookie?).');
        }

        // Renewed a minute before Vaultwarden lets it expire.
        Cache::put($this->cacheKey(), Crypt::encryptString($cookie), now()->addSeconds(max(60, min($lifetime, 20 * 60) - 60)));

        return $cookie;
    }

    /**
     * The VW_ADMIN value and its lifetime in seconds from the Set-Cookie headers.
     *
     * @return array{0: string|null, 1: int}
     */
    private static function sessionCookie(Response $response): array
    {
        foreach ($response->headers()['Set-Cookie'] ?? [] as $header) {
            $cookie = SetCookie::fromString((string) $header);
            $value = (string) $cookie->getValue();

            if ($cookie->getName() === self::COOKIE && $value !== '') {
                $maxAge = $cookie->getMaxAge();

                return [$value, is_numeric($maxAge) && (int) $maxAge > 0 ? (int) $maxAge : 20 * 60];
            }
        }

        return [null, 0];
    }

    /**
     * Vaultwarden's error JSON {message, errorModel: {message}}: only the message, short. HTML pages
     * (e.g. the login page of the 401 catcher) are not quoted.
     */
    private static function errorMessage(Response $response): string
    {
        $json = $response->json();
        $message = is_array($json) ? ($json['message'] ?? data_get($json, 'errorModel.message')) : null;

        return is_string($message) ? mb_substr(trim(strip_tags($message)), 0, 200) : '';
    }

    /**
     * The path without the address of a by-mail lookup.
     */
    private static function pathForMessage(string $path): string
    {
        return str_starts_with($path, 'users/by-mail/') ? 'users/by-mail/…' : $path;
    }

    private static function connectionError(ConnectionException $exception): string
    {
        // Guzzle's message holds the URL (without credentials), never the token or the cookie.
        return mb_substr(preg_replace('#/admin/users/by-mail/[^\s]+#', '/admin/users/by-mail/…', $exception->getMessage()) ?? '', 0, 300);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl.'/admin/')
            ->acceptJson()
            // Never send the token or the session on to another host.
            ->withoutRedirecting()
            ->withUserAgent('AccountManager-Connectors')
            ->timeout($this->timeout)
            ->connectTimeout(5);
    }

    private function cacheKey(): string
    {
        return 'connectors.vaultwarden.session.'.hash('sha256', $this->baseUrl."\n".$this->adminToken);
    }
}
