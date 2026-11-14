<?php

namespace App\Http\Controllers;

use App\Enums\AnnouncementStatus;
use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Public image of an announcement for the apps (image_url in docs/ANNOUNCEMENTS-API.md). Drafts and
 * scheduled announcements only for admins (preview), so images do not leak before publishing.
 */
class AnnouncementImageController extends Controller
{
    public function __invoke(Request $request, string $uuid): StreamedResponse
    {
        $announcement = Announcement::query()->where('uuid', $uuid)->first();
        $disk = Storage::disk(Announcement::IMAGE_DISK);

        abort_if($announcement === null || $announcement->image_path === null || ! $disk->exists($announcement->image_path), 404);

        $released = in_array($announcement->status(), [AnnouncementStatus::Published, AnnouncementStatus::Expired], true);
        abort_unless($released || $request->user()?->is_admin, 404);

        return $disk->response($announcement->image_path, headers: [
            'Cache-Control' => $released ? 'public, max-age=86400' : 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
