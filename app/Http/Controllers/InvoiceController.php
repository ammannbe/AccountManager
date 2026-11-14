<?php

namespace App\Http\Controllers;

use App\Billing\BillingConfig;
use App\Billing\InvoicePdf;
use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\User;
use App\Support\PortalInvoices;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The user's own invoices and those from Quitto in the portal. Other users' invoices and drafts
 * answer 404; the page itself only exists with billing available or a linked Quitto customer.
 */
class InvoiceController extends Controller
{
    public function index(Request $request, PortalInvoices $sections, BillingConfig $billing): View
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($sections->page($user), 404);

        $quitto = $sections->quitto($user);
        // Without Quitto the page keeps showing the own section, also while it is empty.
        $own = $billing->available() && ($sections->own($user) || ! $quitto);

        return view('invoices.index', [
            'showOwn' => $own,
            'showQuitto' => $quitto,
            'invoices' => $own ? $user->invoices()->issued()->orderByDesc('issued_at')->orderByDesc('id')->get() : collect(),
            'quittoInvoices' => $quitto ? $user->quittoInvoices()->issued()->orderByDesc('sent_at')->orderByDesc('quitto_id')->get() : collect(),
        ]);
    }

    public function download(Request $request, Invoice $invoice, InvoicePdf $pdf): StreamedResponse
    {
        abort_unless($invoice->user_id === $request->user()?->getKey() && $invoice->status !== InvoiceStatus::Draft, 404);

        return $pdf->download($invoice);
    }
}
