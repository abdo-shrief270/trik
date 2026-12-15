<?php

declare(strict_types=1);

namespace Modules\Channels\Application\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Channels\Application\EntryPoints;

/** A customer message that came from a chat link or an ad (#139, #243), recorded on the queue (in its workspace). */
final class RecordEntry implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 120];

    /** @param array{source_type: string|null, source_id: string|null, source_url: string|null, headline: string|null, ctwa_clid: string|null}|null $ad */
    public function __construct(
        public readonly string $messageId,
        public readonly string $phone,
        public readonly int $at,
        public readonly ?string $code,
        public readonly ?array $ad,
        // the number the customer wrote to: a ref only counts for a link of that number (null in jobs queued before it)
        public readonly ?string $numberId = null,
    ) {}

    public function handle(EntryPoints $entries): void
    {
        $entries->record($this->messageId, $this->phone, $this->at, $this->code, $this->ad, $this->numberId);
    }
}
