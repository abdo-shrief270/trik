<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use DateTimeInterface;
use Modules\Campaigns\Infrastructure\Models\Campaign;

/** Campaigns for the reports (#144): the ones started in a period, or one by id. Inside the active workspace. */
final class CampaignDirectory
{
    /** @return list<array{id: string, name: string, status: string, template_category: string|null, started_at: string|null, number_id: string}> newest first */
    public function startedBetween(DateTimeInterface $from, DateTimeInterface $to, int $limit = 100): array
    {
        return array_values(Campaign::query()->whereNotNull('started_at')->where('started_at', '>=', $from)->where('started_at', '<', $to)
            ->orderByDesc('started_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (Campaign $c): array => self::row($c))->all());
    }

    /** @return array{id: string, name: string, status: string, template_category: string|null, started_at: string|null, number_id: string}|null */
    public function find(string $id): ?array
    {
        $c = Campaign::query()->find($id);

        return $c === null ? null : self::row($c);
    }

    /** @return array{id: string, name: string, status: string, template_category: string|null, started_at: string|null, number_id: string} */
    private static function row(Campaign $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'status' => $c->status->value,
            'template_category' => strtolower($c->template_category),
            'started_at' => $c->started_at?->toIso8601String(), 'number_id' => $c->number_id,
        ];
    }
}
