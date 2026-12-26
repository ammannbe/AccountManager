<?php

namespace App\Filament\Resources\QuittoInvoices;

use App\Auth\Permissions;
use App\Billing\Money;
use App\Enums\QuittoInvoiceState;
use App\Filament\Resources\QuittoInvoices\Pages\ListQuittoInvoices;
use App\Models\QuittoInvoice;
use App\Quitto\Quitto;
use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Invoices of linked users written in Quitto (local copies, read-only; docs/QUITTO.md). Opens with
 * the unpaid ones; suspending stays manual on the user page.
 */
class QuittoInvoiceResource extends Resource
{
    protected static ?string $model = QuittoInvoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?int $navigationSort = 3;

    public static function getModelLabel(): string
    {
        return __('Quitto invoice');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Quitto invoices');
    }

    /**
     * Admins only; hidden (navigation and pages) unless QUITTO_ENABLED and a token are set.
     */
    public static function canAccess(): bool
    {
        return Permissions::isAdmin() && app(Quitto::class)->enabled() && parent::canAccess();
    }

    public static function getNavigationBadge(): ?string
    {
        $count = QuittoInvoice::query()->overdue()->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'danger';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user'))
            ->defaultSort('due_at')
            ->columns([
                TextColumn::make('number')->label(__('Number'))->searchable()->sortable(),
                TextColumn::make('title')->label(__('Title'))->searchable()->limit(40)->placeholder('–'),
                TextColumn::make('user.name')
                    ->label(__('User'))
                    ->description(fn (QuittoInvoice $record): ?string => $record->user?->email)
                    ->searchable(['name', 'email']),
                TextColumn::make('total_cents')->label(__('Total'))->state(fn (QuittoInvoice $record): string => Money::format($record->total_cents, $record->currency))->alignEnd(),
                TextColumn::make('state')->label(__('Status'))->badge()->state(fn (QuittoInvoice $record): QuittoInvoiceState => $record->state()),
                TextColumn::make('sent_at')->label(__('Sent'))->date('d.m.Y')->sortable()->placeholder('–'),
                TextColumn::make('due_at')->label(__('Payable by'))->date('d.m.Y')->sortable()->placeholder('–'),
                TextColumn::make('paid_at')->label(__('Paid on'))->date('d.m.Y')->sortable()->placeholder('–')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('state')
                    ->label(__('Status'))
                    ->options([
                        'unpaid' => __('Open (incl. overdue)'),
                        QuittoInvoiceState::Overdue->value => __('Overdue'),
                        QuittoInvoiceState::Paid->value => __('Paid'),
                        QuittoInvoiceState::Draft->value => __('Draft'),
                    ])
                    ->default('unpaid')
                    ->query(function (Builder $query, array $data): Builder {
                        /** @var Builder<QuittoInvoice> $query */
                        $value = (string) ($data['value'] ?? '');

                        if ($value === 'unpaid') {
                            return $query->unpaid();
                        }

                        $state = QuittoInvoiceState::tryFrom($value);

                        return $state !== null ? $query->inState($state) : $query;
                    }),
            ])
            ->recordActions([
                QuittoActions::openUser(),
                ActionGroup::make([QuittoActions::pdf()]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQuittoInvoices::route('/'),
        ];
    }
}
