<?php

declare(strict_types=1);

namespace Modules\Commerce\Application\Catalog;

/**
 * A small square of a picture from outside (#112). The bytes say what it is (JPEG, PNG, WebP or GIF; an SVG is a document and
 * never one), its size is read from the header before anything is decoded (a tiny file can claim gigabytes), and the result
 * is drawn afresh: nothing the sender wrote is passed on.
 *
 * The size alone doesn't say what decoding costs, and nothing can interrupt it (it runs inside a C library, where the queue
 * worker's timeout isn't heard): a JPEG can hold hundreds of thousands of passes over the whole picture in 10 MB (an hour of
 * work), a PNG gigabytes of packed text. So passes are counted, and only a PNG's picture goes to the decoder.
 */
final class PictureThumbnail
{
    /** Three times the largest place it shows in (56 px), for a phone's screen. */
    public const int SIDE = 168;

    /** Decoding takes about four bytes a pixel: 64 MB at most, within the queue worker's limit. */
    private const int MAX_PIXELS = 16_000_000;

    private const int MAX_SIDE = 12_000;

    /** Passes over the picture in one JPEG: a progressive one has about ten; each takes about 10 ms at 16 million pixels. */
    private const int MAX_PASSES = 100;

    /** Where a phone's EXIF block is looked for: it comes first, or right after a header or two. */
    private const int MAX_SEGMENTS = 20;

    /** Entries read of its list; a phone writes a dozen. */
    private const int MAX_ENTRIES = 200;

    /** What a PNG is drawn from; everything else in it (text, colour profiles, animation) stays outside. */
    private const array PNG_PARTS = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND'];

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
        if ($info[2] === IMAGETYPE_JPEG && substr_count($bytes, "\xFF\xDA") > self::MAX_PASSES) {
            throw new UnreadablePicture('too-many-passes');
        }
        $from = @imagecreatefromstring($info[2] === IMAGETYPE_PNG ? self::pictureOf($bytes) : $bytes);
        if ($from === false) {
            throw new UnreadablePicture('not-a-picture');
        }

        $side = min($width, $height);
        $to = imagecreatetruecolor(self::SIDE, self::SIDE);
        // see-through pictures (a product cut out as PNG) get a white background, as shops show them
        imagefill($to, 0, 0, (int) imagecolorallocate($to, 255, 255, 255));
        imagecopyresampled($to, $from, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), self::SIDE, self::SIDE, $side, $side);

        if ($info[2] === IMAGETYPE_JPEG) {
            $to = self::upright($to, self::orientation($bytes));
        }

        ob_start();
        $webp = function_exists('imagewebp') && imagewebp($to, null, 74);
        if (! $webp) {
            ob_clean();
            imagejpeg($to, null, 78);
        }
        $out = (string) ob_get_clean();

        return $out === '' || strlen($out) > 65536 ? throw new UnreadablePicture('not-drawn') : ['mime' => $webp ? 'image/webp' : 'image/jpeg', 'bytes' => $out];
    }

    /**
     * How a phone held the camera: it stores the photo as the sensor saw it, with a number (EXIF, 1 to 8) that says how to
     * turn it. Read here byte by byte, within the first segments and never past the end of one: PHP's exif extension isn't in
     * the image, and it reads far more of a stranger's file than this one number. 1 (as it is) for anything unclear.
     */
    private static function orientation(string $jpeg): int
    {
        for ($at = 2, $segment = 0; $segment < self::MAX_SEGMENTS; $segment++) {
            $head = substr($jpeg, $at, 4);
            if (strlen($head) < 4 || $head[0] !== "\xFF" || $head[1] === "\xDA") {
                return 1; // the picture itself begins, or it isn't a segment
            }
            $size = self::number(substr($head, 2), 'n');
            if ($head[1] === "\xE1" && substr($jpeg, $at + 4, 6) === "Exif\0\0") {
                return self::orientationIn(substr($jpeg, $at + 10, max(0, $size - 8)));
            }
            $at += 2 + max(2, $size);
        }

        return 1;
    }

    /** @param string $tiff the EXIF block, 64 KB at most: its byte order, then a list of 12-byte entries */
    private static function orientationIn(string $tiff): int
    {
        [$short, $long] = str_starts_with($tiff, 'MM') ? ['n', 'N'] : ['v', 'V'];
        $list = self::number(substr($tiff, 4, 4), $long);
        $entries = min(self::number(substr($tiff, $list, 2), $short), self::MAX_ENTRIES);
        for ($i = 0; $i < $entries; $i++) {
            $entry = substr($tiff, $list + 2 + 12 * $i, 12);
            if (strlen($entry) < 12) {
                return 1;
            }
            if (self::number(substr($entry, 0, 2), $short) === 0x0112) {
                $value = self::number(substr($entry, 8, 2), $short);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** @param 'n'|'v'|'N'|'V' $format unpack()'s; 0 when the bytes aren't there */
    private static function number(string $bytes, string $format): int
    {
        $length = in_array($format, ['n', 'v'], true) ? 2 : 4;

        return strlen($bytes) < $length ? 0 : (int) (unpack($format, $bytes)[1] ?? 0);
    }

    /** Turns the thumbnail (small by now, so it costs nothing) the way the photo was taken. */
    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        $turn = match ($orientation) { // against the clock, as GD counts
            3 => 180, 5, 6, 7 => 270, 8 => 90, default => 0,
        };
        $turned = $turn === 0 ? $image : imagerotate($image, $turn, 0);
        if ($turned === false) {
            return $image;
        }
        if (in_array($orientation, [2, 5], true)) {
            imageflip($turned, IMG_FLIP_HORIZONTAL);
        } elseif (in_array($orientation, [4, 7], true)) {
            imageflip($turned, IMG_FLIP_VERTICAL);
        }

        return $turned;
    }

    /** The PNG with nothing but its picture. */
    private static function pictureOf(string $png): string
    {
        $out = substr($png, 0, 8);
        $length = strlen($png);
        for ($at = 8; $at + 12 <= $length; $at += $size) {
            $size = 12 + (int) (unpack('N', $png, $at)[1] ?? 0); // its length, name and checksum
            if (in_array(substr($png, $at + 4, 4), self::PNG_PARTS, true)) {
                $out .= substr($png, $at, $size);
            }
        }

        return $out;
    }
}
