<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Auth\Permissions;
use App\Billing\BillingAddress;
use App\Billing\BillingConfig;
use App\Entitlements\Entitlements;
use App\Enums\LoginState;
use App\Enums\ModeratorLevel;
use App\Models\User;
use App\Rules\QrBillText;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                // Optional: without an address the person is only listed (no login, no identity, no mail).
                TextInput::make('email')
                    ->label(__('Email'))
                    ->email()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    // Admins need an address (emergency login); an address is never removed here.
                    ->required(fn (Get $get, ?User $record): bool => (bool) $get('is_admin') || $record?->hasEmail() === true)
                    // A listed person gets an address only through «Add email address» (confirmed by mail);
                    // moderators change addresses only that way.
                    ->disabled(fn (?User $record): bool => $record !== null && (! $record->hasEmail() || ! Permissions::isAdmin()))
                    ->helperText(fn (?User $record): ?string => match (true) {
                        $record === null => (string) __('Optional. Without an address the person is only listed: no login, only services without an email requirement. Admins need one.'),
                        ! $record->hasEmail() => (string) __('Listed only, no login. «Add email address» sends the person a link to confirm one.'),
                        default => null,
                    }),
                TextEntry::make('login_state')
                    ->label(__('Login'))
                    ->visibleOn('edit')
                    ->state(fn (?User $record): ?LoginState => $record?->loginState())
                    ->badge()
                    ->helperText(fn (?User $record): ?string => self::loginHint($record)),
                TextInput::make('oidc_sub')
                    ->label(__('Identity provider ID'))
                    ->visible(fn (): bool => Permissions::isAdmin())
                    ->helperText(__('Set by the registration or the import; only change it by hand in the reduced mode.'))
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                // Roles: only admins see and change them (User::guardRoles() refuses everybody else).
                Toggle::make('is_admin')
                    ->label(__('Admin'))
                    ->visible(fn (): bool => Permissions::isAdmin())
                    ->helperText(__('Admins may do everything; an admin is never a moderator.'))
                    ->live()
                    ->rule(fn (Get $get, ?User $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                        if ($value && blank($get('email'))) {
                            $fail(__('Admins need an email address.'));
                        }

                        if (! $value && $record !== null && Permissions::isLastAdmin($record)) {
                            $fail(__('The last admin cannot be removed.'));
                        }
                    }),
                Select::make('moderator_level')
                    ->label(__('Moderator level'))
                    ->options(ModeratorLevel::class)
                    ->placeholder(__('No moderator'))
                    ->visible(fn (): bool => Permissions::isAdmin())
                    ->disabled(fn (Get $get): bool => (bool) $get('is_admin'))
                    ->helperText(fn (Get $get): string => (bool) $get('is_admin')
                        ? (string) __('Admins may do everything; the level does not apply.')
                        : self::levelHelp())
                    ->rule(fn (Get $get, ?User $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                        if (blank($value)) {
                            return;
                        }

                        // Admins win (UserRoles drops the level), so only moderators are checked.
                        if (! (bool) $get('is_admin') && ($record === null || ! $record->canUseEmailServices())) {
                            $fail(__('Moderators need a confirmed email address or a login.'));
                        }
                    }),
                Section::make(__('Billing address'))
                    ->description(__('For the invoices and the payment slip; the user can also change it in the profile.'))
                    ->visible(fn (): bool => Permissions::isAdmin() && app(BillingConfig::class)->available())
                    ->columns(2)
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema([
                        TextInput::make('billing_name')->label(__('Name or company'))->helperText(__('Empty: the name above.'))->maxLength(70)->rules([new QrBillText]),
                        TextInput::make('billing_street')->label(__('Street and number'))->maxLength(70)->rules([new QrBillText]),
                        TextInput::make('billing_postal_code')->label(__('Postal code'))->maxLength(16)->requiredWith('billing_street,billing_city')->rules([new QrBillText]),
                        TextInput::make('billing_city')->label(__('City'))->maxLength(35)->requiredWith('billing_street,billing_postal_code')->rules([new QrBillText]),
                        Select::make('billing_country')
                            ->label(__('Country'))
                            ->options(fn (): array => BillingAddress::countries())
                            ->searchable()
                            ->requiredWith('billing_postal_code,billing_city'),
                    ]),
                Section::make(__('Effective entitlements'))
                    ->description(__('What the apps get: features of active plans and direct grants, only while the account at the service is active.'))
                    ->visible(fn (string $operation): bool => $operation === 'edit' && Permissions::isAdmin())
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('entitlements')
                            ->hiddenLabel()
                            ->listWithLineBreaks()
                            ->bulleted()
                            ->placeholder(__('No services yet.'))
                            ->state(fn (?User $record): array => $record ? self::entitlements($record) : []),
                    ]),
            ]);
    }

    /**
     * What each level may do (cumulative), for the admins choosing one.
     */
    private static function levelHelp(): string
    {
        return implode(' ', array_map(fn (ModeratorLevel $level): string => $level->getDescription(), ModeratorLevel::cases()));
    }

    private static function loginHint(?User $record): ?string
    {
        return match ($record?->loginState()) {
            LoginState::Listed => (string) __('No login, only services without an email requirement.'),
            LoginState::Pending => (string) __('Waiting for the confirmation of :email (until :date).', [
                'email' => $record->pendingEmailRegistration()?->email,
                'date' => $record->pendingEmailRegistration()?->expires_at->isoFormat('L'),
            ]),
            default => null,
        };
    }

    /**
     * One line per service with an account: status, admin flag and features.
     *
     * @return list<string>
     */
    private static function entitlements(User $user): array
    {
        $entitlements = app(Entitlements::class);
        $lines = [];

        foreach ($user->serviceAccounts()->with('service')->get() as $account) {
            $snapshot = $entitlements->compute($user, $account->service, $account);
            $parts = [$account->status->getLabel()];

            if ($snapshot['admin']) {
                $parts[] = __('Admin');
            }

            $features = $snapshot['features'] === [] ? __('no features') : implode(', ', $snapshot['features']);
            $lines[] = "{$account->service->name} (".implode(', ', $parts)."): {$features}";
        }

        return $lines;
    }
}
