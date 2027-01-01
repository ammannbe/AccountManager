<?php

namespace App\Http\Controllers;

use App\Auth\Permissions;
use App\Avatars\AvatarImage;
use App\Avatars\Avatars;
use App\Avatars\InvalidAvatar;
use App\Enums\AvatarSource;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * The own avatar in the portal (upload, which distributes it, and remove) and the picture itself: never public,
 * only for the person and for staff who may see persons (the panel); the URL carries the version
 * (random file name), so the browser may keep it privately.
 */
class AvatarController extends Controller
{
    public function show(Request $request, User $user, Avatars $avatars): Response
    {
        /** @var User $viewer */
        $viewer = $request->user();

        // Same answer for «not allowed» and «no picture».
        abort_unless($viewer->is($user) || Gate::forUser($viewer)->allows(Permissions::VIEW_PERSONS), 404);

        $image = $avatars->contents($user);
        abort_if($image === null, 404);

        $etag = '"'.$avatars->version($user).'"';
        $current = $request->query('v') === $avatars->version($user);
        $headers = [
            // JPEG or PNG (transparent uploads), told by the stored bytes, not by the file name.
            'Content-Type' => AvatarImage::mimeType($image),
            'Cache-Control' => $current ? 'private, max-age=31536000, immutable' : 'private, no-cache',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="avatar.'.AvatarImage::extension($image).'"',
        ];

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response($image, 200, $headers);
    }

    public function update(Request $request, Avatars $avatars): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $request->validate([
            'avatar' => ['required', 'file', 'max:'.(int) config('avatars.max_upload_kb', 5120)],
        ], [], [
            'avatar' => __('Picture'),
        ]);

        /** @var UploadedFile $file */
        $file = $request->file('avatar');

        try {
            // Checked by its content and re-encoded; the uploaded file itself is never stored.
            $avatars->store($user, (string) $file->get(), AvatarSource::Person);
        } catch (InvalidAvatar $invalid) {
            return back()->withErrors(['avatar' => $invalid->getMessage()]);
        }

        return redirect()->route('profile')->with('status', __('Your picture has been saved. Your services get it in a few minutes.'));
    }

    public function destroy(Request $request, Avatars $avatars): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $avatars->remove($user);

        return redirect()->route('profile')->with('status', __('Your picture has been removed.'));
    }
}
