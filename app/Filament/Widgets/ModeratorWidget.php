<?php

namespace App\Filament\Widgets;

use App\Auth\Permissions;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\ServiceUsers\ServiceUserResource;
use App\Filament\Resources\Users\UserResource;
use Filament\Widgets\Widget;

/**
 * Dashboard card for moderators: their level and what it allows. Level 1 has nothing to open yet
 * (the invitations follow), so the card says so instead of an empty panel.
 */
class ModeratorWidget extends Widget
{
    protected static ?int $sort = 1;

    // Rendered with the page: for level 1 it is the only content.
    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.moderator';

    public static function canView(): bool
    {
        return Permissions::level(Permissions::actor()) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $level = Permissions::level(Permissions::actor());

        return [
            'level' => $level,
            'levels' => array_filter(ModeratorLevel::cases(), fn (ModeratorLevel $case): bool => $level?->includes($case) ?? false),
            'invitationsPending' => $level === ModeratorLevel::Invite,
            'links' => $level?->includes(ModeratorLevel::Manage) ? [
                ['label' => UserResource::getPluralModelLabel(), 'url' => UserResource::getUrl()],
                ['label' => ServiceUserResource::getPluralModelLabel(), 'url' => ServiceUserResource::getUrl()],
            ] : [],
        ];
    }
}
