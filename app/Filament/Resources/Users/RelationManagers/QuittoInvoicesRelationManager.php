<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Auth\Permissions;
use App\Billing\Money;
use App\Enums\QuittoInvoiceState;
use App\Filament\Resources\QuittoInvoices\QuittoActions;
use App\Models\QuittoInvoice;
use App\Models\User;
use App\Quitto\Quitto;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The user's Quitto invoices (local copies, read-only; docs/QUITTO.md).
 */
class QuittoInvoicesRelationManager extends RelationManager
{
    protected static string $relationship = 'quittoInvoices';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Permissions::isAdmin()
            && app(Quitto::class)->enabled()
            && $ownerRecord instanceof User
            && ($ownerRecord->quitto_customer_id !== null || $ownerRecord->quittoInvoices()->exists())
            && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Quitto invoices');
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        if (! $ownerRecord instanceof User) {
            return null;
        }

        $overdue = $ownerRecord->quittoInvoices()->overdue()->count();

        return $overdue > 0 ? (string) __(':count overdue', ['count' => $overdue]) : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return 'danger';
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('Quitto invoices'))
            ->description(fn (): string => self::summary($this->getOwnerRecord()))
            ->defaultSort('quitto_id', 'desc')
            ->columns([
                TextColumn::make('number')->label(__('Number')),
                TextColumn::make('title')->label(__('Title'))->limit(40)->placeholder('–'),
                TextColumn::make('total_cents')->label(__('Total'))->state(fn (QuittoInvoice $record): string => Money::format($record->total_cents, $record->currency))->alignEnd(),
                TextColumn::make('state')->label(__('Status'))->badge()->state(fn (QuittoInvoice $record): QuittoInvoiceState => $record->state()),
                TextColumn::make('sent_at')->label(__('Sent'))->date('d.m.Y')->placeholder('–'),
                TextColumn::make('due_at')->label(__('Payable by'))->date('d.m.Y')->placeholder('–'),
                TextColumn::make('paid_at')->label(__('Paid on'))->date('d.m.Y')->placeholder('–'),
            ])
            ->recordActions([
                QuittoActions::pdf(),
            ]);
    }

    /**
     * Customer, open amount per currency and overdue invoices.
     */
    public static function summary(Model $user): string
    {
        if (! $user instanceof User) {
            return '';
        }

        $parts = [$user->quitto_customer_id !== null
            ? __('Quitto customer :id', ['id' => $user->quitto_customer_id])
            : __('Not linked to Quitto')];

        $open = self::openTotals($user);
        $parts[] = $open === '' ? __('nothing open') : __('open: :amount', ['amount' => $open]);

        $overdue = $user->quittoInvoices()->overdue()->count();

        if ($overdue > 0) {
            $parts[] = __(':count overdue, suspending stays manual (accounts and plans above)', ['count' => $overdue]);
        }

        return implode(' · ', $parts);
    }

    /**
     * Sum of the unpaid invoices per currency, e.g. "CHF 1'081.00".
     */
    public static function openTotals(User $user): string
    {
        return $user->quittoInvoices()->unpaid()
            ->selectRaw('currency, SUM(total_cents) as total')
            ->groupBy('currency')
            ->orderBy('currency')
            ->toBase()
            ->get()
            ->map(fn (object $row): string => Money::format((int) $row->total, (string) $row->currency))
            ->implode(', ');
    }
}
