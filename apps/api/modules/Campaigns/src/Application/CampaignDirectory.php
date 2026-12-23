<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use DateTimeInterface;
use Modules\Campaigns\Infrastructure\Models\Campaign;

/** Campaigns for the reports (#144) and the notifications feed: the ones started in a period, one by id, or names. Inside the active workspace. */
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

    /**
     * Names and creators of several campaigns at once (the notifications feed, W64); missing ids are left out.
     *
     * @param  list<string>  $ids
     * @return array<string, array{id: string, name: string, created_by: string|null}>
     */
    public function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (Campaign::query()->whereIn('id', array_values(array_unique($ids)))->get(['id', 'name', 'created_by']) as $c) {
            $out[$c->id] = ['id' => $c->id, 'name' => $c->name, 'created_by' => $c->created_by];
        }

        return $out;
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
