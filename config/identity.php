<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Identity provider (admin API)
    |--------------------------------------------------------------------------
    |
    | "pocket-id": users and groups are created and synced through the Pocket ID
    | API. "manual": reduced mode, the admin manages users and groups in the
    | provider by hand (any OIDC provider; login, services, subscriptions and
    | households keep working).
    |
    */

    'driver' => env('IDENTITY_DRIVER', 'manual'),

    // Page of the provider where users manage their passkeys (linked in the portal and the profile).
    'account_url' => env('IDENTITY_ACCOUNT_URL') ?: (env('IDENTITY_DRIVER') === 'pocket-id' && env('AUTH_OIDC_ISSUER')
        ? rtrim((string) env('AUTH_OIDC_ISSUER'), '/').'/settings/account'
        : null),

    // Admin UI of the provider as opened in the browser, linked in the panel (only with pocket-id,
    // App\Identity\AdminUrl). Empty: the users page on the origin of account_url (POCKET_ID_URL may
    // be an internal URL the browser cannot reach).
    'admin_url' => env('IDENTITY_ADMIN_URL'),

    'pocket_id' => [
        // Base URL of the API as reached from this server (e.g. https://login.example.com).
        'url' => rtrim((string) env('POCKET_ID_URL', env('AUTH_OIDC_ISSUER', '')), '/'),
        // API key of an admin (Pocket ID: Administration → API Keys).
        'api_key' => env('POCKET_ID_API_KEY'),
        // Lifetime of the login code mailed after a registration (Go duration, e.g. 1h).
        'login_code_ttl' => env('POCKET_ID_LOGIN_CODE_TTL', '1h'),
        'timeout' => (int) env('POCKET_ID_TIMEOUT', 15),
        // Pocket ID API generation: auto (probes /api/admin/users once: v3, otherwise v2), v2 (/api/users) or v3 (/api/admin/users).
        'api_version' => env('POCKET_ID_API_VERSION', 'auto'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Usernames (App\Accounts\UsernameGenerator, App\Rules\UsernameRules)
    |--------------------------------------------------------------------------
    |
    | Format "vorname.nachname", lower case ASCII. Sent to the identity provider
    | as its username; apps must never key on it (they link by sub or a verified
    | address). Pocket ID allows at most 50 characters.
    |
    */

    'usernames' => [
        'min' => 3,
        'max' => 50,
        'reserved' => [
            'admin', 'administrator', 'root', 'support', 'postmaster', 'abuse', 'noreply', 'no-reply',
            'hostmaster', 'webmaster', 'system', 'konto', 'moderator', 'api', 'www', 'mail',
        ],
    ],

];
