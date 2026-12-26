<?php

namespace App\Filament\Resources\ServiceUsers;

use App\Accounts\CsvImportResult;
use App\Accounts\PersonImportResult;
use App\Accounts\PersonLinkConflict;
use App\Accounts\PersonRegister;
use App\Accounts\PersonRegisterCsv;
use App\Enums\LinkSource;
use App\Filament\Resources\ServiceUsers\Pages\ListServiceUsers;
use App\Models\ServiceUser;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Admin actions of the person register (App\Accounts\PersonRegister): import reported users as
 * persons, assign them by hand, detach them, and the CSV review.
 */
class ServiceUserActions
{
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
            ->authorize(self::isAdmin(...))
            ->visible(fn (ServiceUser $record): bool => ! $record->hasStoredLink())
            ->requiresConfirmation()
            ->modalHeading(__('Import as person'))
            ->modalDescription(fn (ServiceUser $record): HtmlString => self::preview(app(PersonRegister::class)->import($record, dryRun: true)))
            ->action(fn (ServiceUser $record) => self::notify(app(PersonRegister::class)->import($record)));
    }

    public static function bulkImport(): BulkAction
    {
        return BulkAction::make('importPersons')
            ->label(__('Import as person'))
            ->icon(Heroicon::OutlinedUserPlus)
            ->authorize(self::isAdmin(...))
            ->requiresConfirmation()
            ->modalHeading(__('Import as persons'))
            ->modalDescription(fn (Collection $records): HtmlString => self::preview(app(PersonRegister::class)->import(self::serviceUsers($records), dryRun: true)))
            ->action(fn (Collection $records) => self::notify(app(PersonRegister::class)->import(self::serviceUsers($records))))
            ->deselectRecordsAfterCompletion();
    }

    public static function assign(): Action
    {
        return Action::make('assignPerson')
            ->label(__('Assign person'))
            ->icon(Heroicon::OutlinedLink)
            ->authorize(self::isAdmin(...))
            ->modalDescription(fn (ServiceUser $record): string => ($hint = ServiceUserActions::suggestionLabel($record)) !== null
                ? __('Suggestion: :hint', ['hint' => $hint])
                : __('A manual assignment wins over the automatic match and survives the syncs of the app.'))
            ->schema(fn (ServiceUser $record): array => [
                self::personSelect(),
                Toggle::make('force')
                    ->label(__('Assign anyway'))
                    ->helperText(fn (Get $get): string => implode(' ', self::conflictsFor($record, $get('user_id'))))
                    ->visible(fn (Get $get): bool => self::conflictsFor($record, $get('user_id')) !== []),
            ])
            ->action(function (ServiceUser $record, array $data, Action $action): void {
                $user = self::user($data['user_id']);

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
            ->authorize(self::isAdmin(...))
            ->modalDescription(__('A manual assignment wins over the automatic match and survives the syncs of the app.'))
            ->schema([
                self::personSelect(),
                Toggle::make('force')
                    ->label(__('Assign also the ones that contradict the person'))
                    ->helperText(__('Only if you are sure: another identity, or the identity or email address belongs to someone else.')),
            ])
            ->action(function (Collection $records, array $data): void {
                $user = self::user($data['user_id']);
                $register = app(PersonRegister::class);
                $skipped = 0;

                foreach (self::serviceUsers($records) as $record) {
                    try {
                        $register->assign($record, $user, force: (bool) ($data['force'] ?? false));
                    } catch (PersonLinkConflict) {
                        $skipped++;
                    }
                }

                Notification::make()
                    ->title(__(':assigned assigned to :name, :skipped skipped because they contradict the person.', ['assigned' => $records->count() - $skipped, 'name' => $user->name, 'skipped' => $skipped]))
                    ->status($skipped > 0 ? 'warning' : 'success')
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
            ->authorize(self::isAdmin(...))
            ->visible(fn (ServiceUser $record): bool => $record->user_id !== null || (! $record->hasStoredLink() && self::hasPerson($record)))
            ->requiresConfirmation()
            ->modalDescription(__('The user of the app stays without person (also no automatic match) until you assign or import it again. Nothing changes in the app.'))
            ->action(function (ServiceUser $record): void {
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
            ->authorize(self::isAdmin(...))
            ->requiresConfirmation()
            ->modalDescription(__('The users of the app stay without person (also no automatic match) until you assign or import them again. Nothing changes in the app.'))
            ->action(function (Collection $records): void {
                foreach (self::serviceUsers($records) as $record) {
                    app(PersonRegister::class)->unlink($record);
                }

                Notification::make()->title(__('Detached.'))->success()->send();
            })
            ->deselectRecordsAfterCompletion();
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
            ->authorize(self::isAdmin(...))
            ->action(function (ListServiceUsers $livewire): StreamedResponse {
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
            ->authorize(self::isAdmin(...))
            ->modalDescription(__('Columns :columns (from «Export CSV»). Only service, external_id, person_email and person_name are read; empty person columns leave a line unchanged. With an error nothing is changed.', ['columns' => implode(', ', PersonRegisterCsv::COLUMNS)]))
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
                $file = $data['file'];
                $contents = $file instanceof TemporaryUploadedFile ? (string) file_get_contents($file->getRealPath()) : '';
                $result = app(PersonRegisterCsv::class)->import($contents, dryRun: (bool) $data['dry_run']);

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
            ->getSearchResultsUsing(fn (string $search): array => User::query()
                ->where(fn ($query) => $query->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%'))
                ->orderBy('name')
                ->limit(50)
                ->get()
                ->mapWithKeys(fn (User $user): array => [$user->id => "{$user->name} ({$user->email})"])
                ->all())
            ->getOptionLabelUsing(fn ($value): ?string => ($user = self::user($value, orFail: false)) ? "{$user->name} ({$user->email})" : null)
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
            $lines[] = e("{$skipped['service_user']->email}: {$skipped['reason']}");
        }

        return new HtmlString(implode('<br>', $lines));
    }

    private static function notify(PersonImportResult $result): void
    {
        Notification::make()
            ->title($result->summary())
            ->body(new HtmlString(implode('<br>', array_map(
                fn (array $skipped): string => e("{$skipped['service_user']->email}: {$skipped['reason']}"),
                array_slice($result->skipped, 0, 5),
            ))))
            ->status($result->skipped === [] ? 'success' : 'warning')
            ->send();
    }

    private static function notifyCsv(CsvImportResult $result): void
    {
        Notification::make()
            ->title($result->summary())
            ->body(new HtmlString(implode('<br>', array_map(e(...), array_slice($result->errorLines(), 0, 15)))))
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

    private static function isAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->is_admin;
    }
}
