<?php

namespace App\Filament\Resources\ServiceUsers;

use App\Accounts\CsvImportResult;
use App\Accounts\PersonImportResult;
use App\Accounts\PersonLinkConflict;
use App\Accounts\PersonRegister;
use App\Accounts\PersonRegisterCsv;
use App\Auth\Permissions;
use App\Connectors\Emby\EmbyUserDeletion;
use App\Enums\AppUserDeletionOutcome;
use App\Enums\LinkSource;
use App\Enums\SharedContentOnDeletion;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Filament\Resources\Users\DeleteUserAction;
use App\Filament\Resources\Users\RelationManagers\EmbyAccountActions;
use App\Models\ServiceUser;
use App\Models\User;
use App\Webhooks\AppUserDeletion;
use App\Webhooks\AppUserDeletionResult;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Actions of the person register (App\Accounts\PersonRegister) for admins and moderators from level 2
 * (Permissions::MANAGE_PERSONS, checked again in every handler): import reported users as persons,
 * assign them by hand, detach them, and the CSV review. Moderators only move links of persons they
 * manage (never admins, themselves or moderators of the same or a higher level). Admins and moderators
 * of level 3 (Permissions::DELETE_PERSONS) also delete local app users in their app (deleteInApp).
 * Admins alone delete listed Emby users without a person in Emby (deleteInEmby, no bulk action).
 */
class ServiceUserActions
{
    /** Most local app users deleted in one bulk run (each app call is synchronous). */
    public const MAX_APP_DELETIONS = 25;

    /**
     * Label of the link column: manual, automatic (stored by the import), computed or detached.
     */
    public static function linkLabel(ServiceUser $record): ?string
    {
        if ($record->link_source === LinkSource::Manual) {
            return $record->user_id === null ? (string) __('Detached') : LinkSource::Manual->getLabel();
        }

        if ($record->user_id !== null) {
            return LinkSource::Auto->getLabel();
        }

        return $record->matched_user_id !== null ? (string) __('Automatic (computed)') : null;
    }

    public static function suggestionLabel(ServiceUser $record): ?string
    {
        $suggestion = app(PersonRegister::class)->suggestion($record);

        return $suggestion === null ? null : "{$suggestion['user']->name} ({$suggestion['reason']})";
    }

    public static function import(): Action
    {
        return Action::make('importPerson')
            ->label(__('Import as person'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->authorize(self::mayManage(...))
            ->visible(fn (ServiceUser $record): bool => ! $record->hasStoredLink())
            ->requiresConfirmation()
            ->modalHeading(__('Import as person'))
            ->modalDescription(fn (ServiceUser $record): HtmlString => self::preview(app(PersonRegister::class)->import($record, dryRun: true)))
            ->action(function (ServiceUser $record): void {
                Permissions::authorize(Permissions::MANAGE_PERSONS);
                self::notify(app(PersonRegister::class)->import($record));
            });
    }

    public static function bulkImport(): BulkAction
    {
        return BulkAction::make('importPersons')
            ->label(__('Import as person'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->authorize(self::mayManage(...))
            ->requiresConfirmation()
            ->modalHeading(__('Import as persons'))
            ->modalDescription(fn (Collection $records): HtmlString => self::preview(app(PersonRegister::class)->import(self::serviceUsers($records), dryRun: true)))
            ->action(function (Collection $records): void {
                Permissions::authorize(Permissions::MANAGE_PERSONS);
                self::notify(app(PersonRegister::class)->import(self::serviceUsers($records)));
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function assign(): Action
    {
        return Action::make('assignPerson')
            ->label(__('Assign person'))
            ->icon(Heroicon::OutlinedLink)
            ->authorize(fn (ServiceUser $record): bool => self::mayChange($record))
            ->modalDescription(fn (ServiceUser $record): string => ($hint = ServiceUserActions::suggestionLabel($record)) !== null
                ? __('Suggestion: :hint', ['hint' => $hint])
                : __('A manual assignment wins over the automatic match until the app account is linked to the identity provider.'))
            ->schema(fn (ServiceUser $record): array => [
                self::personSelect(),
                Toggle::make('force')
                    ->label(__('Assign anyway'))
                    ->helperText(fn (Get $get): string => implode(' ', self::conflictsFor($record, $get('user_id'))))
                    ->visible(fn (Get $get): bool => self::conflictsFor($record, $get('user_id')) !== []),
            ])
            ->action(function (ServiceUser $record, array $data, Action $action): void {
                $user = self::user($data['user_id']);
                self::ensureMayChange($record, $user);

                try {
                    app(PersonRegister::class)->assign($record, $user, force: (bool) ($data['force'] ?? false));
                } catch (PersonLinkConflict $conflict) {
                    Notification::make()->title(__('Not assigned'))->body($conflict->getMessage())->danger()->send();
                    $action->halt();
                }

                Notification::make()->title(__('Assigned to :name.', ['name' => $user->name]))->success()->send();
            });
    }

    public static function bulkAssign(): BulkAction
    {
        return BulkAction::make('assignPersons')
            ->label(__('Assign person'))
            ->icon(Heroicon::OutlinedLink)
            ->authorize(self::mayManage(...))
            ->modalDescription(__('A manual assignment wins over the automatic match until the app account is linked to the identity provider.'))
            ->schema([
                self::personSelect(),
                Toggle::make('force')
                    ->label(__('Assign also the ones that contradict the person'))
                    ->helperText(__('Only if you are sure: another identity, or the identity or email address belongs to someone else.')),
            ])
            ->action(function (Collection $records, array $data): void {
                $user = self::user($data['user_id']);
                self::ensureMayChange(null, $user);
                $register = app(PersonRegister::class);
                $skipped = 0;
                $denied = 0;

                foreach (self::serviceUsers($records) as $record) {
                    // Moderators skip users of persons they do not manage.
                    if (! self::mayChange($record)) {
                        $denied++;

                        continue;
                    }

                    try {
                        $register->assign($record, $user, force: (bool) ($data['force'] ?? false));
                    } catch (PersonLinkConflict) {
                        $skipped++;
                    }
                }

                Notification::make()
                    ->title(__(':assigned assigned to :name, :skipped skipped because they contradict the person.', ['assigned' => $records->count() - $skipped - $denied, 'name' => $user->name, 'skipped' => $skipped]))
                    ->body($denied > 0 ? (string) __(':count skipped: they belong to a person you do not manage.', ['count' => $denied]) : null)
                    ->status($skipped + $denied > 0 ? 'warning' : 'success')
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    public static function unlink(): Action
    {
        return Action::make('unlinkPerson')
            ->label(__('Detach person'))
            ->icon(Heroicon::OutlinedLinkSlash)
            ->color('danger')
            ->authorize(fn (ServiceUser $record): bool => self::mayChange($record))
            ->visible(fn (ServiceUser $record): bool => $record->user_id !== null || (! $record->hasStoredLink() && self::hasPerson($record)))
            ->requiresConfirmation()
            ->modalDescription(__('The user of the app stays without person (also no automatic match) until you assign or import it again. Nothing changes in the app.'))
            ->action(function (ServiceUser $record): void {
                self::ensureMayChange($record);
                app(PersonRegister::class)->unlink($record);
                Notification::make()->title(__('Detached.'))->success()->send();
            });
    }

    public static function bulkUnlink(): BulkAction
    {
        return BulkAction::make('unlinkPersons')
            ->label(__('Detach person'))
            ->icon(Heroicon::OutlinedLinkSlash)
            ->color('danger')
            ->authorize(self::mayManage(...))
            ->requiresConfirmation()
            ->modalDescription(__('The users of the app stay without person (also no automatic match) until you assign or import them again. Nothing changes in the app.'))
            ->action(function (Collection $records): void {
                Permissions::authorize(Permissions::MANAGE_PERSONS);
                $skipped = 0;

                foreach (self::serviceUsers($records) as $record) {
                    if (! self::mayChange($record)) {
                        $skipped++;

                        continue;
                    }

                    app(PersonRegister::class)->unlink($record);
                }

                Notification::make()
                    ->title($skipped > 0 ? __('Detached, :skipped skipped (persons you do not manage).', ['skipped' => $skipped]) : __('Detached.'))
                    ->status($skipped > 0 ? 'warning' : 'success')
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Deletes a local app user (no `oidc_sub`) in its app through app_user.deleted (admins and
     * moderators of level 3, only users whose person, if any, they manage). Linked users go through
     * the person (user.deleted).
     */
    public static function deleteInApp(): Action
    {
        return Action::make('deleteInApp')
            ->label(__('Delete local app user'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize(fn (ServiceUser $record): bool => self::mayDeleteInApp($record))
            ->visible(fn (ServiceUser $record): bool => $record->oidc_sub === null && ! $record->listedByConnector())
            ->modalHeading(fn (ServiceUser $record): string => __('Delete local app user in :service?', ['service' => $record->service->name]))
            ->modalDescription(fn (ServiceUser $record): string => self::deletionDescription([$record]))
            ->modalSubmitActionLabel(__('Delete in the app'))
            ->schema([DeleteUserAction::sharedContentRadio()])
            ->action(function (ServiceUser $record, array $data, Action $action): void {
                $result = self::deleteLocalUser($record, DeleteUserAction::choice($data));
                self::notifyDeletion($record, $result);

                if (! $result->done()) {
                    $action->halt();
                }
            });
    }

    /**
     * «Delete Emby user» for a listed Emby user without a person and without an access (admins
     * only, docs/emby.md section 5); Emby users with an access are deleted on the person page. No bulk
     * action on purpose.
     */
    public static function deleteInEmby(): Action
    {
        return EmbyAccountActions::dialog(Action::make('deleteInEmby'))
            ->visible(fn (ServiceUser $record): bool => Permissions::isAdmin() && EmbyUserDeletion::mayOfferForRow($record))
            ->modalHeading(fn (ServiceUser $record): string => __('Delete Emby user :name?', ['name' => EmbyUserDeletion::expectedName($record->service, $record->external_id)]))
            ->modalDescription(fn (ServiceUser $record): string => EmbyAccountActions::description($record->service, $record->external_id, null, false))
            ->mountUsing(fn (ServiceUser $record, Action $action, ?Schema $schema) => EmbyAccountActions::check($record->service, $record->external_id, $action, $schema))
            ->schema(fn (ServiceUser $record): array => [EmbyAccountActions::confirmField($record->service, $record->external_id)])
            ->action(function (ServiceUser $record, array $data): void {
                Permissions::authorize(Permissions::ADMINISTER);

                // Again on the server, with the computed person (a crafted request past the hidden button).
                $row = ServiceUser::query()->withMatchedUser()->with(['service', 'matchedUser'])->whereKey($record->getKey())->first();

                if ($row === null || ! EmbyUserDeletion::mayOfferForRow($row)) {
                    throw new AuthorizationException(__('You may not delete this Emby user.'));
                }

                EmbyAccountActions::run($row->service, $row->external_id, $data['confirm_name'] ?? null, false);
            });
    }

    public static function bulkDeleteInApp(): BulkAction
    {
        return BulkAction::make('deleteInApp')
            ->label(__('Delete local app user'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->authorize(fn (): bool => Gate::allows(Permissions::DELETE_PERSONS))
            ->modalHeading(__('Delete local app users?'))
            ->modalDescription(fn (Collection $records): string => self::deletionDescription(self::serviceUsers($records)))
            ->modalSubmitActionLabel(__('Delete in the apps'))
            ->schema([DeleteUserAction::sharedContentRadio()])
            ->action(function (Collection $records, array $data, BulkAction $action): void {
                Permissions::authorize(Permissions::DELETE_PERSONS);
                $records = self::serviceUsers($records);

                if (count($records) > self::MAX_APP_DELETIONS) {
                    Notification::make()
                        ->title(__('At most :max at once', ['max' => self::MAX_APP_DELETIONS]))
                        ->body(__('Each app is asked one by one and waits for the answer. Select at most :max users.', ['max' => self::MAX_APP_DELETIONS]))
                        ->danger()
                        ->send();
                    $action->halt();
                }

                $choice = DeleteUserAction::choice($data);
                $counts = ['deleted' => 0, 'refused' => 0, 'failed' => 0, 'skipped' => 0];
                $lines = [];

                foreach ($records as $record) {
                    if ($record->oidc_sub !== null || $record->listedByConnector() || ! self::mayDeleteInApp($record)) {
                        $counts['skipped']++;

                        continue;
                    }

                    $result = app(AppUserDeletion::class)->delete($record, $choice);
                    $key = match ($result->outcome) {
                        AppUserDeletionOutcome::Deleted, AppUserDeletionOutcome::NotFound => 'deleted',
                        AppUserDeletionOutcome::Refused => 'refused',
                        AppUserDeletionOutcome::Failed => 'failed',
                    };
                    $counts[$key]++;

                    if (! $result->done()) {
                        $lines[] = "{$record->service->name}, {$record->label()}: {$result->message}";
                    }
                }

                $body = array_slice($lines, 0, 10);

                if ($counts['skipped'] > 0) {
                    $body[] = (string) __(':count skipped: linked with the identity provider or listed by a connector (delete them through the person) or belonging to a person you do not manage.', ['count' => $counts['skipped']]);
                }

                Notification::make()
                    ->title(__(':deleted deleted, :refused refused, :failed failed.', $counts))
                    ->body(new HtmlString(implode('<br>', array_map(e(...), $body))))
                    ->status($counts['failed'] > 0 ? 'danger' : ($counts['refused'] + $counts['skipped'] > 0 ? 'warning' : 'success'))
                    ->when($counts['failed'] + $counts['refused'] > 0, fn (Notification $notification) => $notification->persistent())
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * The server-side check and the call (also for crafted requests): 403 without delete-persons,
     * for a linked user or for a person the actor does not manage.
     */
    public static function deleteLocalUser(ServiceUser $record, ?SharedContentOnDeletion $sharedContent): AppUserDeletionResult
    {
        Permissions::authorize(Permissions::DELETE_PERSONS);

        if (! self::mayDeleteInApp($record)) {
            throw new AuthorizationException(__('You may not delete this app user.'));
        }

        return app(AppUserDeletion::class)->delete($record, $sharedContent);
    }

    /**
     * Delete permission, the user is local (not linked) and its person (if any) is managed by the actor.
     */
    public static function mayDeleteInApp(ServiceUser $record): bool
    {
        // Users a connector lists (e.g. Emby) go through the person's access, not app_user.deleted.
        if (! Gate::allows(Permissions::DELETE_PERSONS) || $record->oidc_sub !== null || $record->listedByConnector()) {
            return false;
        }

        $person = app(PersonRegister::class)->person($record);

        return $person === null || Permissions::canManage(Permissions::actor(), $person);
    }

    /**
     * @param  list<ServiceUser>  $records
     */
    private static function deletionDescription(array $records): string
    {
        $names = array_map(fn (ServiceUser $record): string => $record->service->name.': '.self::displayName($record), array_slice($records, 0, 5));
        $more = count($records) > 5 ? ' '.__('and :count more', ['count' => count($records) - 5]) : '';
        $withoutWebhook = array_unique(array_map(
            fn (ServiceUser $record): string => $record->service->name,
            array_filter($records, fn (ServiceUser $record): bool => ! $record->service->receivesWebhooks()),
        ));

        $text = __('The app deletes its local account (:users) with the private contents. This cannot be undone. The person in the account manager stays.', ['users' => implode('; ', $names).$more]);

        return $withoutWebhook === []
            ? $text
            : $text.' '.__('Without webhook URL or secret (cannot be asked): :services.', ['services' => implode(', ', $withoutWebhook)]);
    }

    private static function displayName(ServiceUser $record): string
    {
        return $record->name !== null && $record->email !== null ? "{$record->name} ({$record->email})" : $record->label();
    }

    private static function notifyDeletion(ServiceUser $record, AppUserDeletionResult $result): void
    {
        $service = $record->service->name;

        match ($result->outcome) {
            AppUserDeletionOutcome::Deleted => Notification::make()->title(__('Deleted in :service.', ['service' => $service]))->success()->send(),
            AppUserDeletionOutcome::NotFound => Notification::make()->title(__(':service no longer knew the user; the entry is removed.', ['service' => $service]))->success()->send(),
            AppUserDeletionOutcome::Refused => Notification::make()->title(__(':service refused the deletion', ['service' => $service]))->body($result->message)->warning()->persistent()->send(),
            AppUserDeletionOutcome::Failed => Notification::make()->title(__('Not deleted in :service', ['service' => $service]))->body($result->message.' '.__('Nothing was removed; you can try again later.'))->danger()->persistent()->send(),
        };
    }

    /**
     * Downloads the filtered list for the review in a spreadsheet.
     */
    public static function exportCsv(): Action
    {
        return Action::make('exportCsv')
            ->label(__('Export CSV'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->authorize(self::mayManage(...))
            ->action(function (ListServiceUsers $livewire): StreamedResponse {
                Permissions::authorize(Permissions::MANAGE_PERSONS);

                /** @var Builder<ServiceUser> $query */
                $query = $livewire->getFilteredTableQuery() ?? ServiceUserResource::getEloquentQuery();
                $rows = $query->with(['service', 'matchedUser'])->orderBy('service_users.id')->lazy(500);

                return response()->streamDownload(function () use ($rows): void {
                    $stream = fopen('php://output', 'w');

                    if ($stream === false) {
                        return;
                    }

                    app(PersonRegisterCsv::class)->export($stream, $rows);
                    fclose($stream);
                }, 'service-users-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }

    public static function importCsv(): Action
    {
        return Action::make('importCsv')
            ->label(__('Import CSV'))
            ->icon(Heroicon::OutlinedArrowUpTray)
            ->color('gray')
            ->authorize(self::mayManage(...))
            ->modalDescription(__('Columns :columns (from «Export CSV»). Only service, external_id, person_email and person_name are read, for new persons also the optional :optional (the username only from admins); empty person columns leave a line unchanged. With an error nothing is changed.', ['columns' => implode(', ', PersonRegisterCsv::COLUMNS), 'optional' => implode(', ', PersonRegisterCsv::OPTIONAL_COLUMNS)]))
            ->schema([
                FileUpload::make('file')
                    ->label(__('CSV file'))
                    ->storeFiles(false)
                    ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'])
                    ->maxSize(PersonRegisterCsv::MAX_BYTES / 1024)
                    ->required(),
                Toggle::make('dry_run')->label(__('Check only (change nothing)'))->default(true),
            ])
            ->action(function (array $data, Action $action): void {
                Permissions::authorize(Permissions::MANAGE_PERSONS);
                $file = $data['file'];
                $contents = $file instanceof TemporaryUploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
                $result = app(PersonRegisterCsv::class)->import($contents, dryRun: (bool) $data['dry_run'], actor: Permissions::actor());

                self::notifyCsv($result);

                if (! $result->applied()) {
                    $action->halt();
                }
            });
    }

    private static function personSelect(): Select
    {
        return Select::make('user_id')
            ->label(__('Person'))
            ->searchable()
            ->getSearchResultsUsing(fn (string $search): array => Permissions::manageable(User::query(), Permissions::actor())
                ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))
                ->orderBy('name')
                ->limit(50)
                ->get()
                ->mapWithKeys(fn (User $user): array => [$user->id => $user->adminLabel()])
                ->all())
            ->getOptionLabelUsing(fn ($value): ?string => ($user = self::user($value, orFail: false)) ? $user->adminLabel() : null)
            ->live()
            ->required();
    }

    /**
     * @return list<string>
     */
    private static function conflictsFor(ServiceUser $record, mixed $userId): array
    {
        $user = self::user($userId, orFail: false);

        return $user === null ? [] : app(PersonRegister::class)->conflicts($record, $user);
    }

    private static function hasPerson(ServiceUser $record): bool
    {
        return array_key_exists('matched_user_id', $record->getAttributes())
            ? $record->matched_user_id !== null
            : $record->linkedUser() !== null;
    }

    private static function preview(PersonImportResult $result): HtmlString
    {
        $lines = [e(__('Nothing is mailed, no address is verified and no login is created.')), e($result->summary())];

        foreach (array_slice($result->skipped, 0, 5) as $skipped) {
            $lines[] = e("{$skipped['service_user']->label()}: {$skipped['reason']}");
        }

        foreach ($result->usernameLines() as $line) {
            $lines[] = e(__('Without username').' – '.$line);
        }

        return new HtmlString(implode('<br>', $lines));
    }

    private static function notify(PersonImportResult $result): void
    {
        Notification::make()
            ->title($result->summary())
            ->body(new HtmlString(implode('<br>', [
                ...array_map(
                    fn (array $skipped): string => e("{$skipped['service_user']->label()}: {$skipped['reason']}"),
                    array_slice($result->skipped, 0, 5),
                ),
                ...array_map(fn (string $line): string => e(__('Without username').' – '.$line), $result->usernameLines()),
            ])))
            ->status($result->skipped === [] && $result->withoutUsername === [] ? 'success' : 'warning')
            ->send();
    }

    private static function notifyCsv(CsvImportResult $result): void
    {
        Notification::make()
            ->title($result->summary())
            ->body(new HtmlString(implode('<br>', array_map(e(...), [...array_slice($result->errorLines(), 0, 15), ...array_slice($result->notes, 0, 10)]))))
            ->status($result->errors !== [] ? 'danger' : ($result->dryRun ? 'info' : 'success'))
            ->when($result->errors !== [], fn (Notification $notification) => $notification->persistent())
            ->send();
    }

    /**
     * @param  Collection<int, covariant \Illuminate\Database\Eloquent\Model>  $records
     * @return list<ServiceUser>
     */
    private static function serviceUsers(Collection $records): array
    {
        return array_values($records->filter(fn ($record): bool => $record instanceof ServiceUser)->all());
    }

    /**
     * @return ($orFail is true ? User : User|null)
     */
    private static function user(mixed $id, bool $orFail = true): ?User
    {
        $query = User::query()->whereKey(is_scalar($id) && filled($id) ? $id : 0);

        return $orFail ? $query->firstOrFail() : $query->first();
    }

    private static function mayManage(): bool
    {
        return Gate::allows(Permissions::MANAGE_PERSONS);
    }

    /**
     * Whether the actor may move the link of the reported user: its current person (if any) and the
     * new one (if given) must be persons the actor manages.
     */
    private static function mayChange(?ServiceUser $record, ?User $target = null): bool
    {
        $actor = Permissions::actor();

        if (! Gate::allows(Permissions::MANAGE_PERSONS)) {
            return false;
        }

        $current = $record !== null ? app(PersonRegister::class)->person($record) : null;

        return ($current === null || Permissions::canManage($actor, $current))
            && ($target === null || Permissions::canManage($actor, $target));
    }

    private static function ensureMayChange(?ServiceUser $record, ?User $target = null): void
    {
        Permissions::authorize(Permissions::MANAGE_PERSONS);

        if (! self::mayChange($record, $target)) {
            throw new AuthorizationException(__('You may not change the links of this person.'));
        }
    }
}
