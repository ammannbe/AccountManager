<?php

namespace App\Avatars;

use finfo;
use GdImage;

/**
 * Turns an uploaded (or imported) picture into the stored avatar: checks the content (not the file
 * name or the browser's type), refuses images too large to decode safely, applies the EXIF
 * orientation, crops the centre square and re-encodes it with GD: as a PNG with its alpha channel
 * when a PNG/WebP really is transparent there (see docs/decisions/0026), otherwise as a JPEG. Nothing
 * of the original survives (no EXIF/GPS, no comments, no appended payload): only the decoded pixels
 * are written.
 */
class AvatarImage
{
    public const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public const JPEG = 'image/jpeg';

    public const PNG = 'image/png';

    /**
     * The type of a stored avatar by its first bytes (only PNG or JPEG are ever stored; older avatars
     * are all JPEG).
     */
    public static function mimeType(string $bytes): string
    {
        return str_starts_with($bytes, "\x89PNG\r\n\x1a\n") ? self::PNG : self::JPEG;
    }

    public static function extension(string $bytes): string
    {
        return self::mimeType($bytes) === self::PNG ? 'png' : 'jpg';
    }

    /**
     * @throws InvalidAvatar
     */
    public static function normalize(string $bytes): string
    {
        $maxBytes = (int) config('avatars.max_upload_kb', 5120) * 1024;

        if ($bytes === '') {
            throw InvalidAvatar::because(__('The file is empty.'));
        }

        if (strlen($bytes) > $maxBytes) {
            throw InvalidAvatar::because(__('The picture may be at most :size MB.', ['size' => round($maxBytes / 1024 / 1024, 1)]));
        }

        $type = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if (! in_array($type, self::TYPES, true)) {
            throw InvalidAvatar::because(__('Only JPEG, PNG or WebP pictures are accepted.'));
        }

        // Only the header: the pixel count is checked before anything is decoded.
        $info = @getimagesizefromstring($bytes);

        if ($info === false || $info['mime'] !== $type) {
            throw InvalidAvatar::because(__('The picture could not be read.'));
        }

        [$width, $height] = [(int) $info[0], (int) $info[1]];
        $minSide = (int) config('avatars.min_side', 64);

        if ($width < $minSide || $height < $minSide) {
            throw InvalidAvatar::because(__('The picture must be at least :size × :size pixels.', ['size' => $minSide]));
        }

        if ($width * $height > (int) config('avatars.max_pixels', 25_000_000)) {
            throw InvalidAvatar::because(__('The picture has too many pixels.'));
        }

        $image = self::decode($bytes, $width, $height);

        try {
            $image = self::orient($image, $bytes, $type);

            return self::encode($image, $type !== 'image/jpeg');
        } finally {
            imagedestroy($image);
        }
    }

    private static function decode(string $bytes, int $width, int $height): GdImage
    {
        // GD keeps 4 bytes per pixel plus some overhead; make room for the allowed maximum only.
        $needed = $width * $height * 5 + 64 * 1024 * 1024;
        $limit = self::bytes((string) ini_get('memory_limit'));

        if ($limit > 0 && $limit < memory_get_usage() + $needed) {
            ini_set('memory_limit', (string) (memory_get_usage() + $needed));
        }

        $image = @imagecreatefromstring($bytes);

        if (! $image instanceof GdImage) {
            throw InvalidAvatar::because(__('The picture could not be read.'));
        }

        return $image;
    }

    /**
     * Photos from phones store the rotation in EXIF; the pixels are turned, the EXIF block is not kept.
     */
    private static function orient(GdImage $image, string $bytes, string $type): GdImage
    {
        if ($type !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if ($rotated instanceof GdImage && $rotated !== $image) {
            imagedestroy($image);

            return $rotated;
        }

        return $image;
    }

    private static function encode(GdImage $image, bool $mayBeTransparent): string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $side = min($width, $height);
        $size = max(16, (int) config('avatars.size', 512));

        $square = imagecreatetruecolor($size, $size);

        try {
            if ($mayBeTransparent) {
                // Copy the alpha channel as it is (no blending onto a background).
                imagealphablending($square, false);
                imagefill($square, 0, 0, (int) imagecolorallocatealpha($square, 0, 0, 0, 127));
                imagecopyresampled($square, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);

                if (self::hasTransparency($square)) {
                    imagesavealpha($square, true);

                    ob_start();
                    imagepng($square, null, 9);

                    return (string) ob_get_clean();
                }
            } else {
                imagecopyresampled($square, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);
            }

            ob_start();
            imagejpeg($square, null, (int) config('avatars.quality', 85));

            return (string) ob_get_clean();
        } finally {
            imagedestroy($square);
        }
    }

    /**
     * Whether any pixel of the (already scaled) square is not fully opaque. A downscaled copy finds
     * transparent areas quickly; only when it finds none is the whole square checked, so a few
     * transparent pixels are not averaged away. Fully opaque pictures stay JPEG (smaller files).
     */
    private static function hasTransparency(GdImage $square): bool
    {
        $side = imagesx($square);
        $probe = imagecreatetruecolor(32, 32);

        try {
            imagealphablending($probe, false);
            imagecopyresampled($probe, $square, 0, 0, 0, 0, 32, 32, $side, imagesy($square));

            if (self::anyAlpha($probe)) {
                return true;
            }
        } finally {
            imagedestroy($probe);
        }

        return self::anyAlpha($square);
    }

    private static function anyAlpha(GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                // GD alpha: 0 = opaque … 127 = fully transparent.
                if ((imagecolorat($image, $x, $y) >> 24) & 0x7F) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
