<?php

namespace App\Filament\Resources\Announcements;

use App\Enums\AnnouncementChannel;
use App\Enums\AnnouncementType;
use App\Models\Announcement;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Throwable;

/**
 * Preview of the current form state (also unsaved changes) per channel and language, roughly as
 * the apps show it: in-app card, banner, push text (title + start of the text) and email.
 */
class AnnouncementPreview
{
    public static function action(): Action
    {
        return Action::make('preview')
            ->label(__('Preview'))
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->modalHeading(__('Preview'))
            ->modalWidth('5xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->modalContent(fn (CreateRecord|EditRecord $livewire): View => view('filament.announcements.preview', self::data(
                $livewire->data ?? [],
                $livewire instanceof EditRecord ? $livewire->getRecord() : null,
            )));
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function data(array $state, mixed $record = null): array
    {
        $announcement = new Announcement;
        $announcement->title = is_array($state['title'] ?? null) ? $state['title'] : [];
        $announcement->body = is_array($state['body'] ?? null) ? $state['body'] : [];
        $announcement->channels = array_values(array_filter((array) ($state['channels'] ?? []), 'is_string'));
        $type = $state['type'] ?? null;
        $type = $type instanceof AnnouncementType ? $type : (AnnouncementType::tryFrom((string) $type) ?? AnnouncementType::Info);
        $link = filled($state['link_url'] ?? null) ? (string) $state['link_url'] : null;
        $image = self::imageUrl($state['image_path'] ?? null, $record instanceof Announcement ? $record : null);

        $languages = [];

        foreach (Announcement::LOCALES as $locale) {
            $title = $announcement->translation('title', $locale);
            $body = $announcement->translation('body', $locale);

            if ($title === null && $body === null) {
                continue;
            }

            $languages[$locale] = [
                'title' => $title ?? '',
                'html' => Announcement::markdownToHtml($body),
                'excerpt' => Announcement::excerptOf($body),
                'push' => Announcement::excerptOf($body, 120),
                'email' => self::email($title ?? '', Announcement::markdownToHtml($body), $link),
            ];
        }

        return [
            'languages' => $languages,
            'type' => $type,
            'channels' => array_map(fn (AnnouncementChannel $channel): array => [
                'channel' => $channel,
                'active' => in_array($channel->value, $announcement->channels, true),
            ], AnnouncementChannel::cases()),
            'link' => $link,
            'image' => $image,
            'names' => ['de' => __('German'), 'en' => __('English')],
        ];
    }

    /**
     * The email as a Laravel app renders it with the default mail layout.
     */
    private static function email(string $title, ?string $html, ?string $link): string
    {
        $message = (new MailMessage)->subject($title)->greeting($title);

        if ($html !== null) {
            $message->line(new HtmlString($html));
        }

        if ($link !== null) {
            $message->action(__('Learn more'), $link);
        }

        $message->line(__('You get this email because you allowed announcements by email. You can turn them off in your profile of the app.'));

        try {
            return (string) $message->render();
        } catch (Throwable) {
            return '';
        }
    }

    private static function imageUrl(mixed $state, ?Announcement $record): ?string
    {
        foreach (is_array($state) ? $state : [$state] as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                try {
                    return $file->temporaryUrl();
                } catch (Throwable) {
                    return null;
                }
            }

            // A stored file: the saved image of the record.
            if (is_string($file) && $file !== '') {
                return $record?->imageUrl();
            }
        }

        return null;
    }
}
