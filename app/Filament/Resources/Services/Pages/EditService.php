<?php

namespace App\Filament\Resources\Services\Pages;

use App\Auth\Permissions;
use App\Connectors\ConnectorException;
use App\Connectors\Emby\EmbyTemplate;
use App\Connectors\EmbyConnector;
use App\Connectors\VaultwardenConnector;
use App\Filament\Resources\Services\Schemas\ServiceForm;
use App\Filament\Resources\Services\ServiceResource;
use App\Models\Service;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class EditService extends EditRecord
{
    protected static string $resource = ServiceResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Service $record */
        $record = $this->getRecord();

        return ServiceForm::fillConnector($data, $record);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Service $record */
        $record = $this->getRecord();

        return ServiceForm::saveConnector($data, $record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rotateSecret')
                ->label(fn (Service $record): string => $record->secret_created_at ? __('Rotate secret') : __('Generate secret'))
                ->icon(Heroicon::OutlinedKey)
                ->color('gray')
                ->requiresConfirmation()
                ->modalDescription(fn (Service $record): string => $record->secret_created_at
                    ? __('The current secret stops working right away: webhooks to the app and its API calls fail until the new one is set there.')
                    : __('The secret is shown only once.'))
                ->action(function (Service $record): void {
                    $this->replaceMountedAction('showSecret', ['secret' => $record->rotateSecret()]);
                }),
            Action::make('embyTestConnection')
                ->label(__('Test connection'))
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->authorize(fn (): bool => Permissions::isAdmin())
                ->visible(fn (Service $record): bool => $record->connector === EmbyConnector::KEY)
                ->action(function (Service $record): void {
                    Permissions::authorize(Permissions::ADMINISTER);

                    try {
                        $result = app(EmbyConnector::class)->testConnection($record);
                    } catch (ConnectorException $exception) {
                        Notification::make()->title(__('No connection to Emby'))->body(self::safeMessage($exception))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('Connected with :server', ['server' => $result['server']]))
                        ->body(__('Emby :version, :count user(s).', ['version' => $result['version'], 'count' => $result['users']]))
                        ->success()
                        ->send();
                }),
            Action::make('embyCaptureTemplate')
                ->label(__('Capture template'))
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->authorize(fn (): bool => Permissions::isAdmin())
                ->visible(fn (Service $record): bool => $record->connector === EmbyConnector::KEY)
                ->requiresConfirmation()
                ->modalDescription(fn (Service $record): string => __('Reads the template user «:user» from Emby once and stores its settings (libraries, permissions, parental control, languages) encrypted as the snapshot. Uses the saved settings: save changes first.', [
                    'user' => (string) $record->connectorSetting('template_user', '–'),
                ]))
                ->action(function (Service $record): void {
                    Permissions::authorize(Permissions::ADMINISTER);

                    try {
                        $snapshot = app(EmbyConnector::class)->captureTemplate($record);
                    } catch (ConnectorException $exception) {
                        Notification::make()->title(__('Template not captured'))->body(self::safeMessage($exception))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('Template captured: :user', ['user' => $snapshot['source_name']]))
                        ->body(new HtmlString('<ul>'.collect(EmbyTemplate::summary($snapshot))->map(fn (string $value, string $label): string => '<li>'.e($label).': '.e($value).'</li>')->implode('').'</ul>'))
                        ->success()
                        ->persistent()
                        ->send();
                }),
            Action::make('vaultwardenTestConnection')
                ->label(__('Test connection'))
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->authorize(fn (): bool => Permissions::isAdmin())
                ->visible(fn (Service $record): bool => $record->connector === VaultwardenConnector::KEY)
                ->action(function (Service $record): void {
                    Permissions::authorize(Permissions::ADMINISTER);

                    try {
                        $result = app(VaultwardenConnector::class)->testConnection($record);
                    } catch (ConnectorException $exception) {
                        Notification::make()->title(__('No connection to Vaultwarden'))->body(self::safeMessage($exception))->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('Connected with Vaultwarden'))
                        ->body(__('Admin login works: :count user(s), :invited of them invited and not registered yet.', ['count' => $result['users'], 'invited' => $result['invited']]))
                        ->success()
                        ->send();
                }),
            DeleteAction::make(),
        ];
    }

    /**
     * The error without anything that could be a secret (the client never puts the key into a message).
     */
    private static function safeMessage(ConnectorException $exception): string
    {
        return Str::limit($exception->getMessage(), 300);
    }

    /**
     * Shows the new secret once (opened by rotateSecret); it is stored encrypted and never displayed again.
     */
    public function showSecretAction(): Action
    {
        return Action::make('showSecret')
            ->modalHeading(__('New secret'))
            ->modalDescription(__('Copy it now into the configuration of the app (e.g. ACCOUNT_MANAGER_SECRET); it is not shown again.'))
            ->schema(fn (array $arguments): array => [
                TextEntry::make('key')->label(__('Key'))->state($this->getRecord()->getAttribute('key'))->copyable()->fontFamily('mono'),
                TextEntry::make('secret')->label(__('Secret'))->state($arguments['secret'] ?? '')->copyable()->fontFamily('mono'),
            ])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'));
    }
}
