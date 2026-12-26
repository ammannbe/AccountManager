<?php

namespace App\Filament\Resources\AccountInvitations;

use App\Auth\Permissions;
use App\Filament\Resources\AccountInvitations\Pages\ListAccountInvitations;
use App\Models\AccountInvitation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * «Invitations»: every moderator level and the admins (AccountInvitationPolicy). Level 1 sees only
 * the own invitations (the query is limited, so crafted calls on others find nothing), level 2 and 3
 * all; acting stays with the creator and the admins. Created and changed only through
 * App\Accounts\Invitations (abilities checked there again, audit entries).
 */
class AccountInvitationResource extends Resource
{
    protected static ?string $model = AccountInvitation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserPlus;

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('Invitation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Invitations');
    }

    public static function getEloquentQuery(): Builder
    {
        return Permissions::visibleInvitations(parent::getEloquentQuery(), Permissions::actor());
    }

    // The header action of the list creates them (the link is shown once in a dialog).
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
        return AccountInvitationsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccountInvitations::route('/'),
        ];
    }
}
