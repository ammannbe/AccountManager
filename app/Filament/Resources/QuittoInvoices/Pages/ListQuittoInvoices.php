<?php

namespace App\Filament\Resources\QuittoInvoices\Pages;

use App\Filament\Resources\QuittoInvoices\QuittoInvoiceResource;
use App\Quitto\QuittoException;
use App\Quitto\QuittoSync;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListQuittoInvoices extends ListRecords
{
    protected static string $resource = QuittoInvoiceResource::class;

    public function getSubheading(): ?string
    {
        return __('Copies of the Quitto invoices of linked users, updated by webhooks and every hour. Overdue: sent and past the due date, not paid. Suspending stays manual on the user page.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync')
                ->label(__('Sync now'))
                ->icon('heroicon-o-arrow-path')
                ->action(function (): void {
                    try {
                        $result = app(QuittoSync::class)->run(full: true);
                    } catch (QuittoException $exception) {
                        Notification::make()->title(__('Loading the invoices failed'))->body($exception->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title(__(':count invoice(s) loaded from Quitto.', ['count' => $result['stored']]))->success()->send();
                }),
        ];
    }
}
