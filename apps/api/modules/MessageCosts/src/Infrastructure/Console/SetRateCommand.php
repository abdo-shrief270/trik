<?php

declare(strict_types=1);

namespace Modules\MessageCosts\Infrastructure\Console;

use App\Support\Sharding\Shards;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\MessageCosts\Domain\Market;
use Modules\MessageCosts\Domain\PricingCategory;
use Modules\Platform\Application\PlatformAudit;

/**
 * Adds (or corrects) one of Meta's rates in the catalog, on every database (the catalog's reference data has a copy on
 * each). A new rate card is a new `--from` date: costs of days before it keep the old rate. Run by the owner when Meta
 * publishes a card (until HQ has a screen for it). Each change is in the platform audit log (`message_costs.rate_set`,
 * with the rate it replaced).
 */
final class SetRateCommand extends Command
{
    protected $signature = 'message-costs:rate {market : egypt, saudi_arabia, uae, rest_of_middle_east or other} {category : marketing, utility, authentication or service}
        {micros : USD per delivered message, in millionths (0.0036 USD = 3600)} {--from= : the day it takes effect (YYYY-MM-DD, default today)} {--source=manual : where the rate comes from}';

    protected $description = "Set one of Meta's message rates (every database)";

    public function handle(Shards $shards, PlatformAudit $audit): int
    {
        $market = Market::tryFrom((string) $this->argument('market'));
        $category = PricingCategory::tryFrom((string) $this->argument('category'));
        $micros = $this->argument('micros');
        $from = (string) ($this->option('from') ?: now()->toDateString());
        if ($market === null || $category === null || ! is_numeric($micros) || (int) $micros < 0 || (int) $micros > 100_000_000
            || preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1) {
            $this->error('Give a known market and category, micros between 0 and 100000000, and --from as YYYY-MM-DD.');

            return self::INVALID;
        }

        $source = mb_substr((string) $this->option('source'), 0, 255);
        $previous = DB::connection($shards->catalogOwner())->table('message_costs_rates')
            ->where(['market' => $market->value, 'category' => $category->value, 'effective_from' => $from])->value('rate_micros');

        foreach ($shards->ownerConnections() as $connection) {
            DB::connection($connection)->statement(
                'insert into message_costs_rates (market, category, effective_from, currency, rate_micros, source) values (?, ?, ?::date, ?, ?, ?)'
                .' on conflict (market, category, effective_from) do update set rate_micros = excluded.rate_micros, source = excluded.source',
                [$market->value, $category->value, $from, 'USD', (int) $micros, $source],
            );
        }
        $audit->record('message_costs.rate_set', 'system', ['message_costs_rate', "{$market->value}/{$category->value}/{$from}"], reason: $source, data: [
            'market' => $market->value, 'category' => $category->value, 'effective_from' => $from,
            'from' => $previous === null ? null : (string) $previous, 'to' => (string) (int) $micros, 'source' => $source,
        ]);
        $this->info("{$market->value} {$category->value} from {$from}: {$micros} micros (USD) on ".count($shards->ownerConnections()).' database(s).');

        return self::SUCCESS;
    }
}
