<?php

declare(strict_types=1);

namespace Modules\Channels\Http;

use Illuminate\Http\Response;

/**
 * The page for a short link that leads nowhere (unknown, disabled, a disconnected number): the same page in every case,
 * in Arabic and English, with nothing about any workspace. Its only style is allowed by hash (no inline script).
 */
final class NotFoundPage
{
    private const string STYLE = 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#F7F7F5;color:#1F2937;font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif}main{max-width:28rem;padding:2rem;text-align:center;line-height:1.6}h1{font-size:1.25rem;margin:0 0 .5rem}p{margin:0 0 1.5rem;color:#4B5563}hr{border:0;border-top:1px solid #E5E7EB;margin:1.5rem 0}';

    public static function response(): Response
    {
        $style = self::STYLE;
        $html = <<<HTML
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>الرابط غير متاح · Link not available</title><style>{$style}</style></head>
            <body><main>
            <h1>الرابط ده مش متاح</h1>
            <p>ممكن يكون اتوقف أو اتكتب غلط. اطلب من المتجر رابط جديد.</p>
            <hr>
            <div dir="ltr" lang="en"><h1>This link isn't available</h1><p>It may have been turned off or mistyped. Ask the shop for a new link.</p></div>
            </main></body>
            </html>

            HTML;
        $hash = base64_encode(hash('sha256', $style, true));

        return new Response($html, 404, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'sha256-{$hash}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
