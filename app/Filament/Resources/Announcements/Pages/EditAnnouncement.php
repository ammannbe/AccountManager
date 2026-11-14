<?php

namespace App\Filament\Resources\Announcements\Pages;

use App\Announcements\Announcements;
use App\Enums\AnnouncementTarget;
use App\Filament\Resources\Announcements\AnnouncementPreview;
use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Models\Announcement;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAnnouncement extends EditRecord
{
    protected static string $resource = AnnouncementResource::class;

    /**
     * Services that saw the announcement before the change (removals and webhook).
     *
     * @var list<int>
     */
    protected array $visibleBefore = [];

    protected function getHeaderActions(): array
    {
        return [
            AnnouncementPreview::action(),
            DeleteAction::make()
                ->modalDescription(__('The apps remove it at their next sync.'))
                ->using(function (Announcement $record): bool {
                    app(Announcements::class)->delete($record);

                    return true;
                }),
        ];
    }

    /**
     * Runs before the attributes and the services are saved.
     */
    protected function beforeSave(): void
    {
        /** @var Announcement $announcement */
        $announcement = $this->getRecord();

        $this->visibleBefore = app(Announcements::class)->visibleServiceIds($announcement);
    }

    protected function afterSave(): void
    {
        /** @var Announcement $announcement */
        $announcement = $this->getRecord();

        if ($announcement->target === AnnouncementTarget::All) {
            $announcement->services()->detach();
        }

        app(Announcements::class)->saved($announcement, $this->visibleBefore, 'updated');
    }
}
