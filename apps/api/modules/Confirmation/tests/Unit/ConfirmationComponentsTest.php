<?php

declare(strict_types=1);

use Modules\Confirmation\Application\ConfirmationEngine;
use Modules\Orders\Application\OrderSnapshot;
use Modules\Orders\Domain\OrderStatus;
use Modules\WhatsApp\Application\OutgoingMessages;

/*
 * Values from stores as typed: a name on two lines, a tab, a padded order number. WhatsApp fails a template message
 * whose parameters have new lines, tabs or more than 4 spaces in a row (132018), after it was queued.
 */

function confirmationSnapshot(?string $name, string $number = '#1048', string $currency = 'EGP'): OrderSnapshot
{
    return new OrderSnapshot('01a21897-22bb-705e-a14f-fab60fab6398', '01a21897-22bb-705e-a14f-fab60fab6399', $number, OrderStatus::New, 'cod', '201012345678', $name, 95000, $currency, false);
}

it('cleans the customer name, order number and amount the way WhatsApp accepts them', function (): void {
    $parameters = ConfirmationEngine::components('run', confirmationSnapshot("  Mona\nAli\t\tHassan       Store\r\n", "#10\n48", "EGP\x00"))[0]['parameters'];
    $texts = array_column($parameters, 'text');

    expect($texts)->toBe(['Mona Ali Hassan    Store', '#10 48', '950 EGP'])
        ->and(array_filter($texts, fn (string $t): bool => preg_match(OutgoingMessages::TEMPLATE_TEXT, $t) === 1))->toBe([]);
});

it('greets a customer without a usable name generically', function (?string $name): void {
    expect(ConfirmationEngine::components('run', confirmationSnapshot($name))[0]['parameters'][0]['text'])->toBe('عميلنا');
})->with(['no name' => [null], 'only white space' => ["  \n\t  "]]);

it('writes the amount in the template\'s language and with the currency\'s digits', function (string $language, string $currency, string $amount): void {
    $order = confirmationSnapshot(null, currency: $currency); // 95000 minor units
    $texts = array_column(ConfirmationEngine::components('run', $order, $language)[0]['parameters'], 'text');
    expect($texts)->toBe([$language === 'ar' ? 'عميلنا' : 'there', '#1048', $amount]);
})->with([
    'Arabic, pounds' => ['ar', 'EGP', '950 ج.م'],
    'English, pounds' => ['en', 'EGP', '950 EGP'],
    'Arabic, Kuwaiti dinars (three digits)' => ['ar', 'KWD', '95 د.ك'],
]);

it('cleans template values with one rule', function (string $raw, string $clean): void {
    expect(OutgoingMessages::cleanTemplateText($raw))->toBe($clean)
        ->and(preg_match(OutgoingMessages::TEMPLATE_TEXT, $clean))->toBe(0);
})->with([
    'new lines' => ["a\nb\r\nc", 'a b c'],
    'tabs and controls' => ["a\tb\x00c\x7Fd", 'a b c d'],
    'five or more spaces' => ['a      b', 'a    b'],
    'four spaces stay' => ['a    b', 'a    b'],
    'Arabic untouched' => ['منى  علي', 'منى  علي'],
    'trimmed' => ["  \n منى \t", 'منى'],
]);
