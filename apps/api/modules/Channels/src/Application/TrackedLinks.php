<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Messaging\PersonalLinks;
use Illuminate\Support\Str;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Infrastructure\Models\TrackedLink;
use Modules\WhatsApp\Domain\Template;

/**
 * A campaign's tracked links (#128): each becomes one personal short link per recipient, so a click tells who clicked.
 * A `button` link fills a URL button whose URL in the approved template is `<short link base>/r/{{1}}` (Meta lets only
 * the end of a button's URL change per message); a `body` link fills a body variable `{{n}}` with the whole short link.
 * The campaign's components get a marker there (apply()); the broadcast drain swaps it for each recipient's link
 * (PersonalCampaignLinks). Codes and keys are kept while a link stays at its place, so a resent draft keeps its links.
 *
 * @phpstan-type LinkInput array{url: string, place: string, position: int}
 */
final class TrackedLinks
{
    public const int MAX = 3;

    /**
     * Checks the links against the approved template and the campaign's components.
     *
     * @param  list<LinkInput>  $links
     * @param  list<array<string, mixed>>  $components  the campaign's own components (the same for every recipient)
     *
     * @throws Problem 422 validation-failed
     */
    public function validate(array $links, Template $template, array $components): void
    {
        $errors = [];
        $seen = [];
        $base = ChatLinkPresenter::shortUrl('r/');
        $buttons = [];
        $body = '';
        foreach ($template->components as $c) {
            $type = strtolower((string) ($c['type'] ?? ''));
            if ($type === 'body') {
                $body = (string) ($c['text'] ?? '');
            } elseif ($type === 'buttons' && is_array($c['buttons'] ?? null)) {
                $buttons = array_values($c['buttons']);
            }
        }
        $bodyParams = 0;
        foreach ($components as $c) {
            if (strtolower((string) ($c['type'] ?? '')) === 'body' && is_array($c['parameters'] ?? null)) {
                $bodyParams = count($c['parameters']);
            }
        }

        foreach ($links as $i => $link) {
            $key = $link['place'].':'.$link['position'];
            if (isset($seen[$key])) {
                $errors["tracked_links.{$i}.position"] = ['Two links can\'t fill the same place.'];

                continue;
            }
            $seen[$key] = true;
            if ($link['place'] === 'button') {
                $button = $buttons[$link['position']] ?? null;
                $url = is_array($button) ? (string) ($button['url'] ?? '') : '';
                if (! is_array($button) || strtolower((string) ($button['type'] ?? '')) !== 'url' || ! str_starts_with($url, $base) || ! str_ends_with($url, '{{1}}')) {
                    $errors["tracked_links.{$i}.position"] = ["Button {$link['position']} of this template must be a URL button whose URL is {$base}{{1}}."];
                }
            } elseif ($link['position'] < 1 || ! str_contains($body, '{{'.$link['position'].'}}') || $link['position'] > $bodyParams + 1) {
                $errors["tracked_links.{$i}.position"] = ["The template's body has no variable {{{$link['position']}}} to fill (give the variables before it in the components)."];
            }
        }

        if ($errors !== []) {
            throw Problem::invalid($errors);
        }
    }

    /**
     * Replaces a draft campaign's links (in the caller's transaction).
     *
     * @param  list<LinkInput>  $links
     */
    public function replace(string $campaignId, array $links): void
    {
        $current = TrackedLink::query()->where('campaign_id', $campaignId)->get()->keyBy(fn (TrackedLink $l): string => $l->place.':'.$l->position);
        $keep = [];
        foreach ($links as $link) {
            $key = $link['place'].':'.$link['position'];
            $row = $current->get($key) ?? new TrackedLink([
                'id' => (string) Str::uuid7(),
                'campaign_id' => $campaignId,
                'code' => LinkCode::make(),
                'place' => $link['place'],
                'position' => $link['position'],
                'secret' => bin2hex(random_bytes(16)),
            ]);
            $row->url = $link['url'];
            $row->save();
            $keep[] = $row->id;
        }
        TrackedLink::query()->where('campaign_id', $campaignId)->whereNotIn('id', $keep)->delete();
    }

    /**
     * @param  list<string>  $campaignIds
     * @return array<string, list<array{id: string, url: string, place: string, position: int, code: string}>>
     */
    public function forCampaigns(array $campaignIds): array
    {
        $out = array_fill_keys($campaignIds, []);
        if ($campaignIds === []) {
            return $out;
        }
        foreach (TrackedLink::query()->whereIn('campaign_id', $campaignIds)->orderBy('place')->orderBy('position')->get() as $l) {
            $out[$l->campaign_id][] = ['id' => $l->id, 'url' => $l->url, 'place' => $l->place, 'position' => $l->position, 'code' => $l->code];
        }

        return $out;
    }

    /**
     * The campaign's components with a marker where each tracked link goes (the drain makes it personal).
     *
     * @param  list<array<string, mixed>>  $components
     * @return list<array<string, mixed>>
     */
    public function apply(string $campaignId, array $components): array
    {
        foreach ($this->forCampaigns([$campaignId])[$campaignId] as $link) {
            if ($link['place'] === 'button') {
                $components = array_values(array_filter($components, fn (array $c): bool => ! (strtolower((string) ($c['type'] ?? '')) === 'button' && (string) ($c['index'] ?? '') === (string) $link['position'])));
                $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $link['position'], 'parameters' => [['type' => 'text', 'text' => self::marker($link['code'], 'suffix')]]];

                continue;
            }
            $at = null;
            foreach ($components as $i => $c) {
                if (strtolower((string) ($c['type'] ?? '')) === 'body') {
                    $at = $i;
                }
            }
            if ($at === null) {
                $components[] = ['type' => 'body', 'parameters' => []];
                $at = array_key_last($components);
            }
            /** @var list<array<string, mixed>> $params */
            $params = is_array($components[$at]['parameters'] ?? null) ? array_values($components[$at]['parameters']) : [];
            while (count($params) < $link['position'] - 1) {
                $params[] = ['type' => 'text', 'text' => '-'];
            }
            $params[$link['position'] - 1] = ['type' => 'text', 'text' => self::marker($link['code'], 'url')];
            $components[$at]['parameters'] = array_values($params);
        }

        return array_values($components);
    }

    public static function marker(string $code, string $kind): string
    {
        return PersonalLinks::MARKER.$code.':'.$kind.'}}';
    }
}
