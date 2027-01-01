<?php

namespace App\Identity;

use App\Avatars\AvatarImage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Pocket ID admin API (https://pocket-id.org/docs/api). The user id is the "sub" of the tokens.
 *
 * v2 serves the admin endpoints under /api (/api/users), v3 under /api/admin (/api/admin/users); bodies and
 * response fields used here are the same. With the API version "auto" the first call probes /api/admin/users
 * (404 or no JSON → v2), so the app can be deployed before and after the Pocket ID upgrade.
 */
class PocketIdProvider implements IdentityProvider
{
    private const PAGE_SIZE = 100;

    private const PREFIX_V2 = '/api';

    private const PREFIX_V3 = '/api/admin';

    /** Resolved path prefix of the admin endpoints. */
    private ?string $prefix = null;

    /**
     * @param  string  $apiVersion  auto (probe once), v2 or v3 (fixed)
     */
    public function __construct(
        private readonly string $url,
        private readonly string $apiKey,
        private readonly string $loginCodeTtl = '1h',
        private readonly int $timeout = 15,
        private readonly string $apiVersion = 'auto',
    ) {}

    public function manages(): bool
    {
        return true;
    }

    public function findUserByEmail(string $email): ?IdentityUser
    {
        $email = mb_strtolower(trim($email));

        foreach ($this->users() as $user) {
            if ($user->email !== null && mb_strtolower($user->email) === $email) {
                return $user;
            }
        }

        return null;
    }

    public function users(): array
    {
        return array_map($this->toUser(...), $this->paginate($this->path('/users')));
    }

    public function createUser(string $email, string $name, ?string $locale = null, ?string $username = null): IdentityUser
    {
        if ($username !== null) {
            // Exactly this username: a taken one fails instead of getting a suffix.
            $username = mb_strtolower(trim($username));

            if ($this->usernameOwner($username) !== null) {
                throw IdentityProviderException::usernameTaken($username);
            }
        }

        $response = $this->sendWithUsername('post', $this->path('/users'), $username, [
            'username' => $username ?? $this->uniqueUsername($email),
            'email' => $email,
            'emailVerified' => true,
            ...$this->names($name, $email),
            'locale' => $locale,
            'isAdmin' => false,
        ]);

        return $this->toUser((array) $response->json());
    }

    public function updateUser(string $userId, string $name, ?string $email = null, ?string $username = null): void
    {
        $current = (array) $this->send('get', $this->path("/users/{$userId}"))->json();

        if ($username !== null) {
            $username = mb_strtolower(trim($username));
            $owner = $username === mb_strtolower((string) ($current['username'] ?? '')) ? null : $this->usernameOwner($username);

            if ($owner !== null && $owner !== $userId) {
                throw IdentityProviderException::usernameTaken($username);
            }
        }

        // The update replaces the whole user: everything not changed here is sent back as it is.
        $this->sendWithUsername('put', $this->path("/users/{$userId}"), $username, [
            'username' => $username ?? ($current['username'] ?? ''),
            'email' => $email ?? ($current['email'] ?? null),
            'emailVerified' => $email !== null ? true : (bool) ($current['emailVerified'] ?? false),
            ...$this->names($name, $email ?? (string) ($current['email'] ?? '')),
            'locale' => $current['locale'] ?? null,
            'isAdmin' => (bool) ($current['isAdmin'] ?? false),
            'disabled' => (bool) ($current['disabled'] ?? false),
        ]);
    }

    /**
     * @return array{firstName: string, lastName: string, displayName: string}
     */
    private function names(string $name, string $email): array
    {
        $name = trim($name) !== '' ? trim($name) : Str::before($email, '@');
        $firstName = Str::before($name, ' ');
        $lastName = trim(Str::after($name, $firstName));

        return [
            'firstName' => Str::limit($firstName, 50, ''),
            'lastName' => Str::limit($lastName, 50, ''),
            'displayName' => Str::limit($name, 100, ''),
        ];
    }

    public function syncGroups(string $userId, array $groups, array $managed): void
    {
        $groupIds = $this->groupIds($groups);

        $current = (array) $this->send('get', $this->path("/users/{$userId}/groups"))->json();

        // Groups the AccountManager does not manage stay as they are.
        $kept = collect($current)
            ->reject(fn (array $group): bool => in_array($group['name'] ?? null, $managed, true))
            ->pluck('id');

        $ids = $kept->merge(array_values($groupIds))->unique()->values()->all();

        $this->send('put', $this->path("/users/{$userId}/user-groups"), ['userGroupIds' => $ids]);
    }

    public function sendLoginCode(string $userId): void
    {
        $this->send('post', $this->path("/users/{$userId}/one-time-access-email"), ['ttl' => $this->loginCodeTtl]);
    }

    /**
     * PUT /users/{id}/profile-picture (v2 /api/…, v3 /api/admin/…), multipart field `file` (the stored JPEG or transparent PNG, sent with its own type;
     * Pocket ID scales it to its own square PNG). Needs the API key scope users:write. Pocket ID rate
     * limits this route, so bulk syncs go through the queue one by one.
     */
    public function setProfilePicture(string $userId, string $image): void
    {
        $path = $this->path('/users/'.$this->userIdForPath($userId).'/profile-picture');

        try {
            // Without asJson(): its Content-Type header would replace the multipart boundary.
            $this->baseClient()->attach('file', $image, 'avatar.'.AvatarImage::extension($image), ['Content-Type' => AvatarImage::mimeType($image)])->put($path)->throw();
        } catch (RequestException|ConnectionException $exception) {
            // Never the body: it is the picture.
            $status = $exception instanceof RequestException ? 'HTTP '.$exception->response->status() : 'connection failed';

            throw new IdentityProviderException("Pocket ID put {$path} failed: {$status}", previous: $exception instanceof RequestException ? null : $exception);
        }
    }

    /**
     * DELETE /users/{id}/profile-picture: Pocket ID shows its generated default again; 404 (user gone) is fine.
     */
    public function removeProfilePicture(string $userId): void
    {
        $path = $this->path('/users/'.$this->userIdForPath($userId).'/profile-picture');

        try {
            $response = $this->client()->delete($path);
        } catch (ConnectionException $exception) {
            throw new IdentityProviderException("Pocket ID delete {$path} failed: ".$exception->getMessage(), previous: $exception);
        }

        if ($response->status() !== 404 && ! $response->successful()) {
            throw new IdentityProviderException("Pocket ID delete {$path} failed: HTTP {$response->status()}");
        }
    }

    /**
     * Pocket ID user ids are UUIDs: nothing else goes into a path.
     */
    private function userIdForPath(string $userId): string
    {
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/', $userId) !== 1) {
            throw new IdentityProviderException('Invalid Pocket ID user id.');
        }

        return $userId;
    }

    /**
     * Ids of the groups by name, creating missing ones.
     *
     * @param  list<string>  $names
     * @return array<string, string>
     */
    private function groupIds(array $names): array
    {
        if ($names === []) {
            return [];
        }

        $existing = collect($this->paginate($this->path('/user-groups')))->pluck('id', 'name')->all();

        $ids = [];

        foreach ($names as $name) {
            $ids[$name] = $existing[$name]
                ?? (string) $this->send('post', $this->path('/user-groups'), ['friendlyName' => $name, 'name' => $name])->json('id');
        }

        return $ids;
    }

    /**
     * Id of the user with the username (case-insensitive), null when nobody has it.
     */
    private function usernameOwner(string $username): ?string
    {
        foreach ($this->paginate($this->path('/users')) as $user) {
            if (mb_strtolower((string) ($user['username'] ?? '')) === $username) {
                return (string) $user['id'];
            }
        }

        return null;
    }

    /**
     * Like send(); a rejected request with an explicit username that names the username (Pocket ID
     * answers a taken one with a 4xx error, e.g. after a race with another admin) gets the clear message.
     *
     * @param  array<string, mixed>  $data
     */
    private function sendWithUsername(string $method, string $path, ?string $username, array $data): Response
    {
        try {
            return $this->send($method, $path, $data);
        } catch (IdentityProviderException $exception) {
            $previous = $exception->getPrevious();
            $response = $previous instanceof RequestException ? $previous->response : null;

            if ($username !== null && $response !== null && $response->clientError() && str_contains(mb_strtolower($response->body()), 'username')) {
                throw IdentityProviderException::usernameTaken($username);
            }

            throw $exception;
        }
    }

    private function uniqueUsername(string $email): string
    {
        $base = Str::of(Str::before($email, '@'))->lower()->ascii()->replaceMatches('/[^a-z0-9._-]+/', '')->limit(40, '')->toString();
        $base = $base !== '' ? $base : 'user';

        $taken = collect($this->paginate($this->path('/users')))->pluck('username')->map(fn ($name) => mb_strtolower((string) $name))->all();

        $username = $base;
        $suffix = 2;

        while (in_array($username, $taken, true)) {
            $username = $base.$suffix++;
        }

        return $username;
    }

    /**
     * Admin endpoint path of the Pocket ID version in use, e.g. "/users" → /api/users (v2) or /api/admin/users (v3).
     */
    private function path(string $path): string
    {
        return ($this->prefix ??= $this->resolvePrefix()).$path;
    }

    private function resolvePrefix(): string
    {
        return match (strtolower(ltrim($this->apiVersion, 'v'))) {
            '2' => self::PREFIX_V2,
            '3' => self::PREFIX_V3,
            // Short-lived: the provider is built per resolution, and a Pocket ID upgrade should be picked up within a minute.
            default => Cache::remember('identity.pocket_id.api_prefix.'.md5($this->url), 60, $this->probePrefix(...)),
        };
    }

    /**
     * v3 answers /api/admin/users with a paginated JSON list; v2 does not know the path (404, or the web app).
     * Anything else (bad key, missing scope, server error) is not a version answer and fails like any API call.
     */
    private function probePrefix(): string
    {
        $path = self::PREFIX_V3.'/users';

        try {
            $response = $this->client()->get($path, ['pagination' => ['page' => 1, 'limit' => 1]]);
        } catch (ConnectionException $exception) {
            throw new IdentityProviderException("Pocket ID get {$path} failed: ".$exception->getMessage(), previous: $exception);
        }

        if ($response->status() === 404) {
            return self::PREFIX_V2;
        }

        if (! $response->successful()) {
            throw new IdentityProviderException("Pocket ID get {$path} failed: HTTP {$response->status()}");
        }

        $json = $response->json();

        return is_array($json) && array_key_exists('data', $json) ? self::PREFIX_V3 : self::PREFIX_V2;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function paginate(string $path): array
    {
        $items = [];
        $page = 1;

        do {
            $response = $this->send('get', $path, ['pagination' => ['page' => $page, 'limit' => self::PAGE_SIZE]]);
            /** @var list<array<string, mixed>> $data */
            $data = array_values((array) $response->json('data', []));
            $items = [...$items, ...$data];
            $totalPages = (int) $response->json('pagination.totalPages', 1);
            $page++;
        } while ($data !== [] && $page <= $totalPages);

        return $items;
    }

    /**
     * @param  array<string, mixed>  $user
     */
    private function toUser(array $user): IdentityUser
    {
        return new IdentityUser(
            id: (string) $user['id'],
            email: isset($user['email']) ? (string) $user['email'] : null,
            name: (string) (($user['displayName'] ?? '') ?: trim(($user['firstName'] ?? '').' '.($user['lastName'] ?? ''))),
            disabled: (bool) ($user['disabled'] ?? false),
            groups: array_values(array_map('strval', array_filter(array_column((array) ($user['userGroups'] ?? []), 'name')))),
            username: isset($user['username']) ? (string) $user['username'] : null,
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $path, array $data = []): Response
    {
        try {
            return $this->client()->{$method}($path, $data)->throw();
        } catch (RequestException|ConnectionException $exception) {
            throw new IdentityProviderException("Pocket ID {$method} {$path} failed: ".$exception->getMessage(), previous: $exception);
        }
    }

    private function client(): PendingRequest
    {
        return $this->baseClient()->asJson();
    }

    private function baseClient(): PendingRequest
    {
        return Http::baseUrl($this->url)
            ->withHeaders(['X-API-KEY' => $this->apiKey])
            ->acceptJson()
            ->timeout($this->timeout);
    }
}
