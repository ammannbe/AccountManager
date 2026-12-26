<?php

namespace App\Http\Controllers\Api;

use App\Accounts\PersonRegister;
use App\Enums\LinkSource;
use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\ServiceUser;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The apps report their users (docs/SERVICE-USERS-API.md): full sync, single upserts and deletions,
 * always scoped to the calling service.
 */
class ServiceUserApiController extends Controller
{
    public const MAX_USERS = 5000;

    /**
     * Full sync, optionally in chunks of one sync (same X-Sync-Started-At); only a complete request
     * removes the users not reported since the sync started.
     */
    public function sync(Request $request): JsonResponse
    {
        $service = $this->service($request);

        $request->validate([
            'users' => ['present', 'array', 'list', 'max:'.self::MAX_USERS],
            'complete' => ['sometimes', 'boolean'],
        ]);

        $users = $this->validUsers($request->input('users'));
        $startedAt = $this->syncStartedAt($request);
        $complete = $request->boolean('complete', true);
        $now = now();

        $removed = DB::transaction(function () use ($service, $users, $startedAt, $complete, $now): int {
            foreach (array_chunk($users, 500) as $chunk) {
                $stored = $this->storedLinkSubs($service, array_column($chunk, 'external_id'));

                ServiceUser::query()->upsert(
                    array_map(fn (array $user): array => [...$user, 'service_id' => $service->id, 'synced_at' => $now], $chunk),
                    ['service_id', 'external_id'],
                    ['email', 'name', 'oidc_sub', 'last_login_at', 'external_created_at', 'synced_at'],
                );

                $this->followNewIdentities($service, $chunk, $stored);
            }

            return $complete
                ? ServiceUser::query()->where('service_id', $service->id)->where('synced_at', '<', $startedAt)->delete()
                : 0;
        });

        return response()->json(['upserted' => count($users), 'removed' => $removed]);
    }

    /**
     * One user after a login, registration, profile change or (un)linking.
     */
    public function upsert(Request $request): JsonResponse
    {
        $service = $this->service($request);
        [$user] = $this->validUsers([$request->all()], prefix: false);

        DB::transaction(function () use ($service, $user): void {
            $stored = $this->storedLinkSubs($service, [$user['external_id']]);

            ServiceUser::query()->updateOrCreate(
                ['service_id' => $service->id, 'external_id' => $user['external_id']],
                [...$user, 'synced_at' => now()],
            );

            $this->followNewIdentities($service, [$user], $stored);
        });

        return response()->json(['ok' => true]);
    }

    /**
     * The user was deleted in the app (204 also for unknown ids).
     */
    public function destroy(Request $request, string $id): Response
    {
        ServiceUser::query()->where('service_id', $this->service($request)->id)->where('external_id', $id)->delete();

        return response()->noContent();
    }

    /**
     * The `oidc_sub` before this report of the given users that have a stored link (auto, manual or
     * detached), keyed by external id.
     *
     * @param  list<string>  $externalIds
     * @return array<string, string|null>
     */
    private function storedLinkSubs(Service $service, array $externalIds): array
    {
        /** @var array<string, string|null> */
        return ServiceUser::query()
            ->where('service_id', $service->id)
            ->whereIn('external_id', $externalIds)
            ->where(fn ($query) => $query->whereNotNull('user_id')->orWhere('link_source', LinkSource::Manual))
            ->pluck('oidc_sub', 'external_id')
            ->all();
    }

    /**
     * A newly reported or changed `oidc_sub` beats the stored link (PersonRegister::followIdentity());
     * reports without a new identity keep it.
     *
     * @param  list<array{external_id: string, oidc_sub: string|null}>  $users
     * @param  array<string, string|null>  $stored
     */
    private function followNewIdentities(Service $service, array $users, array $stored): void
    {
        $changed = [];

        foreach ($users as $user) {
            if ($user['oidc_sub'] !== null && array_key_exists($user['external_id'], $stored) && $stored[$user['external_id']] !== $user['oidc_sub']) {
                $changed[] = $user['external_id'];
            }
        }

        if ($changed === []) {
            return;
        }

        $register = app(PersonRegister::class);

        foreach (ServiceUser::query()->where('service_id', $service->id)->whereIn('external_id', $changed)->get() as $serviceUser) {
            $register->followIdentity($serviceUser);
        }
    }

    /**
     * Validates each user on its own (faster than wildcard rules on thousands of items) and maps
     * them to columns.
     *
     * @return list<array{external_id: string, email: string, name: string|null, oidc_sub: string|null, last_login_at: CarbonImmutable|null, external_created_at: CarbonImmutable|null}>
     */
    private function validUsers(mixed $items, bool $prefix = true): array
    {
        $rules = [
            'id' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) && ! is_int($value)) {
                    $fail('The :attribute field must be a string.');
                } elseif (mb_strlen((string) $value) > 100) {
                    $fail('The :attribute field must not be greater than 100 characters.');
                }
            }],
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'oidc_sub' => ['nullable', 'string', 'max:255'],
            'last_login_at' => ['nullable', 'date'],
            'created_at' => ['nullable', 'date'],
        ];

        $users = [];
        $errors = [];
        $seen = [];

        foreach (is_array($items) ? array_values($items) : [] as $index => $item) {
            $key = fn (string $field): string => $prefix ? "users.{$index}.{$field}" : $field;

            if (! is_array($item)) {
                $errors[$prefix ? "users.{$index}" : 'id'][] = 'Each user must be an object.';

                continue;
            }

            $validator = Validator::make($item, $rules);

            if ($validator->fails()) {
                foreach ($validator->errors()->messages() as $field => $messages) {
                    $errors[$key($field)] = $messages;
                }

                continue;
            }

            $id = trim((string) $item['id']);

            if ($id === '') {
                $errors[$key('id')][] = 'The id field is required.';

                continue;
            }

            if (isset($seen[$id])) {
                $errors[$key('id')][] = 'The id field has a duplicate value.';

                continue;
            }

            $seen[$id] = true;
            $users[] = [
                'external_id' => $id,
                'email' => mb_strtolower(trim($item['email'])),
                'name' => filled($item['name'] ?? null) ? trim($item['name']) : null,
                'oidc_sub' => filled($item['oidc_sub'] ?? null) ? trim($item['oidc_sub']) : null,
                'last_login_at' => $this->date($item['last_login_at'] ?? null),
                'external_created_at' => $this->date($item['created_at'] ?? null),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $users;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return filled($value) ? CarbonImmutable::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    /**
     * Start of the sync from X-Sync-Started-At (the first chunk), at most now; without the header now.
     */
    private function syncStartedAt(Request $request): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $header = $request->header('X-Sync-Started-At');

        if (! filled($header)) {
            return $now;
        }

        try {
            $startedAt = CarbonImmutable::parse((string) $header)->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            throw ValidationException::withMessages(['X-Sync-Started-At' => 'The X-Sync-Started-At header must be an ISO 8601 date.']);
        }

        return $startedAt->greaterThan($now) ? $now : $startedAt;
    }

    private function service(Request $request): Service
    {
        /** @var Service $service */
        $service = $request->attributes->get('service');

        return $service;
    }
}
