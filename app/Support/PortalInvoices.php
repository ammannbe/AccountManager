<?php

namespace App\Support;

use App\Billing\BillingConfig;
use App\Models\User;
use App\Quitto\Quitto;

/**
 * Which invoices the portal shows a user: the own ones (BILLING_ENABLED, KONZEPT 5.4) and those
 * from Quitto (QUITTO_ENABLED and linked, docs/QUITTO.md), each independent of the other.
 */
class PortalInvoices
{
    public function __construct(private BillingConfig $billing, private Quitto $quitto) {}

    /**
     * Own invoices: billing is on, or the user has issued ones (never with BILLING_ENABLED=false).
     */
    public function own(User $user): bool
    {
        return $this->billing->available() && ($this->billing->enabled() || $user->invoices()->issued()->exists());
    }

    public function quitto(User $user): bool
    {
        return $this->quitto->visibleFor($user);
    }

    /**
     * The invoices tab.
     */
    public function tab(User $user): bool
    {
        return $this->own($user) || $this->quitto($user);
    }

    /**
     * The invoices page answers (also without invoices while billing is available).
     */
    public function page(User $user): bool
    {
        return $this->billing->available() || $this->quitto($user);
    }
}
