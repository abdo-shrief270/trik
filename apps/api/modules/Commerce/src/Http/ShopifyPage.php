<?php

declare(strict_types=1);

namespace Modules\Commerce\Http;

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Commerce\Domain\Shopify\ShopDomain;
use Modules\Commerce\Domain\Shopify\ShopifyApp;

/**
 * The document Shopify opens inside its admin (apps/shopify is what runs in it). It holds nothing about the shop: the pages
 * ask the API, with Shopify's token. What only the server can say is who may put it in a frame: this shop's admin and
 * nobody else, as Shopify requires (https://shopify.dev/docs/apps/build/security/app-server/set-up-iframe-protection).
 * App Bridge and Shopify's components come from Shopify's CDN, where Shopify asks every embedded app to load them from.
 */
final class ShopifyPage
{
    private const string CDN = 'https://cdn.shopify.com';

    public static function response(Request $request, ShopifyApp $app, ShopDomain $shop): Response
    {
        $arabic = str_starts_with(strtolower((string) $request->query('locale')), 'ar');
        [$lang, $dir] = $arabic ? ['ar', 'rtl'] : ['en', 'ltr'];
        $key = e($app->clientId);
        $trik = e(rtrim((string) config('app.frontend_url'), '/'));
        $cdn = self::CDN;
        $html = <<<HTML
            <!doctype html>
            <html lang="{$lang}" dir="{$dir}">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>Trik</title>
            <meta name="shopify-api-key" content="{$key}">
            <meta name="trik-app" content="{$trik}">
            <script src="{$cdn}/shopifycloud/app-bridge.js"></script>
            <script src="{$cdn}/shopifycloud/polaris-2.js"></script>
            <link rel="stylesheet" href="/assets/app.css">
            <script type="module" src="/assets/app.js"></script>
            </head>
            <body><div id="app"></div></body>
            </html>

            HTML;

        return self::html($request, $html, 200, "https://{$shop->value} https://admin.shopify.com",
            "script-src 'self' ".self::CDN."; object-src 'none'; form-action 'self'; ");
    }

    /** Opened outside Shopify, or with an address Shopify didn't sign (or signed too long ago): nobody may frame it. */
    public static function refused(Request $request): Response
    {
        $html = <<<'HTML'
            <!doctype html>
            <html lang="ar" dir="rtl">
            <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>Trik</title></head>
            <body>
            <h1>افتح تريك من Shopify</h1><p>الصفحة دي بتفتح من جوه لوحة تحكم متجرك: التطبيقات، وبعدين Trik.</p>
            <div lang="en" dir="ltr"><h1>Open Trik from Shopify</h1><p>This page opens inside your store's admin: Apps, then Trik.</p></div>
            </body>
            </html>

            HTML;

        return self::html($request, $html, 403, "'none'", "default-src 'none'; form-action 'none'; ");
    }

    private static function html(Request $request, string $html, int $status, string $framedBy, string $policy): Response
    {
        if ($framedBy !== "'none'") {
            $request->attributes->set(SecurityHeaders::FRAMED, true); // X-Frame-Options can't name a site: CSP says who
        }

        return new Response($html, $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "{$policy}base-uri 'none'; frame-ancestors {$framedBy}",
            // Shopify puts a one-minute token in the address: it goes to nobody, and the document is kept nowhere
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
