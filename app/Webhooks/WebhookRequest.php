<?php

namespace App\Webhooks;

use App\Models\Service;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The one HTTP call to an app's webhook URL: signed body (WebhookSignature), event headers,
 * 10 s timeout, no redirects, no retries. Used by the queued DeliverWebhook and by the synchronous
 * calls (AppUserDeletion).
 */
class WebhookRequest
{
    public const TIMEOUT = 10;

    public const CONNECT_TIMEOUT = 5;

    /**
     * @throws ConnectionException on timeouts and connection errors
     */
    public static function post(Service $service, string $event, string $eventId, string $payload): Response
    {
        $timestamp = time();

        return Http::timeout(self::TIMEOUT)
            ->connectTimeout(self::CONNECT_TIMEOUT)
            ->withoutRedirecting()
            ->withUserAgent('AccountManager-Webhooks')
            ->withHeaders([
                WebhookSignature::EVENT_HEADER => $event,
                WebhookSignature::EVENT_ID_HEADER => $eventId,
                WebhookSignature::TIMESTAMP_HEADER => (string) $timestamp,
                WebhookSignature::SIGNATURE_HEADER => WebhookSignature::sign((string) $service->secret, $timestamp, $payload),
            ])
            ->withBody($payload, 'application/json')
            ->post((string) $service->webhook_url);
    }
}
