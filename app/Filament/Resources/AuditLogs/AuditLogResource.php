<?php

namespace App\Filament\Resources\AuditLogs;

use App\Audit\Audit;
use App\Enums\AuditAction;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Filament\Resources\Users\UserResource;
use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only audit log of the person area (App\Audit\Audit), admins only; audit:prune keeps 24 months.
 */
class AuditLogResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = AuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?int $navigationSort = 11;

    public static function getModelLabel(): string
    {
        return __('Audit entry');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Audit log');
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
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['actor', 'subject']))
            ->defaultSort('id', 'desc')
            ->description(__('Changes of admins and moderators in the person area; entries older than :months months are deleted.', ['months' => Audit::RETENTION_MONTHS]))
            ->columns([
                TextColumn::make('created_at')->label(__('Time'))->dateTime()->sortable(),
                TextColumn::make('actor.name')->label(__('By'))->placeholder(__('System')),
                TextColumn::make('action')->label(__('Action'))->badge(),
                TextColumn::make('subject')
                    ->label(__('Concerns'))
                    ->state(fn (AuditLog $record): ?string => self::subjectLabel($record))
                    ->url(fn (AuditLog $record): ?string => $record->subject instanceof User ? UserResource::getUrl('edit', ['record' => $record->subject]) : null)
                    ->placeholder('–'),
                TextColumn::make('context')
                    ->label(__('Details'))
                    ->state(fn (AuditLog $record): ?string => self::contextLabel($record))
                    ->wrap()
                    ->placeholder('–'),
            ])
            ->filters([
                SelectFilter::make('actor')->label(__('By'))->relationship('actor', 'name')->searchable()->preload(),
                SelectFilter::make('action')->label(__('Action'))->options(AuditAction::class),
            ]);
    }

    private static function subjectLabel(AuditLog $record): ?string
    {
        $subject = $record->subject;

        return match (true) {
            $subject instanceof User => $subject->name,
            $subject instanceof ServiceUser => $subject->label(),
            $subject instanceof ServiceAccount => "{$subject->user->name} · {$subject->service->name}",
            $subject instanceof Service => $subject->name,
            $subject instanceof AccountInvitation => (string) __('Invitation #:id', ['id' => $subject->id]),
            $record->subject_id !== null => class_basename((string) $record->subject_type).' #'.$record->subject_id,
            default => null,
        };
    }

    private static function contextLabel(AuditLog $record): ?string
    {
        if ($record->context === null) {
            return null;
        }

        return collect($record->context)
            ->map(fn (mixed $value, string $key): string => $key.': '.match (true) {
                is_bool($value) => (string) ($value ? __('Yes') : __('No')),
                $value === null => '–',
                is_scalar($value) => (string) $value,
                default => (string) json_encode($value),
            })
            ->implode(', ');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAuditLogs::route('/'),
        ];
    }
}
