<?php

declare(strict_types=1);

namespace App\Support\Messaging;

use App\Support\Privacy\PersonalDataMask;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** FAKE: no SMS provider yet (#198). Sends nothing; writes one log line with the number masked. */
final class FakeSmsSender implements SmsSender
{
    public function send(string $phoneDigits, string $text): string
    {
        $id = 'fake-sms-'.Str::lower(Str::random(12));
        Log::info('fake SMS (not sent)', ['id' => $id, 'to' => PersonalDataMask::phone($phoneDigits, false), 'length' => mb_strlen($text)]);

        return $id;
    }

    public function name(): string
    {
        return 'fake';
    }

    public function usable(): bool
    {
        return ! app()->isProduction();
    }
}
