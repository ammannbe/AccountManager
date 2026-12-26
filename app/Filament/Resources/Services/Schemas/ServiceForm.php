<?php

namespace App\Filament\Resources\Services\Schemas;

use App\Connectors\ConnectorRegistry;
use App\Connectors\Emby\EmbyClient;
use App\Connectors\Emby\EmbyTemplate;
use App\Connectors\EmbyConnector;
use App\Enums\ServiceType;
use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use App\Models\Service;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;

class ServiceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Service'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))->required()->maxLength(255),
                        TextInput::make('key')
                            ->label(__('Key'))
                            ->helperText(fn (Get $get): string => __('Used in the registration link, e.g. /register/recipes.').' '.__('Entry URL for the app (AUTH_OIDC_ENTRY_URL): :url', [
                                'url' => self::entryUrl($get('key')),
                            ]))
                            ->live(onBlur: true)
                            ->required()
                            ->alphaDash()
                            ->maxLength(50)
                            // "sent" is taken by /register/sent.
                            ->notIn(['sent'])
                            ->unique(ignoreRecord: true),
                        TextInput::make('url')->label(__('URL'))->url()->maxLength(255),
                        TextInput::make('login_url')
                            ->label(__('Login URL'))
                            ->helperText(__('Optional: starts the login of the service, e.g. https://recipes.example.com/auth/oidc/redirect. "Open" in the portal uses it instead of the URL.'))
                            ->url()
                            ->maxLength(255),
                        Select::make('type')->label(__('Type'))->options(ServiceType::class)->default(ServiceType::Oidc)->required(),
                        Textarea::make('description')->label(__('Description'))->columnSpanFull(),
                    ]),
                Section::make(__('Access'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('access_group')
                            ->label(__('Group in the identity provider'))
                            ->helperText(__('Active accounts get this group (e.g. svc-recipes); restrict the OIDC client to it.'))
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('admin_group')
                            ->label(__('Admin group in the identity provider'))
                            ->helperText(__('Optional: active accounts marked as admin get this group (e.g. svc-recipes-admin), for apps with AUTH_ADMIN_SOURCE=account-manager.'))
                            ->maxLength(255)
                            ->different('access_group')
                            ->unique(ignoreRecord: true),
                        TextInput::make('position')->label(__('Position'))->numeric()->default(0)->required(),
                        Toggle::make('self_signup')->label(__('Self-registration'))->helperText(__('Anybody may register for this service.')),
                        Toggle::make('requires_approval')->label(__('Requires approval'))->helperText(__('An admin has to approve new accounts.')),
                        Toggle::make('requires_email')
                            ->label(__('Requires an email address'))
                            ->helperText(__('On: only persons with a confirmed email address or a login get an account. Off: also persons who are only listed (without an address), e.g. for services set up by hand.'))
                            ->default(true),
                        Toggle::make('moderators_may_grant')
                            ->label(__('Moderators may grant access'))
                            ->helperText(__('On: moderators from level 2 may grant and approve access to this service. Off: only admins. Admins can always grant.'))
                            ->default(false),
                        Toggle::make('invitation_default')
                            ->label(__('Preselected in invitations'))
                            ->helperText(__('On: new invitations offer this service preselected; the person inviting can change it per invitation. Moderators only offer services with «Moderators may grant access».'))
                            ->default(false),
                        Toggle::make('visible')->label(__('Visible in the portal'))->default(true),
                    ]),
                Section::make(__('Connector'))
                    ->description(__('What happens in the service when access is granted, suspended or removed. The group in the identity provider is synced in any case.'))
                    ->columns(2)
                    ->schema([
                        Select::make('connector')
                            ->label(__('Connector'))
                            ->options(fn (): array => app(ConnectorRegistry::class)->options())
                            ->default(ConnectorRegistry::DEFAULT)
                            ->required()
                            ->live()
                            ->columnSpanFull(),
                        TextInput::make('connector_config.base_url')
                            ->label(fn (Get $get): string => $get('connector') === EmbyConnector::KEY ? __('Emby URL') : __('Wizarr URL'))
                            ->helperText(fn (Get $get): string => $get('connector') === EmbyConnector::KEY
                                ? __('Reachable from the AccountManager, e.g. http://emby:8096 or https://emby.example.com (http or https only; redirects are not followed).')
                                : __('Reachable from the AccountManager, e.g. https://invite.example.com or an internal address.'))
                            ->url()
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && $value !== '' && ! EmbyClient::validBaseUrl($value)) {
                                    $fail(__('Only http(s) addresses without credentials, query or fragment.'));
                                }
                            })
                            ->required()
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => in_array($get('connector'), ['wizarr', EmbyConnector::KEY], true)),
                        TextInput::make('connector_config.public_url')
                            ->label(fn (Get $get): string => $get('connector') === EmbyConnector::KEY ? __('Public Emby URL') : __('Public Wizarr URL'))
                            ->helperText(fn (Get $get): string => $get('connector') === EmbyConnector::KEY
                                ? __('Optional: where «Open» in the portal leads if the Emby URL is internal; empty = the URL of the service.')
                                : __('Optional: base of the invitation links if the Wizarr URL is internal.'))
                            ->url()
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => in_array($get('connector'), ['wizarr', EmbyConnector::KEY], true)),
                        TextInput::make('connector_api_key')
                            ->label(__('API key'))
                            ->helperText(fn (?Service $record, Get $get): string => match (true) {
                                $record !== null && filled($record->connectorSetting('api_key')) && $record->connector === $get('connector') => __('Set. Leave empty to keep it.'),
                                $get('connector') === EmbyConnector::KEY => __('Emby dashboard → Advanced → API keys. Stored encrypted, never shown again.'),
                                default => __('Wizarr → Settings → API keys.'),
                            })
                            ->password()
                            ->required(fn (?Service $record, Get $get): bool => $record === null || blank($record->connectorSetting('api_key')) || $record->connector !== $get('connector'))
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => in_array($get('connector'), ['wizarr', EmbyConnector::KEY], true)),
                        TextInput::make('connector_config.template_user')
                            ->label(__('Template user'))
                            ->helperText(__('Name or id of a (disabled) Emby user whose libraries, permissions, parental control and languages new users get, e.g. 0_VORLAGE. Never copied: the admin flag.'))
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => $get('connector') === EmbyConnector::KEY),
                        Toggle::make('connector_config.use_snapshot')
                            ->label(__('Use the snapshot'))
                            ->helperText(__('On: new users always get the stored snapshot («Capture template»). Off: the template user is read live; the snapshot is only used if the template user does not exist.'))
                            ->default(false)
                            ->visible(fn (Get $get): bool => $get('connector') === EmbyConnector::KEY),
                        TagsInput::make('connector_config.hidden_users')
                            ->label(__('Hidden Emby users'))
                            ->helperText(__('Optional: Emby user names not listed in «Users per service», e.g. service or admin accounts. The template user is always hidden.'))
                            ->nestedRecursiveRules(['string', 'max:255'])
                            ->visible(fn (Get $get): bool => $get('connector') === EmbyConnector::KEY),
                        TextEntry::make('template_snapshot')
                            ->label(__('Snapshot of the template'))
                            ->state(fn (?Service $record): HtmlString|string => self::snapshotSummary($record))
                            ->columnSpanFull()
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'edit' && $get('connector') === EmbyConnector::KEY),
                        TextInput::make('connector_config.server_id')
                            ->label(__('Server ID in Wizarr'))
                            ->helperText(__('Id of the media server in Wizarr (GET /api/servers).'))
                            ->integer()
                            ->minValue(1)
                            ->required()
                            ->visible(fn (Get $get): bool => $get('connector') === 'wizarr'),
                        TagsInput::make('connector_config.library_ids')
                            ->label(__('Library IDs'))
                            ->helperText(__('Optional: Wizarr ids of the libraries (GET /api/libraries); empty = all enabled libraries.'))
                            ->nestedRecursiveRules(['integer', 'min:1'])
                            ->visible(fn (Get $get): bool => $get('connector') === 'wizarr'),
                        Select::make('connector_config.expires_in_days')
                            ->label(__('Invitation valid for'))
                            ->options([1 => __('1 day'), 7 => __('7 days'), 30 => __('30 days')])
                            ->placeholder(__('Unlimited'))
                            ->visible(fn (Get $get): bool => $get('connector') === 'wizarr'),
                        TextInput::make('connector_config.duration')
                            ->label(__('Access duration (days)'))
                            ->helperText(__('Optional: Wizarr ends the access after this many days; empty = unlimited.'))
                            ->integer()
                            ->minValue(1)
                            ->visible(fn (Get $get): bool => $get('connector') === 'wizarr'),
                        Toggle::make('connector_config.allow_downloads')
                            ->label(__('Allow downloads'))
                            ->visible(fn (Get $get): bool => $get('connector') === 'wizarr'),
                        Toggle::make('connector_config.allow_live_tv')
                            ->label(__('Allow live TV'))
                            ->visible(fn (Get $get): bool => $get('connector') === 'wizarr'),
                        Toggle::make('connector_config.suspend_linked_users')
                            ->label(__('Also disable linked users'))
                            ->helperText(fn (Get $get): string => $get('connector') === EmbyConnector::KEY
                                ? __('Users linked by "ID in the service" (or adopted from Wizarr) were not created by the connector and are never deleted. Off: suspending leaves them enabled in Emby and mails the admins to disable them by hand. On: suspending disables them in Emby as well (Emby administrators never).')
                                : __('Users linked by "ID in the service" were not created by the connector. Off: suspending leaves them in Wizarr and mails the admins to disable them by hand; removing the access never deletes them. On: suspending disables them in Wizarr; caution, Wizarr deletes a user (with the account in the media server) if the disable fails or the server cannot disable users.'))
                            ->default(false)
                            ->columnSpanFull()
                            ->visible(fn (Get $get): bool => in_array($get('connector'), ['wizarr', EmbyConnector::KEY], true)),
                        Textarea::make('connector_config.instructions')
                            ->label(__('Instructions for the user'))
                            ->helperText(__('Shown in the portal to users with access, e.g. where and how to log in. No passwords.'))
                            ->maxLength(2000)
                            ->columnSpanFull()
                            ->visible(fn (Get $get): bool => $get('connector') === 'manual'),
                    ]),
                Section::make(__('Webhooks and API'))
                    ->description(__('Connected apps get signed webhooks (households, entitlements, deleted users) and call the API with the service key and the secret (see docs/HOUSEHOLDS-API.md, docs/ENTITLEMENTS-API.md and docs/SERVICE-USERS-API.md).'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('webhook_url')
                            ->label(__('Webhook URL'))
                            ->helperText(__('e.g. https://recipes.example.com/api/account-manager/webhook'))
                            ->url()
                            ->maxLength(255),
                        TextEntry::make('secret_state')
                            ->label(__('Secret'))
                            ->state(fn (?Service $record): string => $record?->secret_created_at
                                ? __('Set on :date', ['date' => $record->secret_created_at->isoFormat('LLL')])
                                : __('Not set yet: generate it with the button at the top.')),
                        TextEntry::make('reported_users')
                            ->label(__('Reported users'))
                            ->visibleOn('edit')
                            ->state(fn (?Service $record): string => self::reportedUsers($record))
                            ->url(fn (?Service $record): ?string => $record ? ServiceUserResource::getUrl('index', ['tableFilters' => ['service' => ['value' => $record->id]]]) : null),
                    ]),
            ]);
    }

    /**
     * Where the apps' "Log in with …" buttons should lead (ServiceEntryController).
     */
    public static function entryUrl(mixed $key): string
    {
        return is_string($key) && $key !== '' ? route('services.open', ['service' => $key]) : url('services/<key>/open');
    }

    /**
     * What the stored template snapshot holds (no secrets), as a small list.
     */
    public static function snapshotSummary(?Service $record): HtmlString|string
    {
        $snapshot = $record ? EmbyTemplate::stored($record) : null;

        if ($snapshot === null) {
            return (string) __('None yet: save the template user, then «Capture template».');
        }

        $lines = collect(EmbyTemplate::summary($snapshot))
            ->map(fn (string $value, string $label): string => '<li><strong>'.e($label).':</strong> '.e($value).'</li>')
            ->implode('');

        return new HtmlString('<ul class="space-y-0.5 text-sm">'.$lines.'</ul>');
    }

    /**
     * How many users the app reported and how many of them are linked to the identity provider.
     */
    public static function reportedUsers(?Service $record): string
    {
        $total = $record?->serviceUsers()->count() ?? 0;

        if ($record === null || $total === 0) {
            return (string) __('None yet (the app reports its users through the API, see docs/SERVICE-USERS-API.md).');
        }

        $linked = $record->serviceUsers()->whereNotNull('oidc_sub')->count();

        return (string) __(':total reported, :linked linked (:percent %)', ['total' => $total, 'linked' => $linked, 'percent' => (int) round($linked / $total * 100)]);
    }

    /**
     * The form gets the connector config without the API key (it never goes to the browser).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fillConnector(array $data, Service $record): array
    {
        $data['connector_config'] = Arr::except($record->connector_config ?? [], ['api_key', 'template_snapshot']);

        return $data;
    }

    /**
     * Puts a new API key into the config or keeps the stored one.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function saveConnector(array $data, ?Service $record = null): array
    {
        $config = array_filter((array) ($data['connector_config'] ?? []), fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []);
        $apiKey = trim((string) ($data['connector_api_key'] ?? ''));
        $connector = $data['connector'] ?? null;
        // Stored values only count for the same connector (a Wizarr key is no Emby key).
        $same = $record !== null && $record->connector === $connector;

        if (in_array($connector, ['wizarr', EmbyConnector::KEY], true)) {
            $config['api_key'] = $apiKey !== '' ? $apiKey : ($same ? $record->connectorSetting('api_key') : null);
        }

        // The snapshot is only written by «Capture template», never by the form.
        if ($connector === EmbyConnector::KEY && $same) {
            $config['template_snapshot'] = $record->connectorSetting('template_snapshot');
        }

        unset($data['connector_api_key']);
        $data['connector_config'] = array_filter($config, fn (mixed $value): bool => $value !== null) ?: null;

        return $data;
    }
}
