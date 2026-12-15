<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Channels\Application\ButtonScript;
use Modules\Channels\Application\PublicLinks;
use Modules\Channels\Domain\ClickFilter;
use Modules\Channels\Domain\Visit;
use Modules\Channels\Domain\WhatsAppLink;
use Modules\Channels\Http\NotFoundPage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The public short links on the API domain (#139, #128): `/c/{code}` (a chat link), `/r/{code}` (a campaign's
 * tracked link), `/w/{key}.js` (the website button). No session, no cookies; rate limited per IP.
 */
final class PublicLinkController
{
    public function chat(Request $request, string $code, PublicLinks $links): Response
    {
        $via = match ($request->query('v')) {
            'q' => 'qr',
            'b' => 'button',
            default => 'link',
        };
        $url = $links->chat(strtolower($code), $via, self::visit($request));

        return $url === null ? NotFoundPage::response() : self::redirect($url);
    }

    public function tracked(Request $request, string $code, PublicLinks $links): Response
    {
        $url = $links->tracked($code, self::visit($request));

        return $url === null ? NotFoundPage::response() : self::redirect($url);
    }

    public function script(string $key, PublicLinks $links): Response
    {
        $config = $links->button(strtolower($key));
        $headers = ['Content-Type' => 'text/javascript; charset=utf-8', 'Cross-Origin-Resource-Policy' => 'cross-origin', 'X-Robots-Tag' => 'noindex'];

        return $config === null
            ? response("/* Trik: no chat button here. */\n", 404, [...$headers, 'Cache-Control' => 'public, max-age=60'])
            : response(ButtonScript::render($config), 200, [...$headers, 'Cache-Control' => 'public, max-age=300']);
    }

    private static function visit(Request $request): Visit
    {
        $headers = [];
        foreach (['purpose', 'sec-purpose', 'x-moz', 'x-purpose'] as $name) {
            $headers[$name] = $request->headers->get($name);
        }
        $lang = $request->query('l');

        return new Visit(
            ClickFilter::isPerson($request->method(), $request->userAgent(), $headers),
            Visit::visitor((string) config('app.key'), now()->utc()->format('Y-m-d'), $request->ip(), $request->userAgent()),
            WhatsAppLink::language(is_string($lang) ? $lang : null, $request->header('Accept-Language')),
        );
    }

    private static function redirect(string $url): Response
    {
        return redirect()->away($url, 302, ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex']);
    }
}
