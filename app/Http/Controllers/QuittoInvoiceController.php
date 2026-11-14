<?php

namespace App\Http\Controllers;

use App\Models\QuittoInvoice;
use App\Quitto\Quitto;
use App\Quitto\QuittoException;
use App\Quitto\QuittoPdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * PDF of a Quitto invoice in the portal, proxied through this server. Only the linked owner gets
 * it, and only for sent or paid invoices; everything else answers 404.
 */
class QuittoInvoiceController extends Controller
{
    public function download(Request $request, QuittoInvoice $quittoInvoice, Quitto $quitto, QuittoPdf $pdf): StreamedResponse|RedirectResponse
    {
        $user = $request->user();

        abort_unless(
            $quitto->visibleFor($user)
            && $quittoInvoice->user_id === $user?->getKey()
            && $quittoInvoice->quitto_customer_id === $user->quitto_customer_id
            && in_array($quittoInvoice->status, [QuittoInvoice::STATUS_SENT, QuittoInvoice::STATUS_PAID], true),
            404,
        );

        try {
            $response = $pdf->download($quittoInvoice);
        } catch (QuittoException $exception) {
            Log::warning('Quitto PDF download failed', ['quitto_invoice' => $quittoInvoice->quitto_id, 'status' => $exception->status]);

            return redirect()->route('invoices.index')->withErrors(['pdf' => __('The PDF is not available right now. Please try again later.')]);
        }

        abort_if($response === null, 404);

        return $response;
    }
}
