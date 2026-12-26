<?php

namespace App\Filament\Resources\AccountInvitations;

use App\Accounts\Invitations;
use App\Auth\Permissions;
use App\Enums\InvitationStatus;
use App\Models\AccountInvitation;
use App\Models\Service;
use App\Rules\UsernameRules;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Livewire\Component;

/**
 * The actions of «Invitations». Each one asks its ability in the UI (authorize) and again in
 * App\Accounts\Invitations on the server, which also writes the audit entry.
 */
final class AccountInvitationActions
{
    public static function create(): Action
    {
        return Action::make('createInvitation')
            ->label(__('Create invitation'))
            ->icon(Heroicon::OutlinedPlus)
            ->authorize(fn (): bool => Permissions::actor()?->can(Permissions::INVITE) ?? false)
            ->disabled(fn (): bool => self::blockedReason() !== null)
            ->tooltip(fn (): ?string => self::blockedReason())
            ->modalHeading(__('Create invitation'))
            ->modalDescription(__('The result is a link you send yourself (chat, message). With the email confirmation the invited person enters and confirms an address and the account is set up afterwards; without it (only services that need no address, e.g. Emby) the account is set up right on the invitation page, where the person also sets the service password.'))
            ->modalSubmitActionLabel(__('Create link'))
            ->schema([
                TextInput::make('note')
                    ->label(__('Note'))
                    ->helperText(__('Only for you and the admins, e.g. who the link is for.'))
                    ->maxLength(255),
                Grid::make(2)->schema([
                    TextInput::make('first_name')
                        ->label(__('First name'))
                        ->requiredWith('last_name')
                        ->maxLength(100),
                    TextInput::make('last_name')
                        ->label(__('Last name'))
                        ->requiredWith('first_name')
                        ->maxLength(100),
                ]),
                TextInput::make('email')
                    ->label(__('Email address'))
                    ->helperText(__('Optional: binds the invitation to this address (prefilled, cannot be changed). Without it the invited person enters one.'))
                    ->visible(fn (Get $get): bool => (bool) $get('requires_email'))
                    ->email()
                    ->maxLength(255),
                TextInput::make('username')
                    ->label(__('Username'))
                    ->helperText(__('Optional, admins only: instead of the generated first.last, e.g. when it is taken.'))
                    ->visible(fn (): bool => Permissions::isAdmin())
                    ->rule(new UsernameRules)
                    ->maxLength(50),
                CheckboxList::make('service_ids')
                    ->label(__('Services set up automatically'))
                    ->helperText(fn (): string => Permissions::isAdmin()
                        ? __('Active right away after the registration. Preselected: services with «Preselected in invitations».')
                        : __('Active right away after the registration. Only services released for moderators.'))
                    ->options(fn (): array => app(Invitations::class)->offerableServices(Permissions::actor())->mapWithKeys(fn (Service $service): array => [$service->id => $service->name])->all())
                    ->default(fn (): array => app(Invitations::class)->defaultServiceIds(Permissions::actor()))
                    // The switch below follows the services: on as soon as one needs an address.
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        $requiresEmail = self::requireEmailFor($state);
                        $set('requires_email', $requiresEmail);
                        $set('validity_days', Invitations::defaultValidityDays($requiresEmail));
                    })
                    // Checked again on the server (App\Accounts\Invitations::create()); here for a clear message.
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        foreach ((array) $value as $id) {
                            $service = Service::query()->find((int) $id);

                            if ($service === null || ! Permissions::canOfferService(Permissions::actor(), $service)) {
                                $fail(__('Moderators may only offer services released for them.'));

                                return;
                            }
                        }
                    })
                    ->columns(2),
                Toggle::make('requires_email')
                    ->label(__('Require email confirmation'))
                    ->helperText(__('On: the invited person enters an address and confirms it by mail, then the account is set up (with a login). Off (only when no chosen service needs an address, e.g. Emby): the account is set up right on the invitation page without a mail, the person sets the service password there and is only listed (no login); the link is the only proof, so send it only to that person.'))
                    ->default(fn (): bool => self::requireEmailFor(app(Invitations::class)->defaultServiceIds(Permissions::actor())))
                    ->live()
                    ->afterStateUpdated(fn (mixed $state, Set $set) => $set('validity_days', Invitations::defaultValidityDays((bool) $state)))
                    // Checked again on the server (App\Accounts\Invitations::create()); here for a clear message.
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        if (! $value && self::requireEmailFor($get('service_ids'))) {
                            $fail(__('Without the email confirmation the invitation needs at least one service and only services that need no email address.'));
                        }
                    }),
                Select::make('validity_days')
                    ->label(__('Valid for'))
                    ->helperText(fn (): string => __('Unused invitations are deleted :days days after they expire.', ['days' => (int) config('invitations.prune_grace_days', 14)]))
                    ->options(Invitations::validityOptions())
                    ->default(fn (): int => Invitations::defaultValidityDays(self::requireEmailFor(app(Invitations::class)->defaultServiceIds(Permissions::actor()))))
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data, Action $action, Component $livewire): void {
                try {
                    [$invitation, $token] = app(Invitations::class)->create($data);
                } catch (\DomainException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                self::openLink($livewire, $invitation, $token);
            });
    }

    public static function showLink(): Action
    {
        return Action::make('showLink')
            ->authorize(fn (): bool => Permissions::actor()?->can(Permissions::INVITE) ?? false)
            ->modalHeading(__('Invitation link'))
            ->modalDescription(fn (array $arguments): string => ($arguments['without_email'] ?? false)
                ? __('Copy the link now and send it only to the invited person, e.g. in a chat: without an email the link is the only proof, whoever opens it first sets up the account and the password. It is shown only once; «New link» makes a new one and the old one stops working.')
                : __('Copy the link now and send it yourself, e.g. in a chat. It is shown only once; «New link» makes a new one and the old one stops working.'))
            ->schema(fn (array $arguments): array => [
                TextEntry::make('url')->label(__('Link to send'))->state($arguments['url'] ?? '')->copyable()->fontFamily('mono'),
                TextEntry::make('expires')->label(__('Valid until'))->state($arguments['expires'] ?? ''),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    public static function newLink(): Action
    {
        return Action::make('newLink')
            ->label(__('New link'))
            ->icon(Heroicon::OutlinedLink)
            ->color('gray')
            ->authorize(fn (AccountInvitation $record): bool => Permissions::canManageInvitation(Permissions::actor(), $record))
            ->visible(fn (AccountInvitation $record): bool => self::changeable($record))
            ->requiresConfirmation()
            ->modalDescription(__('The current link stops working right away (an open email confirmation, too). The new link is shown once.'))
            ->action(function (AccountInvitation $record, Action $action, Component $livewire): void {
                try {
                    $token = app(Invitations::class)->renewLink($record);
                } catch (\DomainException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                self::openLink($livewire, $record, $token);
            });
    }

    public static function extend(): Action
    {
        return Action::make('extend')
            ->label(__('Extend'))
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->authorize(fn (AccountInvitation $record): bool => Permissions::canManageInvitation(Permissions::actor(), $record))
            ->visible(fn (AccountInvitation $record): bool => self::changeable($record))
            ->schema([
                Select::make('validity_days')
                    ->label(__('Valid from now for'))
                    ->options(Invitations::validityOptions())
                    ->default(fn (AccountInvitation $record): int => Invitations::defaultValidityDays($record->requires_email))
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (AccountInvitation $record, array $data, Action $action): void {
                try {
                    app(Invitations::class)->extend($record, $data['validity_days'] ?? null);
                } catch (\DomainException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title(__('Valid until :date.', ['date' => $record->expires_at->isoFormat('LL')]))->send();
            });
    }

    public static function revoke(): Action
    {
        return Action::make('revoke')
            ->label(__('Revoke'))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->authorize(fn (AccountInvitation $record): bool => Permissions::canManageInvitation(Permissions::actor(), $record))
            ->visible(fn (AccountInvitation $record): bool => self::changeable($record))
            ->requiresConfirmation()
            ->modalDescription(__('The link stops working right away. The invitation is deleted automatically later.'))
            ->action(function (AccountInvitation $record, Action $action): void {
                try {
                    app(Invitations::class)->revoke($record);
                } catch (\DomainException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title(__('Invitation revoked.'))->send();
            });
    }

    public static function resendConfirmation(): Action
    {
        return Action::make('resendConfirmation')
            ->label(__('Resend confirmation'))
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->authorize(fn (AccountInvitation $record): bool => Permissions::canManageInvitation(Permissions::actor(), $record))
            ->visible(fn (AccountInvitation $record): bool => $record->isOpen() && (bool) $record->getAttribute('has_pending_confirmation') && app(Invitations::class)->canSendConfirmation($record))
            ->requiresConfirmation()
            ->modalDescription(fn (AccountInvitation $record): string => __('Sends a new confirmation link to the address the invited person entered (sent :sent of at most :max times).', [
                'sent' => $record->confirmation_sent_count,
                'max' => Invitations::maxConfirmationMails(),
            ]))
            ->action(function (AccountInvitation $record, Action $action): void {
                try {
                    app(Invitations::class)->resendConfirmation($record);
                } catch (\DomainException $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title(__('Confirmation sent again.'))->send();
            });
    }

    /**
     * Why the actor cannot create one now (null = can).
     */
    public static function blockedReason(): ?string
    {
        $invitations = app(Invitations::class);

        if (! $invitations->available()) {
            return (string) __('Invitations need an identity provider the AccountManager manages (IDENTITY_DRIVER=pocket-id).');
        }

        if ($invitations->quotaReached(Permissions::actor())) {
            return (string) __('You have :count open invitations already; revoke one or wait until one is redeemed.', ['count' => Invitations::maxOpenPerModerator()]);
        }

        return null;
    }

    /**
     * The default of «Require email confirmation» for the chosen service ids.
     */
    public static function requireEmailFor(mixed $serviceIds): bool
    {
        $ids = array_map('intval', array_values(array_filter((array) $serviceIds, 'is_numeric')));

        return Invitations::servicesRequireEmail($ids === [] ? [] : Service::query()->whereKey($ids)->get());
    }

    private static function changeable(AccountInvitation $record): bool
    {
        return in_array($record->status(), [InvitationStatus::Open, InvitationStatus::Expired], true);
    }

    private static function openLink(Component $livewire, AccountInvitation $invitation, string $token): void
    {
        if (method_exists($livewire, 'replaceMountedAction')) {
            $livewire->replaceMountedAction('showLink', [
                'url' => $invitation->url($token),
                'expires' => $invitation->expires_at->timezone((string) config('app.display_timezone'))->isoFormat('LLL'),
                'without_email' => ! $invitation->requires_email,
            ]);
        }
    }
}
