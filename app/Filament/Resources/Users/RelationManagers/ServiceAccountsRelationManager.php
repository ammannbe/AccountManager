<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Accounts\Access;
use App\Audit\Audit;
use App\Auth\Permissions;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorRegistry;
use App\Connectors\Connectors;
use App\Connectors\EmbyConnector;
use App\Connectors\SetsExternalPassword;
use App\Connectors\VaultwardenConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Models\ConnectorRun;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use App\Notifications\ServicePasswordHint;
use App\Support\HandoverPassword;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Unique;

class ServiceAccountsRelationManager extends RelationManager
{
    protected static string $relationship = 'serviceAccounts';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Services');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('service_id')
                ->label(__('Service'))
                // Moderators only see the services an admin released for them.
                ->relationship('service', 'name', modifyQueryUsing: fn (Builder $query): Builder => Permissions::isAdmin() ? $query : $query->where('moderators_may_grant', true))
                // Listed persons (no confirmed address, no identity) only get services without the requirement.
                ->disableOptionWhen(fn (string $value): bool => ! $this->allows((int) $value))
                ->helperText(fn (): ?string => $this->ownerCanUseEmailServices() ? null : (string) __('The person has no confirmed email address: only services without an email requirement can be added.'))
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                    if (! Permissions::canGrant(Permissions::actor(), Service::query()->find((int) $value))) {
                        $fail(__('Moderators may only grant access to services released for them.'));
                    } elseif (! $this->allows((int) $value)) {
                        $fail(__('This service needs a confirmed email address.'));
                    }
                })
                ->required()
                ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('user_id', $this->getOwnerRecord()->getKey())),
            // Later changes go through the actions (suspending mails the reason).
            // Moderators always grant active access (grantData()); the rest of the fields stay with the admins.
            Select::make('status')->label(__('Status'))->options(AccountStatus::class)->default(AccountStatus::Active)->required()
                ->visible(fn (string $operation): bool => $operation === 'create' && Permissions::isAdmin()),
            Toggle::make('is_admin')
                ->label(__('Admin in the service'))
                ->visible(fn (): bool => Permissions::isAdmin())
                ->helperText(__('Sent to the app in the entitlements (and as admin group, if the service has one) while the account is active.')),
            TextInput::make('external_username')->label(__('Username in the service'))->helperText(__('For external services, shown to the user.'))->maxLength(255)
                ->visible(fn (): bool => Permissions::isAdmin()),
            TextInput::make('external_id')
                ->label(__('ID in the service'))
                ->visible(fn (): bool => Permissions::isAdmin())
                ->helperText(fn (Get $get): string => match (Service::query()->find((int) $get('service_id'))?->connector) {
                    EmbyConnector::KEY => __('Emby user id or Emby username of an existing user to link it (a linked user is never deleted); leave empty to create the Emby user with the username of the person.'),
                    VaultwardenConnector::KEY => __('Vaultwarden user id or address of an existing user to link it (a linked user is only disabled with the service setting); leave empty to link the user with the address of the person or to invite it.'),
                    default => __('Optional: id of the account in the service.'),
                })
                ->maxLength(255),
            Textarea::make('note')->label(__('Note'))->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['service', 'user']))
            ->columns([
                TextColumn::make('service.name')->label(__('Service')),
                TextColumn::make('status')->label(__('Status'))->badge(),
                TextColumn::make('connector_status')
                    ->label(__('In the service'))
                    ->state(function (ServiceAccount $record): ?string {
                        $status = app(Connectors::class)->status($record);

                        return $status ? ($status->adminLabel ?? $status->label) : null;
                    })
                    ->badge()
                    ->color(fn (ServiceAccount $record): string => app(Connectors::class)->status($record)->color ?? 'gray')
                    ->placeholder('–'),
                IconColumn::make('is_admin')->label(__('Admin'))->boolean(),
                TextColumn::make('external_username')
                    ->label(__('Username in the service'))
                    ->state(fn (ServiceAccount $record): ?string => $record->serviceUsername())
                    // Not entered on the account: the service uses the person's username.
                    ->description(fn (ServiceAccount $record): ?string => blank($record->external_username) && $record->serviceUsername() !== null ? (string) __('Username in the account') : null),
                TextColumn::make('approved_at')->label(__('Approved'))->dateTime()->placeholder('–'),
                TextColumn::make('created_at')->label(__('Requested at'))->dateTime(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label(__('Add service'))
                    ->visible(fn (): bool => Permissions::canManage(Permissions::actor(), $this->owner()))
                    ->mutateDataUsing(fn (array $data): array => $this->grantData($data)),
            ])
            ->recordActions([
                Action::make('approve')
                    ->label(__('Approve'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->authorize(fn (ServiceAccount $record): bool => $this->mayGrant($record->service))
                    ->visible(fn (ServiceAccount $record): bool => $record->status === AccountStatus::Requested && app(Access::class)->allows($record->user, $record->service))
                    ->action(function (ServiceAccount $record): void {
                        $this->ensureMayGrant($record->service);
                        app(Access::class)->approve($record);
                    }),
                Action::make('suspend')
                    ->authorize(fn (): bool => Permissions::isAdmin())
                    ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
                    ->label(__('Suspend'))
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->modalDescription(fn (): string => $this->ownerHasEmail() ? __('The user gets the reason by mail; the app gets the new entitlements.') : __('The person has no email address and gets no mail; the app gets the new entitlements.'))
                    ->schema([
                        Textarea::make('reason')->label(__('Reason'))->required()->maxLength(1000),
                    ])
                    ->visible(fn (ServiceAccount $record): bool => $record->status === AccountStatus::Active)
                    ->action(fn (ServiceAccount $record, array $data) => app(Access::class)->suspend($record, (string) $data['reason'], self::admin())),
                Action::make('reactivate')
                    ->authorize(fn (): bool => Permissions::isAdmin())
                    ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
                    ->label(__('Reactivate'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('success')
                    ->modalDescription(fn (): string => $this->ownerHasEmail() ? __('The user gets a mail that the access is active again.') : __('The person has no email address and gets no mail.'))
                    ->schema([
                        Textarea::make('message')->label(__('Message (optional)'))->maxLength(1000),
                    ])
                    ->visible(fn (ServiceAccount $record): bool => $record->status === AccountStatus::Suspended)
                    ->action(fn (ServiceAccount $record, array $data) => app(Access::class)->reactivate($record, $data['message'] ?? null, self::admin())),
                Action::make('connectorRetry')
                    ->authorize(fn (): bool => Permissions::isAdmin())
                    ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
                    ->label(__('Retry'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(__('Runs the connector step for the current status again (active: create the account or send the open invitation again; suspended: suspend it).'))
                    ->visible(fn (ServiceAccount $record): bool => self::hasConnector($record) && $record->status !== AccountStatus::Requested)
                    ->action(function (ServiceAccount $record): void {
                        app(Connectors::class)->resync($record);
                        Notification::make()->title(__('Queued.'))->success()->send();
                    }),
                Action::make('passwordHint')
                    ->authorize(fn (): bool => Permissions::canManage(Permissions::actor(), $this->owner()))
                    ->label(__('Password hint'))
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalDescription(fn (ServiceAccount $record): string => __('Mails the person how to set a new password for :service in the portal. No password is sent or reset.', ['service' => $record->service->name]))
                    // Only persons who can log in to the portal (the others get «Set initial password»).
                    ->visible(fn (ServiceAccount $record): bool => $this->ownerHasEmail() && ! $this->ownerWithoutLogin() && self::setsPassword($record))
                    ->action(function (ServiceAccount $record): void {
                        $owner = $this->owner();

                        if (! Permissions::canManage(Permissions::actor(), $owner) || ! self::setsPassword($record) || ! $owner?->hasEmail() || $this->ownerWithoutLogin()) {
                            throw new AuthorizationException(__('You may not send this hint.'));
                        }

                        $owner->notify(new ServicePasswordHint($record));
                        app(Audit::class)->recordByStaff(AuditAction::ConnectorPasswordHint, $record, ['service' => $record->service->key, 'person_id' => $record->user_id]);
                        Notification::make()->title(__('Hint sent.'))->success()->send();
                    }),
                Action::make('initialPassword')
                    ->authorize(fn (): bool => Permissions::canManage(Permissions::actor(), $this->owner()))
                    ->label(__('Set initial password'))
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading(fn (ServiceAccount $record): string => __('Set an initial password for :service?', ['service' => $record->service->name]))
                    ->modalDescription(fn (ServiceAccount $record): string => __('The person has no login to the portal and cannot set the password there. A new random password is set in :service right away (an old one stops working) and shown to you once, to hand it over in person. It is not stored anywhere.', ['service' => $record->service->name]))
                    ->visible(fn (ServiceAccount $record): bool => $this->ownerWithoutLogin() && self::setsPassword($record))
                    ->action(function (ServiceAccount $record, Action $action): void {
                        $owner = $this->owner();

                        // Persons with a login set it themselves in the portal.
                        if (! Permissions::canManage(Permissions::actor(), $owner) || ! $this->ownerWithoutLogin() || ! self::setsPassword($record)) {
                            throw new AuthorizationException(__('You may not set this password.'));
                        }

                        $connector = app(ConnectorRegistry::class)->for($record->service);
                        $password = HandoverPassword::generate();

                        try {
                            if (! $connector instanceof SetsExternalPassword) {
                                throw ConnectorException::permanent('The connector sets no passwords.');
                            }

                            $connector->setPassword($record, $password);
                        } catch (ConnectorException) {
                            Notification::make()->title(__('The password could not be set in :service. Please try again later.', ['service' => $record->service->name]))->danger()->send();
                            $action->halt();
                        }

                        app(Audit::class)->recordByStaff(AuditAction::ConnectorPasswordSet, $record, ['service' => $record->service->key, 'person_id' => $record->user_id, 'initial' => true]);
                        $this->replaceMountedAction('showInitialPassword', ['password' => $password, 'service' => $record->service->name, 'username' => $record->external_username]);
                    }),
                Action::make('connectorLog')
                    ->authorize(fn (): bool => Permissions::isAdmin())
                    ->before(fn () => Permissions::authorize(Permissions::ADMINISTER))
                    ->label(__('Connector log'))
                    ->icon(Heroicon::OutlinedListBullet)
                    ->color('gray')
                    ->visible(fn (ServiceAccount $record): bool => self::hasConnector($record) || $record->connectorRuns()->exists())
                    ->modalHeading(fn (ServiceAccount $record): string => __('Connector log: :service', ['service' => $record->service->name]))
                    ->schema(fn (ServiceAccount $record): array => [
                        RepeatableEntry::make('runs')
                            ->hiddenLabel()
                            ->state($record->connectorRuns()->latest('id')->limit(20)->get()->map(fn (ConnectorRun $run): array => [
                                'created_at' => $run->created_at?->isoFormat('L LT'),
                                'action' => $run->action->getLabel(),
                                'status' => $run->status->getLabel(),
                                'attempts' => $run->attempts,
                                'message' => $run->message,
                            ])->all())
                            ->table([
                                TableColumn::make(__('Created')),
                                TableColumn::make(__('Action')),
                                TableColumn::make(__('Status')),
                                TableColumn::make(__('Attempts')),
                                TableColumn::make(__('Message')),
                            ])
                            ->schema([
                                TextEntry::make('created_at'),
                                TextEntry::make('action'),
                                TextEntry::make('status')->badge(),
                                TextEntry::make('attempts'),
                                TextEntry::make('message')->placeholder('–'),
                            ])
                            ->placeholder(__('No connector runs yet.')),
                    ])
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel(__('Close')),
                ...VaultwardenAccountActions::all(),
                ...EmbyAccountActions::all(),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * Moderators grant active access to released services only; the admin fields are dropped
     * whatever the request sends.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function grantData(array $data): array
    {
        $this->ensureMayGrant(Service::query()->find((int) ($data['service_id'] ?? 0)));

        if (Permissions::isAdmin()) {
            return $data;
        }

        return [
            'service_id' => $data['service_id'],
            'note' => $data['note'] ?? null,
            'status' => AccountStatus::Active,
            'approved_at' => now(),
        ];
    }

    private function mayGrant(?Service $service): bool
    {
        $actor = Permissions::actor();

        return $service !== null && Permissions::canGrant($actor, $service) && Permissions::canManage($actor, $this->owner());
    }

    private function ensureMayGrant(?Service $service): void
    {
        Permissions::authorize(Permissions::GRANT_ACCESS, $service);

        if (! $this->mayGrant($service)) {
            throw new AuthorizationException(__('You may not grant this access.'));
        }
    }

    private function owner(): ?User
    {
        $owner = $this->getOwnerRecord();

        return $owner instanceof User ? $owner : null;
    }

    private static function hasConnector(ServiceAccount $account): bool
    {
        return ! app(ConnectorRegistry::class)->isPassive($account->service->connector);
    }

    /**
     * Shows the initial password once (opened by initialPassword); it is not stored anywhere.
     */
    public function showInitialPasswordAction(): Action
    {
        return Action::make('showInitialPassword')
            ->modalHeading(fn (array $arguments): string => __('Initial password for :service', ['service' => (string) ($arguments['service'] ?? '')]))
            ->modalDescription(fn (array $arguments): string => __('Hand it over in person; it is shown only now and stored nowhere. The person can change it later in :service.', ['service' => (string) ($arguments['service'] ?? '')]))
            ->schema(fn (array $arguments): array => [
                TextEntry::make('username')->label(__('Username'))->state((string) ($arguments['username'] ?? ''))->copyable()->fontFamily('mono'),
                TextEntry::make('password')->label(__('Password'))->state((string) ($arguments['password'] ?? ''))->copyable()->fontFamily('mono'),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }

    /**
     * A person without a login (no identity at the provider): cannot use the portal.
     */
    private function ownerWithoutLogin(): bool
    {
        $owner = $this->owner();

        return $owner !== null && blank($owner->oidc_sub);
    }

    /**
     * The person can set the password of this access in the portal (e.g. Emby).
     */
    private static function setsPassword(ServiceAccount $account): bool
    {
        $registry = app(ConnectorRegistry::class);

        if (! $registry->has($account->service->connector)) {
            return false;
        }

        $connector = $registry->for($account->service);

        return $connector instanceof SetsExternalPassword && $connector->canSetPassword($account);
    }

    private static function admin(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }

    private function ownerHasEmail(): bool
    {
        $owner = $this->getOwnerRecord();

        return $owner instanceof User && $owner->hasEmail();
    }

    private function allows(int $serviceId): bool
    {
        $owner = $this->getOwnerRecord();
        $service = Service::query()->find($serviceId);

        return $owner instanceof User && $service !== null && app(Access::class)->allows($owner, $service);
    }

    private function ownerCanUseEmailServices(): bool
    {
        $owner = $this->getOwnerRecord();

        return $owner instanceof User && $owner->canUseEmailServices();
    }
}
