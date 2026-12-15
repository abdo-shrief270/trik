<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Messaging\PersonalLinks;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Domain\PersonalToken;
use Modules\Channels\Infrastructure\Models\TrackedLink;

/**
 * Each recipient's own short link in a campaign message (#128): `<base>/r/<code><token>`, the token being their phone
 * encrypted with the link's key (PersonalToken). Nothing is written per recipient. One instance per drain run: it keeps
 * the keys it looked up (a query per link, not per message).
 */
final class PersonalCampaignLinks implements PersonalLinks
{
    /** @var array<string, string|null> code => key */
    private array $secrets = [];

    public function personalise(array $components, string $phoneDigits): array
    {
        $walk = function (mixed $value) use (&$walk, $phoneDigits): mixed {
            if (is_array($value)) {
                return array_map($walk, $value);
            }
            if (! is_string($value) || ! str_contains($value, self::MARKER)) {
                return $value;
            }

            return preg_replace_callback('/\{\{trik-link:('.LinkCode::PATTERN.'{'.LinkCode::LENGTH.'}):(url|suffix)\}\}/', function (array $m) use ($phoneDigits): string {
                $secret = $this->secret($m[1]);
                $suffix = $m[1].($secret === null ? '' : (PersonalToken::make($secret, $phoneDigits) ?? ''));

                return $m[2] === 'suffix' ? $suffix : ChatLinkPresenter::shortUrl('r/'.$suffix);
            }, $value) ?? $value;
        };

        /** @var list<array<string, mixed>> $out */
        $out = array_values(array_map($walk, $components));

        return $out;
    }

    private function secret(string $code): ?string
    {
        if (! array_key_exists($code, $this->secrets)) {
            $this->secrets[$code] = TrackedLink::query()->where('code', $code)->first()?->secret();
        }

        return $this->secrets[$code];
    }
}
