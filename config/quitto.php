<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Quitto (external invoicing)
    |--------------------------------------------------------------------------
    |
    | Invoices written in Quitto (https://quitto.ch) for users linked to a Quitto customer: shown
    | in the portal (PDF through the account portal) and on the user page, kept up to date by
    | webhooks and an hourly sync. Independent of the own invoices (BILLING_ENABLED). Setup:
    | docs/QUITTO.md.
    |
    */

    'enabled' => (bool) env('QUITTO_ENABLED', false),

    // Base URL of Quitto, without /api/v1.
    'url' => rtrim((string) env('QUITTO_URL', 'https://app.quitto.ch'), '/'),

    // Personal access token (Profile → API) with customers:read, customers:write and invoices:read.
    'token' => env('QUITTO_TOKEN'),

    // Signing secret of the webhook (Profile → API, whsec_…); without it the webhook answers 404.
    'webhook_secret' => env('QUITTO_WEBHOOK_SECRET'),

    // external_ref of the Quitto customer: this prefix and the user's id (e.g. konto-42), unique
    // per Quitto user. Change it only before the first link.
    'external_ref_prefix' => env('QUITTO_EXTERNAL_REF_PREFIX', 'konto-'),

    'timeout' => (int) env('QUITTO_TIMEOUT', 15),

];
