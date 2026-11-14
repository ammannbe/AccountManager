<?php

namespace App\Filament\Resources\Announcements\RelationManagers;

use App\Models\Announcement;
use App\Models\AnnouncementDelivery;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Delivery log: the counts the apps reported for email and push (they send these themselves).
 */
class DeliveriesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliveries';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Delivery log');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Announcement;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->emptyStateHeading(__('No deliveries reported yet'))
            ->emptyStateDescription(__('The apps report how many emails and push notifications they sent.'))
            ->columns([
                TextColumn::make('service.name')->label(__('Service')),
                TextColumn::make('channel')->label(__('Channel'))->badge(),
                TextColumn::make('batch')->label(__('Batch'))->placeholder('–')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sent')->label(__('Sent'))->numeric()->summarize(Sum::make()->label(__('Total'))),
                TextColumn::make('failed')
                    ->label(__('Failed'))
                    ->numeric()
                    ->color(fn (AnnouncementDelivery $record): ?string => $record->failed > 0 ? 'danger' : null)
                    ->summarize(Sum::make()->label(__('Total'))),
                TextColumn::make('updated_at')->label(__('Reported'))->dateTime('d.m.Y H:i'),
            ])
            ->filters([
                SelectFilter::make('service')->label(__('Service'))->relationship('service', 'name'),
            ]);
    }
}
