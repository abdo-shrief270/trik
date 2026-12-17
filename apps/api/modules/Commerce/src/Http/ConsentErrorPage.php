<?php

declare(strict_types=1);

namespace Modules\Commerce\Http;

use Illuminate\Http\Response;
use Modules\Commerce\Application\Consent\BrowserBinding;

/**
 * The page a browser sees when it finishes a store consent flow it didn't start (a forwarded Google, WooCommerce or
 * Shopify link, or the link opened in another browser): nothing was connected. In Arabic and English, with nothing about
 * the workspace that started it; the flow's cookie is cleared. Its only style is allowed by hash (no script).
 */
final class ConsentErrorPage
{
    private const string STYLE = 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#F7F7F5;color:#1F2937;font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif}main{max-width:30rem;padding:2rem;text-align:center;line-height:1.6}h1{font-size:1.25rem;margin:0 0 .5rem}p{margin:0 0 1rem;color:#4B5563}hr{border:0;border-top:1px solid #E5E7EB;margin:1.5rem 0}';

    public static function response(string $flow): Response
    {
        $style = self::STYLE;
        $html = <<<HTML
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>مفيش حاجة اتوصلت · Nothing was connected</title><style>{$style}</style></head>
            <body><main>
            <h1>مفيش حاجة اتوصلت</h1>
            <p>الرابط ده اتفتح في متصفح غير اللي بدأ الربط، أو انتهى. لو حد بعتلك الرابط ده، متكملش: كده ممكن تديله صلاحية على متجرك أو ملفاتك.</p>
            <p>عايز تربط متجرك بتريك؟ ادخل حسابك في تريك من المتصفح ده وابدأ الربط من الإعدادات.</p>
            <hr>
            <div dir="ltr" lang="en"><h1>Nothing was connected</h1>
            <p>This link was opened in a different browser from the one that started the connection, or it has expired. If someone sent you this link, don't go on: it would give them access to your store or your files.</p>
            <p>Want to connect your store to Trik? Sign in to Trik in this browser and start again from Settings.</p></div>
            </main></body>
            </html>

            HTML;
        $hash = base64_encode(hash('sha256', $style, true));

        return (new Response($html, 403, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'none'; style-src 'sha256-{$hash}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]))->withCookie(BrowserBinding::forget($flow));
    }
}
