<?php

namespace App\Filament\Resources\Announcements\Pages;

use App\Announcements\Announcements;
use App\Enums\AnnouncementTarget;
use App\Filament\Resources\Announcements\AnnouncementPreview;
use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Models\Announcement;
use Filament\Resources\Pages\CreateRecord;

class CreateAnnouncement extends CreateRecord
{
    protected static string $resource = AnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AnnouncementPreview::action(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'created_by' => auth()->id()];
    }

    /**
     * Webhook to the services that see it now (nothing for drafts and scheduled announcements).
     */
    protected function afterCreate(): void
    {
        /** @var Announcement $announcement */
        $announcement = $this->getRecord();

        if ($announcement->target === AnnouncementTarget::All) {
            $announcement->services()->detach();
        }

        app(Announcements::class)->saved($announcement, [], 'created');
    }
}
