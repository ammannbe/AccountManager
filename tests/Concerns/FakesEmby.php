<?php

namespace Tests\Concerns;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A small Emby server behind Http::fake() (only the calls of App\Connectors\Emby\EmbyClient): users
 * with policy and configuration, sessions and failures per call ("POST /Users/{id}/Policy" => 500).
 * Passwords are not kept; tests read them from the recorded requests.
 */
trait FakesEmby
{
    public const EMBY_HOST = 'emby.test:8096';

    public const EMBY_URL = 'http://emby.test:8096';

    /**
     * Emby users by id.
     *
     * @var array<array-key, array<string, mixed>>
     */
    protected array $embyUsers = [];

    /**
     * @var list<array<string, mixed>>
     */
    protected array $embySessions = [];

    /**
     * Status per call, e.g. ['POST /Users/{id}/Policy' => 500] ({id} matches any id).
     *
     * @var array<string, int|list<int>>
     */
    protected array $embyFailures = [];

    /**
     * Primary images by user id (the decoded bytes; POST expects them Base64 encoded like Emby).
     *
     * @var array<array-key, string>
     */
    protected array $embyImages = [];

    private int $embyNextId = 1;

    protected function fakeEmby(): void
    {
        Http::fake(fn (Request $request): PromiseInterface => $this->embyAnswer($request));
    }

    /**
     * @param  array<string, mixed>  $policy
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function addEmbyUser(string $name, array $policy = [], array $extra = []): array
    {
        $id = sprintf('%032x', 0xE0000 + $this->embyNextId++);

        return $this->embyUsers[$id] = $extra + [
            'Name' => $name,
            'Id' => $id,
            'Policy' => $policy + ['IsAdministrator' => false, 'IsDisabled' => false, 'EnableAllFolders' => true, 'EnabledFolders' => []],
            'Configuration' => ['AudioLanguagePreference' => ''],
            'LastLoginDate' => null,
            'DateCreated' => '2026-01-02T10:00:00.0000000Z',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function embyUserNamed(string $name): ?array
    {
        foreach ($this->embyUsers as $user) {
            if (mb_strtolower($user['Name']) === mb_strtolower($name)) {
                return $user;
            }
        }

        return null;
    }

    /**
     * The passwords the connector set (from the recorded requests).
     *
     * @return list<string>
     */
    protected function embyPasswords(): array
    {
        return array_values(array_map(
            fn (array $pair): string => (string) ($pair[0]->data()['NewPw'] ?? ''),
            array_filter(Http::recorded()->all(), fn (array $pair): bool => str_ends_with(parse_url($pair[0]->url(), PHP_URL_PATH) ?: '', '/Password')),
        ));
    }

    /**
     * "METHOD /path" of every call, in order.
     *
     * @return list<string>
     */
    protected function embyCalls(): array
    {
        return array_values(array_map(
            fn (array $pair): string => $pair[0]->method().' '.(parse_url($pair[0]->url(), PHP_URL_PATH) ?: '/'),
            Http::recorded()->all(),
        ));
    }

    private function embyAnswer(Request $request): PromiseInterface
    {
        $parts = parse_url($request->url());
        $host = ($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');

        if ($host !== self::EMBY_HOST) {
            return Http::response('Unexpected host '.$host, 599);
        }

        if ($request->header('X-Emby-Token') === []) {
            return Http::response('Access token is required.', 401);
        }

        $method = $request->method();
        $path = $parts['path'] ?? '/';
        $pattern = preg_replace('#^/Users/(?!New$)[^/]+#', '/Users/{id}', preg_replace('#^/Sessions/[^/]+#', '/Sessions/{id}', $path) ?? $path) ?? $path;

        foreach (["{$method} {$path}", "{$method} {$pattern}"] as $key) {
            if (! isset($this->embyFailures[$key])) {
                continue;
            }

            $status = $this->embyFailures[$key];

            // A list fails once per entry, then the call works again.
            if (is_array($status)) {
                $next = array_shift($status);
                $this->embyFailures[$key] = $status;

                if ($status === []) {
                    unset($this->embyFailures[$key]);
                }

                return Http::response('Fake failure', (int) $next);
            }

            return Http::response('Fake failure', $status);
        }

        if ($method === 'GET' && $path === '/System/Info') {
            return Http::response(['ServerName' => 'Test Emby', 'Version' => '4.8.10.0', 'Id' => 'server-id']);
        }

        if ($method === 'GET' && $path === '/Users') {
            return Http::response(array_values($this->embyUsers));
        }

        if ($method === 'POST' && $path === '/Users/New') {
            $name = (string) ($request->data()['Name'] ?? '');

            if ($this->embyUserNamed($name) !== null) {
                return Http::response("A user with the name '{$name}' already exists.", 400);
            }

            $user = $this->addEmbyUser($name);

            return Http::response($user);
        }

        if (preg_match('#^/Users/([^/]+)/Images/Primary$#', $path, $matches) === 1) {
            return $this->embyImage($request, $matches[1]);
        }

        if (preg_match('#^/Users/([^/]+)(?:/(Policy|Configuration|Password))?$#', $path, $matches) === 1) {
            $id = $matches[1];
            $sub = $matches[2] ?? null;

            // Like the real server: an id that is no GUID is an error, not a 404.
            if (preg_match('/^[0-9a-f]{32}$/i', $id) !== 1) {
                return Http::response('Unrecognized Guid format.', 500);
            }

            if (! isset($this->embyUsers[$id])) {
                return Http::response('User not found', 404);
            }

            return match (true) {
                $method === 'GET' && $sub === null => Http::response($this->embyUsers[$id]),
                $method === 'DELETE' && $sub === null => $this->embyDelete($id),
                $method === 'POST' && $sub === 'Policy' => $this->embySet($id, 'Policy', $request->data()),
                $method === 'POST' && $sub === 'Configuration' => $this->embySet($id, 'Configuration', $request->data()),
                $method === 'POST' && $sub === 'Password' => $this->embySet($id, 'HasPassword', true),
                default => Http::response('Not found', 404),
            };
        }

        if ($method === 'GET' && $path === '/Sessions') {
            return Http::response($this->embySessions);
        }

        if ($method === 'POST' && preg_match('#^/Sessions/[^/]+/Playing/Stop$#', $path) === 1) {
            return Http::response('', 204);
        }

        return Http::response('Not found', 404);
    }

    private function embyImage(Request $request, string $id): PromiseInterface
    {
        if (! isset($this->embyUsers[$id])) {
            return Http::response('User not found', 404);
        }

        return match ($request->method()) {
            'GET' => isset($this->embyImages[$id]) ? Http::response($this->embyImages[$id], 200, ['Content-Type' => 'image/jpeg']) : Http::response('Not found', 404),
            'POST' => $this->embyStoreImage($request, $id),
            'DELETE' => $this->embyDeleteImage($id),
            default => Http::response('Not found', 404),
        };
    }

    private function embyStoreImage(Request $request, string $id): PromiseInterface
    {
        $bytes = base64_decode($request->body(), true);

        if ($bytes === false || ! in_array($request->header('Content-Type'), [['image/jpeg'], ['image/png']], true)) {
            return Http::response('Bad image', 400);
        }

        $this->embyImages[$id] = $bytes;

        return Http::response('', 204);
    }

    private function embyDeleteImage(string $id): PromiseInterface
    {
        if (! isset($this->embyImages[$id])) {
            return Http::response('Not found', 404);
        }

        unset($this->embyImages[$id]);

        return Http::response('', 204);
    }

    private function embyDelete(string $id): PromiseInterface
    {
        unset($this->embyUsers[$id]);

        return Http::response('', 204);
    }

    private function embySet(string $id, string $field, mixed $value): PromiseInterface
    {
        $this->embyUsers[$id][$field] = $value;

        return Http::response('', 204);
    }
}
