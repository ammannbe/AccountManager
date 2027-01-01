<?php

return [

    /*
    | Person avatars (App\Avatars). Uploads are checked by their content (JPEG, PNG, WebP), re-encoded
    | to a square JPEG (PNG when a PNG/WebP is transparent) and stored on the private disk; the original file is never kept.
    */

    // Largest accepted upload in kilobytes.
    'max_upload_kb' => (int) env('AVATAR_MAX_UPLOAD_KB', 5120),

    // Largest accepted image in pixels (width × height), checked before decoding (decompression bombs).
    'max_pixels' => (int) env('AVATAR_MAX_PIXELS', 25_000_000),

    // Smallest accepted side in pixels.
    'min_side' => 64,

    // Side of the stored square and the JPEG quality (transparent PNGs are stored losslessly).
    'size' => 512,

    'quality' => 85,

    // Disk and folder (private: served only by the authenticated avatars.show route).
    'disk' => 'local',

    'directory' => 'avatars',

];
