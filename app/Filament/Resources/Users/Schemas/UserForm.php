<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Billing\BillingAddress;
use App\Billing\BillingConfig;
use App\Entitlements\Entitlements;
use App\Enums\LoginState;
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
                    // A listed person gets an address only through «Add email address» (confirmed by mail).
                    ->disabled(fn (?User $record): bool => $record !== null && ! $record->hasEmail())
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
                    ->helperText(__('Set by the registration or the import; only change it by hand in the reduced mode.'))
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Toggle::make('is_admin')
                    ->label(__('Admin'))
                    ->live()
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if ($value && blank($get('email'))) {
                            $fail(__('Admins need an email address.'));
                        }
                    }),
                Section::make(__('Billing address'))
                    ->description(__('For the invoices and the payment slip; the user can also change it in the profile.'))
                    ->visible(fn (): bool => app(BillingConfig::class)->available())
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
                    ->visibleOn('edit')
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
