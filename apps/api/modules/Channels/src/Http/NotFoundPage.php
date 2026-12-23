<?php

declare(strict_types=1);

namespace Modules\Channels\Http;

use Illuminate\Http\Response;

/**
 * The page for a short link that leads nowhere (C4: unknown, disabled, a disconnected number): the same page in every case,
 * in Arabic and English, with nothing about any workspace. Its only style is allowed by hash (no inline script).
 */
final class NotFoundPage
{
    // the colours of the design tokens (packages/design-tokens), light and as the device's dark theme
    private const string STYLE = ':root{color-scheme:light dark;--page:#FAFAFB;--well:#F3F4F6;--line:#E5E7EB;--text:#14121F;--muted:#5F6673;--soft:#3F4650}'
        .'@media (prefers-color-scheme:dark){:root{--page:#12111B;--well:#23222F;--line:#2B2A38;--text:#ECEAF4;--muted:#A5A3B8;--soft:#CBC9D8}}'
        .'*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;flex-direction:column;background:var(--page);color:var(--text);font:15px/1.6 Cairo,Geist,system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif}'
        .'main{flex:1;width:100%;max-width:24rem;margin:0 auto;padding:2rem 1.5rem;display:flex;flex-direction:column;justify-content:center;text-align:center}'
        .'.sign{width:48px;height:48px;margin:0 auto 1rem;border-radius:50%;background:var(--well);color:var(--soft);display:flex;align-items:center;justify-content:center}'
        .'h1{font-size:1.5rem;line-height:1.3;margin:0 0 .5rem}h2{font-size:1.3rem;line-height:1.3;margin:0 0 .5rem}p{margin:0;color:var(--muted)}hr{width:100%;border:0;border-top:1px solid var(--line);margin:1.5rem 0}'
        .'footer{display:flex;gap:.4rem;align-items:center;justify-content:center;padding:1rem 1rem 1.5rem;font-size:.8rem;color:var(--muted)}';

    public static function response(): Response
    {
        $style = self::STYLE;
        $html = <<<HTML
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>الرابط غير متاح · Link not available</title><style>{$style}</style></head>
            <body><main>
            <span class="sign"><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 14a4 4 0 0 0 5.7 0l3-3A4 4 0 0 0 13 5.3l-1 1M14 10a4 4 0 0 0-5.7 0l-3 3A4 4 0 0 0 11 18.7l1-1M4 4l16 16"/></svg></span>
            <h1>الرابط ده مش متاح</h1>
            <p>ممكن يكون اتوقف أو اتكتب غلط. اطلب من المتجر رابط جديد.</p>
            <hr>
            <div dir="ltr" lang="en"><h2>This link isn't available</h2><p>It may have been turned off or mistyped. Ask the shop for a new link.</p></div>
            </main>
            <footer dir="ltr" lang="en">Chat links by <svg aria-hidden="true" width="16" height="16" viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="#4F3BF0"/><g transform="translate(3.4 9.6) scale(0.45)" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 19 L11 27 L27 9" stroke="#A89FF7"/><path d="M15 19 L23 27 L39 9" stroke="#D8D4FC"/><path d="M27 19 L35 27 L51 9" stroke="#B8F25B"/></g></svg> Trik</footer>
            </body>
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
