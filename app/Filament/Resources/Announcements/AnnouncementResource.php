<?php

namespace App\Filament\Resources\Announcements;

use App\Enums\AnnouncementChannel;
use App\Enums\AnnouncementStatus;
use App\Enums\AnnouncementTarget;
use App\Enums\AnnouncementType;
use App\Filament\Concerns\AdminOnly;
use App\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Resources\Announcements\Pages\EditAnnouncement;
use App\Filament\Resources\Announcements\Pages\ListAnnouncements;
use App\Filament\Resources\Announcements\RelationManagers\DeliveriesRelationManager;
use App\Models\Announcement;
use App\Models\Service;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Announcements for the apps (docs/ANNOUNCEMENTS-API.md): title and Markdown body in de/en, all or
 * selected services, channels, schedule, optional link and image. Saving goes through
 * App\Announcements\Announcements (webhook, removals) in the pages.
 */
class AnnouncementResource extends Resource
{
    use AdminOnly;

    protected static ?string $model = Announcement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?int $navigationSort = 6;

    public static function getModelLabel(): string
    {
        return __('Announcement');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Announcements');
    }

    public static function form(Schema $schema): Schema
    {
        $primary = Announcement::primaryLocale();
        $languages = ['de' => __('German'), 'en' => __('English')];

        return $schema->components([
            Tabs::make('languages')
                ->columnSpanFull()
                ->tabs(array_map(fn (string $locale): Tab => Tab::make($languages[$locale])
                    ->schema([
                        TextInput::make("title.{$locale}")
                            ->label(__('Title'))
                            ->maxLength(150)
                            ->required($locale === $primary)
                            ->requiredWith("body.{$locale}"),
                        MarkdownEditor::make("body.{$locale}")
                            ->label(__('Text'))
                            ->helperText(__('Markdown. Push notifications and the banner use the start of the text without formatting.'))
                            ->maxLength(10000)
                            ->required($locale === $primary)
                            ->requiredWith("title.{$locale}")
                            ->disableToolbarButtons(['attachFiles', 'table']),
                    ]), $primary === 'de' ? ['de', 'en'] : ['en', 'de'])),
            Section::make(__('Delivery'))
                ->columns(2)
                ->schema([
                    Select::make('type')->label(__('Type'))->options(AnnouncementType::class)->required()->default(AnnouncementType::Info),
                    ToggleButtons::make('target')
                        ->label(__('For'))
                        ->options(AnnouncementTarget::class)
                        ->inline()
                        ->required()
                        ->default(AnnouncementTarget::All)
                        ->live(),
                    Select::make('services')
                        ->label(__('Services'))
                        ->relationship('services', 'name', fn (Builder $query) => $query->orderBy('position')->orderBy('name'))
                        ->multiple()
                        ->preload()
                        ->visible(fn (Get $get): bool => self::targetsSelected($get('target')))
                        ->required(fn (Get $get): bool => self::targetsSelected($get('target')))
                        ->columnSpanFull(),
                    CheckboxList::make('channels')
                        ->label(__('Channels'))
                        ->options(AnnouncementChannel::class)
                        ->descriptions(array_combine(
                            array_map(fn (AnnouncementChannel $channel): string => $channel->value, AnnouncementChannel::cases()),
                            array_map(fn (AnnouncementChannel $channel): string => $channel->getDescription(), AnnouncementChannel::cases()),
                        ))
                        ->required()
                        ->minItems(1)
                        ->default([AnnouncementChannel::InApp->value])
                        ->columns(2)
                        ->columnSpanFull(),
                    DateTimePicker::make('publish_at')
                        ->label(__('Publish at'))
                        ->seconds(false)
                        ->helperText(__('Empty: draft. A time in the future schedules it; the apps get it once the time has passed.')),
                    DateTimePicker::make('expires_at')
                        ->label(__('Expires at'))
                        ->seconds(false)
                        ->after('publish_at')
                        ->helperText(__('Optional. The apps hide it afterwards.')),
                ]),
            Section::make(__('Link and image'))
                ->columns(2)
                ->collapsible()
                ->schema([
                    TextInput::make('link_url')->label(__('Link (URL)'))->url()->maxLength(2048)->placeholder('https://…')->helperText(__('Optional, e.g. to the help page of the feature.')),
                    FileUpload::make('image_path')
                        ->label(__('Image'))
                        ->image()
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                        ->maxSize(2048)
                        ->disk(Announcement::IMAGE_DISK)
                        ->directory('announcements')
                        ->visibility('private')
                        ->helperText(__('Optional, at most 2 MB (JPEG, PNG, WebP, GIF).')),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('services')->withSum('deliveries', 'sent'))
            ->columns([
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->state(fn (Announcement $record): string => $record->localized('title'))
                    ->searchable(query: fn (Builder $query, string $search) => $query->where('title', 'like', '%'.$search.'%'))
                    ->wrap(),
                TextColumn::make('type')->label(__('Type'))->badge(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->state(fn (Announcement $record): AnnouncementStatus => $record->status())
                    ->badge(),
                TextColumn::make('target')
                    ->label(__('For'))
                    ->state(fn (Announcement $record): string => $record->target === AnnouncementTarget::All
                        ? __('All services')
                        : $record->services->pluck('name')->join(', ')),
                TextColumn::make('channels')
                    ->label(__('Channels'))
                    ->state(fn (Announcement $record): array => array_map(fn (AnnouncementChannel $channel): string => $channel->getLabel(), $record->channelEnums()))
                    ->badge(),
                TextColumn::make('publish_at')->label(__('Publish at'))->dateTime('d.m.Y H:i')->sortable()->placeholder('–'),
                TextColumn::make('expires_at')->label(__('Expires at'))->dateTime('d.m.Y H:i')->sortable()->placeholder('–'),
                TextColumn::make('deliveries_sum_sent')->label(__('Sent'))->numeric()->placeholder('–')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(AnnouncementStatus::class)
                    ->query(fn (Builder $query, array $data): Builder => self::whereStatus($query, AnnouncementStatus::tryFrom((string) ($data['value'] ?? '')))),
                SelectFilter::make('type')->label(__('Type'))->options(AnnouncementType::class),
                SelectFilter::make('service')
                    ->label(__('Service'))
                    ->options(fn (): array => Service::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => self::whereService($query, filled($data['value'] ?? null) ? Service::query()->whereKey($data['value'])->first() : null)),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            DeliveriesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnnouncements::route('/'),
            'create' => CreateAnnouncement::route('/create'),
            'edit' => EditAnnouncement::route('/{record}/edit'),
        ];
    }

    /**
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    private static function whereStatus(Builder $query, ?AnnouncementStatus $status): Builder
    {
        return $status === null ? $query : $query->status($status);
    }

    /**
     * @param  Builder<Announcement>  $query
     * @return Builder<Announcement>
     */
    private static function whereService(Builder $query, ?Service $service): Builder
    {
        return $service === null ? $query : $query->forService($service);
    }

    private static function targetsSelected(mixed $target): bool
    {
        return ($target instanceof AnnouncementTarget ? $target : AnnouncementTarget::tryFrom((string) $target)) === AnnouncementTarget::Selected;
    }
}
