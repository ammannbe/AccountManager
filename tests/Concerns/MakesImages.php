<?php

namespace Tests\Concerns;

/**
 * Generated test pictures (no real photos): plain GD images, a JPEG with an EXIF block and an
 * appended payload, and a PNG header that claims a huge size (decompression bomb).
 */
trait MakesImages
{
    protected function pngBytes(int $width = 300, int $height = 200): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 120, 200));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 220, 40, 40));

        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    protected function jpegBytes(int $width = 300, int $height = 200): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 40, 160, 90));

        ob_start();
        imagejpeg($image, null, 90);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    protected function webpBytes(int $width = 120, int $height = 120): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 200, 40));

        ob_start();
        imagewebp($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /**
     * A truecolor PNG (or WebP) whose outer ring is fully transparent and whose centre is an opaque
     * red disc; with $dot only one semi-transparent pixel in an otherwise opaque picture.
     */
    protected function transparentImageBytes(string $format = 'png', int $width = 300, int $height = 300, bool $dot = false): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($image, false);
        imagesavealpha($image, true);

        if ($dot) {
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 30, 120, 200));
            imagesetpixel($image, intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocatealpha($image, 30, 120, 200, 100));
        } else {
            imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
            imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocatealpha($image, 220, 40, 40, 0));
        }

        ob_start();
        $format === 'webp' ? imagewebp($image, null, 90) : imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /**
     * A palette PNG with a transparent colour index (tRNS chunk) instead of an alpha channel.
     */
    protected function palettePngWithTransparency(int $side = 200): string
    {
        $image = imagecreate(max(1, $side), max(1, $side));
        $clear = (int) imagecolorallocate($image, 255, 0, 255);
        imagecolortransparent($image, $clear);
        imagefilledrectangle($image, intdiv($side, 4), intdiv($side, 4), intdiv($side * 3, 4), intdiv($side * 3, 4), (int) imagecolorallocate($image, 20, 160, 60));

        ob_start();
        imagepng($image);
        imagedestroy($image);

        return (string) ob_get_clean();
    }

    /**
     * The GD alpha (0 opaque … 127 transparent) of one pixel of an encoded picture.
     */
    protected function alphaAt(string $bytes, int $x, int $y): int
    {
        $image = imagecreatefromstring($bytes);
        assert($image instanceof \GdImage);
        $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
        imagedestroy($image);

        return $alpha;
    }

    /**
     * A JPEG with an EXIF block (ImageDescription = $marker, Orientation) right after SOI and a
     * payload after the end of the image.
     */
    protected function jpegWithExif(string $marker, int $orientation = 1, string $payload = '<?php echo "payload"; ?>'): string
    {
        $jpeg = $this->jpegBytes();
        $text = $marker."\0";
        $entries = 2;
        $textOffset = 8 + 2 + $entries * 12 + 4;

        $tiff = 'II*'."\0".pack('V', 8)
            .pack('v', $entries)
            .pack('vvVV', 0x010E, 2, strlen($text), $textOffset)
            .pack('vvV', 0x0112, 3, 1).pack('v', $orientation)."\0\0"
            .pack('V', 0)
            .$text;

        $app1 = "Exif\0\0".$tiff;
        $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

        return substr($jpeg, 0, 2).$segment.substr($jpeg, 2).$payload;
    }

    /**
     * Only a PNG header that claims $width × $height pixels (no real pixel data).
     */
    protected function pngHeaderClaiming(int $width, int $height): string
    {
        $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', (string) gzcompress(str_repeat("\0", 64)))
            .$chunk('IEND', '');
    }
}
