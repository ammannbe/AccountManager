<?php

namespace App\Quitto;

use App\Models\QuittoInvoice;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The PDF of a Quitto invoice, streamed from the Quitto API through this server: the browser
 * never sees the token or Quitto's URL.
 */
class QuittoPdf
{
    public function __construct(private QuittoClient $client) {}

    /**
     * Null if Quitto no longer has the invoice.
     *
     * @throws QuittoException when Quitto is not reachable or rejects the request
     */
    public function download(QuittoInvoice $invoice): ?StreamedResponse
    {
        $stream = $this->client->pdf($invoice->quitto_id);

        if ($stream === null) {
            return null;
        }

        return response()->streamDownload(function () use ($stream): void {
            while (! $stream->eof()) {
                echo $stream->read(8192);
            }

            $stream->close();
        }, $invoice->fileName(), [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
