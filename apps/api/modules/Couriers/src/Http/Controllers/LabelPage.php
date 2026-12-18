<?php

declare(strict_types=1);

namespace Modules\Couriers\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Trik's printable label as HTML (#195): everything the PDF has plus the customer's name and full address in Arabic
 * (the PDF's standard font has no Arabic). Escaped, no scripts, a strict CSP; one label a printed page.
 */
final class LabelPage
{
    /** @param list<array{courier: string, tracking_number: string, order_number: string, cod: string, pieces: int, phone: string, governorate: string|null, area: string|null, street: string|null, date: string, address_line: string|null, name: string|null}> $labels */
    public static function render(array $labels): Response
    {
        $pages = '';
        foreach ($labels as $l) {
            $pages .= '<section><h1>'.e($l['courier']).'</h1><p class="t">'.e($l['tracking_number']).'</p><dl>'
                .'<dt>رقم الطلب · Order</dt><dd>'.e($l['order_number']).'</dd>'
                .'<dt>المطلوب تحصيله · COD</dt><dd>'.e($l['cod']).'</dd>'
                .'<dt>القطع · Pieces</dt><dd>'.e((string) $l['pieces']).'</dd>'
                .'<dt>العميل · Customer</dt><dd>'.e((string) $l['name']).'</dd>'
                .'<dt>الهاتف · Phone</dt><dd dir="ltr">'.e($l['phone']).'</dd>'
                .'<dt>العنوان · Address</dt><dd>'.e((string) $l['address_line']).'</dd>'
                .'</dl><p class="d">'.e($l['date']).'</p></section>';
        }

        return response('<!doctype html><html lang="ar" dir="rtl"><meta charset="utf-8"><meta name="robots" content="noindex"><title>Labels</title>'
            .'<style>body{font-family:system-ui,sans-serif;margin:0}section{width:100mm;min-height:150mm;padding:6mm;box-sizing:border-box;border:1px solid #000;page-break-after:always}'
            .'h1{font-size:18px;margin:0}.t{font:bold 22px monospace;direction:ltr;text-align:left}dt{font-size:11px;color:#444}dd{margin:0 0 6px;font-size:15px;font-weight:600}.d{font-size:11px}</style>'
            .$pages.'</html>', 200, [
                'Content-Type' => 'text/html; charset=utf-8',
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'",
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
    }
}
