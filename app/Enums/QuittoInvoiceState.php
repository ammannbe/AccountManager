<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * State of a Quitto invoice as shown here: Quitto only knows created, sent and paid; overdue is a
 * sent invoice past its due date.
 */
enum QuittoInvoiceState: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Open = 'open';
    case Overdue = 'overdue';
    case Paid = 'paid';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Open => __('Open'),
            self::Overdue => __('Overdue'),
            self::Paid => __('Paid'),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Open => 'info',
            self::Overdue => 'danger',
            self::Paid => 'success',
        };
    }

    public function isUnpaid(): bool
    {
        return $this === self::Open || $this === self::Overdue;
    }
}
