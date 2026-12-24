<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use Illuminate\Support\Facades\DB;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Disconnects a number in the active workspace: it stops sending and receiving at once. Its credentials (provider
 * key and webhook secret) are wiped, so the provider's deliveries no longer verify, and webhook routing ignores it.
 * A number on the seller's own Meta app leaves it (MetaApps::left): the app's secrets go with its last number.
 * The conversations and message history stay. Connecting the same number again reactivates it (ConnectNumber).
 */
final class DisconnectNumber
{
    public function __construct(private readonly MetaApps $apps) {}

    public function handle(string $numberId): WhatsAppNumber
    {
        $number = WhatsAppNumber::query()->find($numberId) ?? throw Problem::notFound('number-not-found', 'No such number.');

        if ($number->status !== 'disconnected') {
            DB::transaction(function () use ($number): void {
                [$app, $token] = [$number->meta_app_id, null];
                if ($app !== null) {
                    try {
                        $token = $number->accessToken();
                    } catch (UnreadableSecret) {
                        // nothing to ask Meta with; the number still disconnects
                    }
                }
                $number->forceFill(['status' => 'disconnected', 'credentials' => [], 'disconnected_at' => now(), 'meta_app_id' => null, 'own_app_verified_at' => null, 'own_app_token_expires_at' => null])->save();
                if ($app !== null) {
                    $this->apps->left($app, $number->waba_id, $token);
                }
            });
        }

        return $number;
    }
}
