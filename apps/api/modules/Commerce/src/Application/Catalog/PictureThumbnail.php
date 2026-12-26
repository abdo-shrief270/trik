<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

/**
 * A small square of a picture from outside (#112). The bytes say what it is (JPEG, PNG, WebP or GIF; an SVG is a document and
 * never one), its size is read from the header before anything is decoded (a tiny file can claim gigabytes), and the result
 * is drawn afresh: nothing the sender wrote is passed on.
 */
final class PictureThumbnail
{
    /** Three times the largest place it shows in (56 px), for a phone's screen. */
    public const int SIDE = 168;

    /** Decoding takes about four bytes a pixel: 64 MB at most, within the queue worker's limit. */
    private const int MAX_PIXELS = 16_000_000;

    private const int MAX_SIDE = 12_000;

    /**
     * @return array{mime: string, bytes: string}
     *
     * @throws UnreadablePicture
     */
    public static function of(string $bytes): array
    {
        if (! function_exists('imagecreatefromstring')) {
            throw new UnreadablePicture('no-image-library');
        }
        $info = $bytes === '' ? false : @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) {
            throw new UnreadablePicture('not-a-picture');
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width > self::MAX_SIDE || $height > self::MAX_SIDE || $width * $height > self::MAX_PIXELS) {
            throw new UnreadablePicture('too-many-pixels');
        }
        $from = @imagecreatefromstring($bytes);
        if ($from === false) {
            throw new UnreadablePicture('not-a-picture');
        }

        $side = min($width, $height);
        $to = imagecreatetruecolor(self::SIDE, self::SIDE);
        // see-through pictures (a product cut out as PNG) get a white background, as shops show them
        imagefill($to, 0, 0, (int) imagecolorallocate($to, 255, 255, 255));
        imagecopyresampled($to, $from, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), self::SIDE, self::SIDE, $side, $side);

        ob_start();
        $webp = function_exists('imagewebp') && imagewebp($to, null, 74);
        if (! $webp) {
            ob_clean();
            imagejpeg($to, null, 78);
        }
        $out = (string) ob_get_clean();

        return $out === '' || strlen($out) > 65536 ? throw new UnreadablePicture('not-drawn') : ['mime' => $webp ? 'image/webp' : 'image/jpeg', 'bytes' => $out];
    }
}
