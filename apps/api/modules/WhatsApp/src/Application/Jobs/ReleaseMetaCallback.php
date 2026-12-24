<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Infrastructure\Providers\MetaAppGraph;

/**
 * After a WhatsApp Business Account left a seller's own app here: takes Trik's address off it at Meta, only if it is still
 * the one set, so the account's messages go back to wherever the seller's app sends them. Best effort: Trik already
 * refuses that address. The seller's app itself stays as it was.
 *
 * Carries the token (it is wiped from the number by then): encrypted on the queue.
 */
final class ReleaseMetaCallback implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        private readonly string $wabaId,
        private readonly string $accessToken,
        private readonly string $appSecret,
        private readonly string $callbackUrl,
    ) {
        $this->onQueue((string) config('whatsapp.queue', 'default'));
    }

    public function handle(MetaAppGraph $graph): void
    {
        $deadline = microtime(true) + 15;
        $path = '/'.$this->wabaId.'/subscribed_apps';
        try {
            $apps = (array) ($graph->call('get', $path, $this->accessToken, $this->appSecret, $deadline)['data'] ?? []);
            foreach ($apps as $app) {
                if (is_array($app) && ($app['override_callback_uri'] ?? null) === $this->callbackUrl) {
                    // subscribing again without an address is how Meta removes the override
                    $graph->call('post', $path, $this->accessToken, $this->appSecret, $deadline);

                    return;
                }
            }
        } catch (ProviderRequestFailed $e) {
            if ($e->retryable && $this->attempts() < $this->tries) {
                $this->release($this->backoff);
            }
            // otherwise the token was removed at Meta: nothing left to undo from here
        }
    }
}
