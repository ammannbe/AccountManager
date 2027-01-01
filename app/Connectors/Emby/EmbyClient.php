<?php

namespace App\Connectors\Emby;

use App\Avatars\AvatarImage;
use App\Connectors\ConnectorException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;

/**
 * REST API of an Emby server with an API key (Emby dashboard → Advanced → API keys): header
 * X-Emby-Token (plus the MediaBrowser Authorization header, like Wizarr's Emby client), JSON. The
 * endpoints and fields used here and what is still unverified are listed in docs/emby.md.
 *
 * Only http(s) base URLs, no redirects (the key never goes to another host), 10 s timeout. Ids are
 * checked before they go into a path. Errors that a retry cannot fix (wrong key, unknown endpoint,
 * rejected values, redirects) are permanent; connection errors, 429 and 5xx are retried.
 */
class EmbyClient
{
    public const TIMEOUT = 10;

    private readonly string $baseUrl;

    public function __construct(
        string $baseUrl,
        #[SensitiveParameter] private readonly string $apiKey,
        private readonly int $timeout = self::TIMEOUT,
    ) {
        $baseUrl = trim($baseUrl);

        if (! self::validBaseUrl($baseUrl)) {
            throw ConnectorException::permanent('The Emby URL must be an http(s) address without credentials, query or fragment.');
        }

        if (trim($apiKey) === '') {
            throw ConnectorException::permanent('The Emby connector needs an API key.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * http or https with a host; no user info, query or fragment (a path like /emby is fine).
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
     * GET /System/Info → {ServerName, Version, Id, …} (for «Test connection»).
     *
     * @return array<string, mixed>
     */
    public function systemInfo(): array
    {
        $info = $this->send('get', 'System/Info')->json();

        return is_array($info) ? $info : [];
    }

    /**
     * GET /Users → [{Name, Id, Policy, LastLoginDate, LastActivityDate, DateCreated, …}]. Some
     * versions wrap lists as {Items: […]}; both are accepted.
     *
     * @return list<array<string, mixed>>
     */
    public function users(): array
    {
        $users = $this->send('get', 'Users')->json();

        if (is_array($users) && isset($users['Items']) && is_array($users['Items'])) {
            $users = $users['Items'];
        }

        return is_array($users) ? array_values(array_filter($users, fn (mixed $user): bool => is_array($user) && isset($user['Id']))) : [];
    }

    /**
     * GET /Users/{id} → {Name, Id, Policy, Configuration, …}; null if Emby does not know the id.
     *
     * @return array<string, mixed>|null
     */
    public function user(string $id): ?array
    {
        if (! self::isUserId($id)) {
            return null;
        }

        $user = $this->send('get', 'Users/'.$id, allowMissing: true)?->json();

        return is_array($user) && isset($user['Id']) ? $user : null;
    }

    /**
     * The user with exactly this name (Emby compares names without case), null if none.
     *
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        $name = mb_strtolower(trim($name));

        if ($name === '') {
            return null;
        }

        $matches = array_values(array_filter($this->users(), fn (array $user): bool => mb_strtolower(trim((string) ($user['Name'] ?? ''))) === $name));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * POST /Users/New {Name} → the new user (without a password, so the caller sets one right away).
     *
     * @return array<string, mixed>
     */
    public function createUser(string $name): array
    {
        $user = $this->send('post', 'Users/New', ['Name' => $name])->json();

        if (! is_array($user) || ! isset($user['Id']) || ! self::validId((string) $user['Id'])) {
            throw new ConnectorException('Emby answered without the new user.');
        }

        return $user;
    }

    /**
     * POST /Users/{id}/Policy with the whole policy (Emby replaces it).
     *
     * @param  array<string, mixed>  $policy
     */
    public function updatePolicy(string $id, array $policy): void
    {
        $this->send('post', 'Users/'.$this->userId($id).'/Policy', $policy);
    }

    /**
     * POST /Users/{id}/Configuration with the whole configuration (languages, views, playback).
     *
     * @param  array<string, mixed>  $configuration
     */
    public function updateConfiguration(string $id, array $configuration): void
    {
        $this->send('post', 'Users/'.$this->userId($id).'/Configuration', $configuration);
    }

    /**
     * POST /Users/{id}/Password {Id, CurrentPw: "", NewPw, ResetPassword: false}: with an API key
     * (admin) Emby sets the password without the current one (same call as Wizarr's Emby client).
     * The password is never part of an error message.
     */
    public function setPassword(string $id, #[SensitiveParameter] string $password): void
    {
        $id = $this->userId($id);

        $this->send('post', 'Users/'.$id.'/Password', ['Id' => $id, 'CurrentPw' => '', 'NewPw' => $password, 'ResetPassword' => false], sensitive: true);
    }

    /**
     * DELETE /Users/{id}; false if the user does not exist (anymore).
     */
    public function deleteUser(string $id): bool
    {
        return $this->send('delete', 'Users/'.$this->userId($id), allowMissing: true) !== null;
    }

    /**
     * GET /Sessions, only the sessions of the user.
     *
     * @return list<array<string, mixed>>
     */
    public function sessionsOf(string $userId): array
    {
        $sessions = $this->send('get', 'Sessions')->json();

        return is_array($sessions)
            ? array_values(array_filter($sessions, fn (mixed $session): bool => is_array($session) && isset($session['Id']) && (string) ($session['UserId'] ?? '') === $userId))
            : [];
    }

    /**
     * POST /Sessions/{id}/Playing/Stop: ends the playback of a session.
     */
    public function stopPlayback(string $sessionId): void
    {
        $this->send('post', 'Sessions/'.$this->id($sessionId).'/Playing/Stop', allowMissing: true);
    }

    /**
     * POST /Users/{id}/Images/Primary: Emby expects the image Base64 encoded in the body with the image
     * type (image/jpeg, or image/png for a transparent avatar) as Content-Type (open MediaBrowser source ImageService.PostImage: Convert.FromBase64String;
     * dev.emby.media: "must be base64 encoded"). The picture is never part of an error message.
     */
    public function setPrimaryImage(string $id, string $image): void
    {
        $path = 'Users/'.$this->userId($id).'/Images/Primary';

        $this->check($this->attempt('post', $path, fn (PendingRequest $request) => $request->withBody(base64_encode($image), AvatarImage::mimeType($image))->post($path), sensitive: true), 'post', $path, sensitive: true);
    }

    /**
     * DELETE /Users/{id}/Images/Primary; false if the user or the picture does not exist.
     */
    public function deletePrimaryImage(string $id): bool
    {
        $path = 'Users/'.$this->userId($id).'/Images/Primary';

        return $this->check($this->attempt('delete', $path, fn (PendingRequest $request) => $request->delete($path)), 'delete', $path, allowMissing: true) !== null;
    }

    /**
     * GET /Users/{id}/Images/Primary → the raw image (as stored by Emby), null when there is none (404).
     * Larger answers than $maxBytes are refused.
     */
    public function primaryImage(string $id, int $maxBytes): ?string
    {
        $path = 'Users/'.$this->userId($id).'/Images/Primary';

        $response = $this->check($this->attempt('get', $path, fn (PendingRequest $request) => $request->accept('image/*')->get($path), sensitive: true), 'get', $path, allowMissing: true, sensitive: true);

        if ($response === null) {
            return null;
        }

        $body = $response->body();

        if (strlen($body) > $maxBytes) {
            throw ConnectorException::permanent("The Emby picture of user {$id} is larger than allowed.");
        }

        return $body === '' ? null : $body;
    }

    /**
     * Emby ids are GUIDs (32 hex characters, sometimes with dashes) or numbers: nothing else goes
     * into a path.
     */
    public static function validId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9-]{1,64}$/', $id) === 1;
    }

    /**
     * Emby user ids are GUIDs (32 hex characters, or with dashes). A name such as "dominik" passes
     * validId() but Emby answers GET /Users/dominik with HTTP 500 "Unrecognized Guid format", so
     * anything entered by hand is only an id when it has this shape (otherwise it is a name).
     */
    public static function isUserId(string $id): bool
    {
        return preg_match('/^(?:[0-9a-f]{32}|[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/i', $id) === 1;
    }

    private function userId(string $id): string
    {
        if (! self::isUserId($id)) {
            throw ConnectorException::permanent("Invalid Emby user id \"{$id}\".");
        }

        return $id;
    }

    private function id(string $id): string
    {
        if (! self::validId($id)) {
            throw ConnectorException::permanent("Invalid Emby id \"{$id}\".");
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return ($allowMissing is true ? Response|null : Response)
     */
    private function send(string $method, string $path, #[SensitiveParameter] array $data = [], bool $allowMissing = false, bool $sensitive = false): ?Response
    {
        $response = $this->attempt($method, $path, fn (PendingRequest $request) => $request->{$method}($path, $data), $sensitive);

        return $this->check($response, $method, $path, $allowMissing, $sensitive);
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function attempt(string $method, string $path, callable $call, bool $sensitive = false): Response
    {
        try {
            return $call($this->request());
        } catch (ConnectionException $exception) {
            throw new ConnectorException('Emby is not reachable: '.($sensitive ? 'connection failed' : $exception->getMessage()), previous: $sensitive ? null : $exception);
        }
    }

    /**
     * @return ($allowMissing is true ? Response|null : Response)
     */
    private function check(Response $response, string $method, string $path, bool $allowMissing = false, bool $sensitive = false): ?Response
    {
        if ($response->successful()) {
            return $response;
        }

        if ($response->status() === 404 && $allowMissing) {
            return null;
        }

        $error = 'HTTP '.$response->status();

        if (! $sensitive && ! $response->redirect()) {
            $error = trim($error.' '.mb_substr(trim(strip_tags($response->body())), 0, 300));
        }

        // Wrong key, unknown endpoint or rejected values do not get better with retries; a redirect
        // is never followed (the key would go along).
        if ($response->redirect() || in_array($response->status(), [400, 401, 403, 404, 405, 409, 422], true)) {
            throw ConnectorException::permanent("Emby rejected {$method} /{$path}: {$error}");
        }

        throw new ConnectorException("Emby failed on {$method} /{$path}: {$error}");
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl.'/')
            ->withHeaders([
                'X-Emby-Token' => $this->apiKey,
                'Authorization' => 'MediaBrowser Token="'.$this->apiKey.'"',
            ])
            ->acceptJson()
            ->asJson()
            // Never send the API key on to another host.
            ->withoutRedirecting()
            ->withUserAgent('AccountManager-Connectors')
            ->timeout($this->timeout)
            ->connectTimeout(5);
    }
}
