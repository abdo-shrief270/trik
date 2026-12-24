<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Http\Problem;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\WhatsApp\Domain\Messages\TextMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;

/**
 * Sends a short test message to a phone (the seller's own), to check the number sends and its webhook answers (#48): the
 * first delivery back marks the webhook verified. The Fake and test numbers simulate that delivery. The app's Settings ›
 * WhatsApp and the store pages both send it from here.
 */
final class SendTestMessage
{
    public function __construct(private readonly SendMessage $send, private readonly OnboardNumber $onboard, private readonly TemplateSendLimit $limit) {}

    /**
     * @param  string  $field  the request's field holding the phone, for the 422
     * @return array{message_id: string, status: string, test: bool}
     */
    public function handle(string $numberId, string $phone, Request $request, ?string $sentBy, string $field = 'to'): array
    {
        $number = WhatsAppNumber::query()->find($numberId) ?? throw Problem::notFound('number-not-found', 'No such number.');
        try {
            $to = PhoneNumber::fromString($phone);
        } catch (InvalidArgumentException) {
            throw Problem::invalid([$field => ['Not a phone number.']]);
        }
        $this->limit->hit($request);
        $message = $this->send->handle($number, $to, new TextMessage('Trik ✓ WhatsApp is connected. · رقم WhatsApp متوصل بـ Trik.'), sentBy: $sentBy);
        if (in_array($number->provider, [Provider::Fake, Provider::Lab], true)) {
            $this->onboard->simulateWebhook($number);
        }

        return ['message_id' => $message->id, 'status' => $message->status->value, 'test' => (bool) $number->is_test];
    }
}
