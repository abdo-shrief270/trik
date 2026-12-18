<?php

declare(strict_types=1);

namespace Modules\Couriers\Infrastructure\Labels;

/**
 * Trik's own shipping label (#195), for couriers that return none: a 100 × 150 mm PDF page per shipment with the
 * tracking number as a Code 128 barcode, the order number, the cash to collect, the pieces, the phone and the
 * governorate. Written by hand (no PDF library): the standard Helvetica font only, so text outside Latin-1 (an Arabic
 * name or street) is left out of the PDF; the printable HTML label carries the full address.
 */
final class LabelPdf
{
    private const W = 283.46; // 100 mm

    private const H = 425.2; // 150 mm

    /** Code 128 bar widths (bar, space, bar, space, bar, space), values 0–106. */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /**
     * One page per label.
     *
     * @param  list<array{courier: string, tracking_number: string, order_number: string, cod: string, pieces: int, phone: string, governorate: string|null, area: string|null, street: string|null, date: string}>  $labels
     */
    public static function render(array $labels): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = [];
        $next = 5;
        foreach ($labels as $label) {
            $stream = self::page($label);
            $contentId = $next++;
            $pageId = $next++;
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents %d 0 R /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> >>', self::W, self::H, $contentId);
            $kids[] = "{$pageId} 0 R";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        return $pdf."trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** @param array{courier: string, tracking_number: string, order_number: string, cod: string, pieces: int, phone: string, governorate: string|null, area: string|null, street: string|null, date: string} $l */
    private static function page(array $l): string
    {
        $out = "0.8 w 10 10 263.46 405.2 re S\n";
        $out .= self::text(20, 395, 16, $l['courier'], bold: true);
        $out .= self::text(20, 377, 9, $l['date']);
        $out .= self::barcode($l['tracking_number'], 20, 300, 243.46, 60);
        $out .= self::text(20, 285, 14, $l['tracking_number'], bold: true);
        $out .= "10 270 m 273.46 270 l S\n";
        $lines = [
            ['Order', $l['order_number']],
            ['Cash on delivery', $l['cod']],
            ['Pieces', (string) $l['pieces']],
            ['Phone', $l['phone']],
            ['Governorate', $l['governorate'] ?? '-'],
            ['Area', $l['area'] ?? ''],
            ['Street', $l['street'] ?? ''],
        ];
        $y = 250;
        foreach ($lines as [$name, $value]) {
            $value = self::latin($value);
            if ($value === '') {
                continue;
            }
            $out .= self::text(20, $y, 8, $name);
            $out .= self::text(20, $y - 13, 12, $value, bold: true);
            $y -= 32;
        }

        return $out.self::text(20, 20, 7, 'Printed by Trik');
    }

    private static function text(float $x, float $y, int $size, string $text, bool $bold = false): string
    {
        $text = self::latin($text);
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], (string) mb_convert_encoding($text, 'Windows-1252', 'UTF-8'));

        return sprintf("BT /%s %d Tf %.2F %.2F Td (%s) Tj ET\n", $bold ? 'F2' : 'F1', $size, $x, $y, $escaped);
    }

    /** Latin-1 printable characters only (Helvetica's): anything else is dropped. */
    private static function latin(string $text): string
    {
        $kept = (string) preg_replace('/[^\x20-\x7E\x{A0}-\x{FF}]/u', '', $text);

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $kept)), 0, 48);
    }

    /** Code 128 (set B) as filled rectangles. */
    private static function barcode(string $value, float $x, float $y, float $width, float $height): string
    {
        $value = (string) preg_replace('/[^\x20-\x7E]/', '', $value);
        $codes = [104];
        foreach (str_split($value) as $ch) {
            $codes[] = ord($ch) - 32;
        }
        $sum = 104;
        foreach (array_slice($codes, 1) as $i => $code) {
            $sum += ($i + 1) * $code;
        }
        $codes[] = $sum % 103;
        $codes[] = 106;

        $modules = 0;
        foreach ($codes as $code) {
            $modules += array_sum(array_map('intval', str_split(self::PATTERNS[$code])));
        }
        $unit = $width / $modules;
        $out = '';
        $cursor = $x;
        foreach ($codes as $code) {
            foreach (str_split(self::PATTERNS[$code]) as $i => $w) {
                $bar = (int) $w * $unit;
                if ($i % 2 === 0) {
                    $out .= sprintf("%.3F %.2F %.3F %.2F re f\n", $cursor, $y, $bar, $height);
                }
                $cursor += $bar;
            }
        }

        return $out;
    }
}
