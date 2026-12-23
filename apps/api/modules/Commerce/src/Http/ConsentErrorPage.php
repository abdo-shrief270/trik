<?php

declare(strict_types=1);

namespace Modules\Commerce\Http;

use Illuminate\Http\Response;
use Modules\Commerce\Application\Consent\BrowserBinding;

/**
 * The page a browser sees when it finishes a store consent flow it didn't start (a forwarded Google, WooCommerce or
 * Shopify link, or the link opened in another browser): nothing was connected. In Arabic and English, with nothing about
 * the workspace that started it; the flow's cookie is cleared. Its only style is allowed by hash (no script): the language switch is two radio buttons and
 * CSS, Arabic first (C5).
 */
final class ConsentErrorPage
{
    /** The guide on the marketing site: Arabic at the root, English under /en. */
    private const string GUIDE = 'https://trik.chat%s/help/connect-store';

    // the colours of the design tokens (packages/design-tokens), light and as the device's dark theme
    private const string STYLE = ':root{color-scheme:light dark;--page:#FAFAFB;--card:#FFFFFF;--well:#F3F4F6;--line:#E5E7EB;--text:#14121F;--muted:#5F6673;--link:#4F3BF0;--button:#4F3BF0;--warn-bg:#FFF4DB;--warn:#7A4F00}'
        .'@media (prefers-color-scheme:dark){:root{--page:#12111B;--card:#181724;--well:#23222F;--line:#2B2A38;--text:#ECEAF4;--muted:#A5A3B8;--link:#A69BFF;--button:#5B48F5;--warn-bg:#33270F;--warn:#F5C869}}'
        .'*{box-sizing:border-box}body{margin:0;min-height:100vh;background:var(--page);color:var(--text);font:15px/1.6 Cairo,Geist,system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;padding:1.25rem 1rem}'
        .'.wrap{position:relative;max-width:32.5rem;margin:0 auto;padding-top:4rem}.brand{position:absolute;top:0;inset-inline-start:0}.brand span{display:flex;gap:.6rem;align-items:center;font-weight:700;font-size:1.2rem}'
        .'.pick{position:absolute;opacity:0;width:1px;height:1px}.switch{position:absolute;top:0;inset-inline-end:0;padding:.35rem .6rem;border-radius:6px;cursor:pointer}.switch:hover{background:var(--well)}'
        .'#ar:checked~.to-ar,#en:checked~.to-en,#ar:checked~.in-en,#en:checked~.in-ar{display:none}.pick:focus-visible~.switch{outline:2px solid var(--link);outline-offset:2px}'
        // in English the mark and the switch change sides
        .'#en:checked~.brand,.to-ar{inset-inline-start:auto;inset-inline-end:0}.to-ar{inset-inline-end:auto;inset-inline-start:0}'
        .'main{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:1.5rem}'
        .'.sign{width:48px;height:48px;border-radius:50%;background:var(--warn-bg);color:var(--warn);display:flex;align-items:center;justify-content:center;margin-bottom:1rem}'
        .'h1{font-size:1.5rem;line-height:1.3;margin:0 0 .5rem}h2{font-size:1rem;margin:1.25rem 0 .5rem}p{margin:0;color:var(--muted)}.warn{background:var(--warn-bg);color:var(--warn);border-radius:6px;padding:.65rem .85rem;margin-top:1rem}'
        .'ol{list-style:none;counter-reset:s;margin:0;padding:0}li{counter-increment:s;font-weight:500;position:relative;padding-inline-start:2.25rem;margin-bottom:.75rem}li::before{content:counter(s);position:absolute;inset-inline-start:0;top:.1rem;width:1.5rem;height:1.5rem;border-radius:50%;background:var(--well);text-align:center;font-size:.85rem;line-height:1.5rem;font-weight:600}li span{display:block;font-weight:400;color:var(--muted);font-size:.85rem}'
        .'.go{display:block;margin-top:1.25rem;padding:.65rem 1rem;border-radius:6px;background:var(--button);color:#fff;text-align:center;font-weight:500;text-decoration:none}.more{padding:.85rem .25rem;font-size:.85rem}.more a{color:var(--link)}';

    public static function response(string $flow): Response
    {
        $style = self::STYLE;
        $signIn = e(rtrim((string) config('app.frontend_url'), '/').'/settings/stores');
        $guideAr = sprintf(self::GUIDE, '');
        $guideEn = sprintf(self::GUIDE, '/en');
        $html = <<<HTML
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>مفيش حاجة اتربطت · Nothing was connected</title><style>{$style}</style></head>
            <body><div class="wrap">
            <input class="pick" type="radio" name="lang" id="ar" checked aria-label="العربية"><input class="pick" type="radio" name="lang" id="en" aria-label="English">
            <div class="brand"><span dir="ltr"><svg aria-hidden="true" width="32" height="32" viewBox="0 0 32 32"><rect width="32" height="32" rx="9" fill="#4F3BF0"/><g transform="translate(3.4 9.6) scale(0.45)" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 19 L11 27 L27 9" stroke="#A89FF7"/><path d="M15 19 L23 27 L39 9" stroke="#D8D4FC"/><path d="M27 19 L35 27 L51 9" stroke="#B8F25B"/></g></svg>trik</span></div>
            <label class="switch to-en" for="en" lang="en">English</label><label class="switch to-ar" for="ar" lang="ar">العربية</label>
            <div class="in-ar" dir="rtl" lang="ar"><main>
            <span class="sign"><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7.5 3v5.5c0 4.5-3.2 8-7.5 9.5-4.3-1.5-7.5-5-7.5-9.5V6z"/></svg></span>
            <h1>مفيش حاجة اتربطت</h1><p>اللينك ده اتفتح في متصفح غير اللي بدأت منه الربط، أو مدته خلصت. ده بيحصل كتير لما اللينك يتفتح من جوه تطبيق تاني على الموبايل. متجرك وملفاتك محدش لمسها.</p>
            <p class="warn"><strong>حد بعتلك اللينك ده؟</strong> متكمّلش. لو كمّلت هيقدر يدخل على متجرك أو ملفاتك.</p>
            <h2>عشان تربط متجرك بتريك</h2><ol><li>ادخل تريك من المتصفح ده<span>نفس المتصفح اللي داخل منه على متجرك.</span></li><li>افتح الإعدادات، وبعدين المتاجر<span>اختار المتجر اللي عايز تربطه أو شيت Google.</span></li><li>ابدأ الربط تاني من هناك<span>كمّله في نفس النافذة. اللينك بيشتغل مرة واحدة.</span></li></ol>
            <a class="go" href="{$signIn}">ادخل تريك</a>
            </main><p class="more">لسه واقف؟ <a href="{$guideAr}" rel="noopener">اقرا إزاي تربط متجر</a></p></div>
            <div class="in-en" dir="ltr" lang="en"><main>
            <span class="sign"><svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7.5 3v5.5c0 4.5-3.2 8-7.5 9.5-4.3-1.5-7.5-5-7.5-9.5V6z"/></svg></span>
            <h1>Nothing was connected</h1><p>This link was opened in a different browser from the one that started the connection, or it has expired. Your store and your files were not touched.</p>
            <p class="warn"><strong>Did someone send you this link?</strong> Don't go on. Finishing it would give them access to your store or your files.</p>
            <h2>To connect your store to Trik</h2><ol><li>Sign in to Trik in this browser<span>Use the browser where you are signed in to your store.</span></li><li>Open Settings, then Stores<span>Choose your store, or your Google Sheet.</span></li><li>Start the connection again from there<span>Finish it in the same window. A link works once.</span></li></ol>
            <a class="go" href="{$signIn}">Sign in to Trik</a>
            </main><p class="more">Still stuck? <a href="{$guideEn}" rel="noopener">Read how to connect a store</a></p></div>
            </div></body>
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
