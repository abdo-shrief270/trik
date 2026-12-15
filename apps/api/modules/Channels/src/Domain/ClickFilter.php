<?php

declare(strict_types=1);

namespace Modules\Channels\Domain;

/**
 * Is a request on a public link a person? Link previews (WhatsApp, Facebook, Telegram…), crawlers, monitors, command
 * line clients, HEAD requests and browser prefetches are redirected like anyone, but never counted. Previews that
 * name themselves a bot (TelegramBot, LinkedInBot, Discordbot) match `bot`; the apps' own in-app browsers
 * (Telegram-Android, LinkedInApp, Discord) are people.
 */
final class ClickFilter
{
    private const string BOTS = '/bot\b|bot\/|crawl|spider|slurp|preview|facebookexternalhit|facebot|^whatsapp|twitterbot|slackbot|embedly|skypeuripreview|bingpreview|curl|wget|python|go-http-client|java\/|okhttp|axios|node-fetch|headless|phantom|lighthouse|pingdom|uptime|monitor|scanner|httpclient|libwww|postman/i';

    /** @param  array<string, string|null>  $headers  lower-case names: purpose, sec-purpose, x-moz, x-purpose */
    public static function isPerson(string $method, ?string $userAgent, array $headers = []): bool
    {
        if (strtoupper($method) !== 'GET') {
            return false;
        }
        foreach (['purpose', 'sec-purpose', 'x-moz', 'x-purpose'] as $name) {
            if (stripos((string) ($headers[$name] ?? ''), 'prefetch') !== false || stripos((string) ($headers[$name] ?? ''), 'preview') !== false) {
                return false;
            }
        }
        $ua = trim((string) $userAgent);

        return strlen($ua) >= 12 && preg_match(self::BOTS, $ua) !== 1;
    }
}
