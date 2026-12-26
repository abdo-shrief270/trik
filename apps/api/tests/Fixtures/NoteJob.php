<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Redis;

/** What a customer's message sets off: writes its text in a list. */
final class NoteJob implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public function __construct(public string $list, public string $text, public string $phone, public string $messageId)
    {
        $this->onQueue((string) config('whatsapp.queue'));
    }

    public function turn(): ?Turn
    {
        return Turn::customer($this->phone, $this->messageId);
    }

    public function handle(): void
    {
        Redis::connection('default')->rpush($this->list, $this->text);
    }
}
