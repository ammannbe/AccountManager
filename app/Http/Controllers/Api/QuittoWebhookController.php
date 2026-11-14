<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Quitto\Quitto;
use App\Quitto\QuittoSync;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Webhooks of Quitto (docs/QUITTO.md): invoice.sent, invoice.paid, invoice.updated and ping.
 * Signature: X-Quitto-Signature = "sha256=" + HMAC-SHA256 of "{X-Quitto-Timestamp}.{raw body}" with
 * QUITTO_WEBHOOK_SECRET, at most 5 minutes old. Retries reuse X-Quitto-Delivery and are answered
 * without processing them again.
 */
class QuittoWebhookController extends Controller
{
    public const TOLERANCE_SECONDS = 300;

    public function __invoke(Request $request, Quitto $quitto, QuittoSync $sync): JsonResponse
    {
        $secret = $quitto->webhookSecret();
        abort_if($secret === null, 404);

        $body = $request->getContent();

        if (! self::verify($secret, (string) $request->header('X-Quitto-Timestamp'), (string) $request->header('X-Quitto-Signature'), $body)) {
            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        try {
            $event = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['message' => 'Invalid JSON.'], 400);
        }

        $deliveryId = (string) ($request->header('X-Quitto-Delivery') ?: (is_array($event) ? ($event['id'] ?? '') : ''));
        $name = is_array($event) ? (string) ($event['event'] ?? $request->header('X-Quitto-Event')) : '';

        if (! is_array($event) || $deliveryId === '' || mb_strlen($deliveryId) > 100 || $name === '' || mb_strlen($name) > 50) {
            return response()->json(['message' => 'Invalid event.'], 400);
        }

        if ($name === 'ping') {
            return response()->json(['status' => 'ok']);
        }

        $data = $event['data'] ?? null;
        $isInvoiceEvent = in_array($name, ['invoice.sent', 'invoice.paid', 'invoice.updated'], true);

        if ($isInvoiceEvent && (! is_array($data) || (int) ($data['id'] ?? 0) <= 0)) {
            return response()->json(['message' => 'Invalid event.'], 400);
        }

        try {
            // Recorded together with the change: a failure rolls both back, so Quitto's retry is processed.
            return DB::transaction(function () use ($deliveryId, $name, $data, $isInvoiceEvent, $sync): JsonResponse {
                if (DB::table('quitto_webhook_deliveries')->where('delivery_id', $deliveryId)->exists()) {
                    return response()->json(['status' => 'duplicate']);
                }

                /** @var array<string, mixed>|null $data */
                $known = $isInvoiceEvent && $data !== null
                    && (int) data_get($data, 'customer.id', 0) > 0
                    && User::query()->where('quitto_customer_id', (int) data_get($data, 'customer.id'))->exists();

                if ($known && $data !== null) {
                    $sync->store($data);
                }

                DB::table('quitto_webhook_deliveries')->insert([
                    'delivery_id' => $deliveryId,
                    'event' => $name,
                    'quitto_invoice_id' => $isInvoiceEvent && $data !== null ? (int) $data['id'] : null,
                    'result' => $known ? 'processed' : 'ignored',
                    'created_at' => now(),
                ]);

                // Unknown customers and events: accepted, so Quitto does not retry, but nothing changed.
                return $known ? response()->json(['status' => 'processed']) : response()->json(['status' => 'ignored'], 202);
            });
        } catch (UniqueConstraintViolationException) {
            // The same delivery at the same time: the other request processes it.
            return response()->json(['status' => 'duplicate']);
        }
    }

    /**
     * Constant-time check of the signature and the age of the timestamp.
     */
    public static function verify(string $secret, string $timestamp, string $signature, string $body): bool
    {
        if (! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret), $signature);
    }
}
