<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Disconnects a number in the active workspace: it stops sending and receiving at once. Its credentials (provider
 * key and webhook secret) are wiped, so the provider's deliveries no longer verify, and webhook routing ignores it.
 * The conversations and message history stay. Connecting the same number again reactivates it (ConnectNumber).
 */
final class DisconnectNumber
{
    public function handle(string $numberId): WhatsAppNumber
    {
        $number = WhatsAppNumber::query()->find($numberId) ?? throw Problem::notFound('number-not-found', 'No such number.');

        if ($number->status !== 'disconnected') {
            $number->forceFill(['status' => 'disconnected', 'credentials' => [], 'disconnected_at' => now()])->save();
        }

        return $number;
    }
}
