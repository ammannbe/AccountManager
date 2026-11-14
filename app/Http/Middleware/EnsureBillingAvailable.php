<?php

namespace App\Http\Middleware;

use App\Billing\BillingConfig;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Invoice pages and the billing address answer 404 when billing is switched off (BILLING_ENABLED=false).
 */
class EnsureBillingAvailable
{
    public function __construct(private BillingConfig $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->config->available(), 404);

        return $next($request);
    }
}
