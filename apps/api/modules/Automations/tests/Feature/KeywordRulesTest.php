<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentSource;
use Modules\Orders\Application\RecordOrder;

require_once __DIR__.'/../AutomationsHelpers.php';

/** A keyword rule answering the price question (#131). */
function autoPriceRule(array $headers, array $keywords = ['السعر', 'price'], string $match = 'word', int $priority = 100, string $answer = 'الأسعار على صفحة كل منتج يا {{contact.first_name}}'): string
{
    return autoLive($headers, [
        'trigger' => ['type' => 'keyword', 'keywords' => $keywords, 'match' => $match],
        'settings' => ['purpose' => 'utility'],
        'steps' => [['id' => 'answer', 'type' => 'send_text', 'text' => ['ar' => $answer, 'en' => 'Prices are on each product page']]],
    ], 'Price FAQ', ['priority' => $priority]);
}

beforeEach(function (): void {
    $this->a = autoWorkspace();
});

it('answers a keyword through the webhook, folding Arabic diacritics, tatweel and alef forms', function (): void {
    autoPriceRule($this->a['headers']);

    autoWrites($this->a['number'], '201011110001', 'كام ألسِّعـــر؟');

    $sent = autoSent($this->a['ws'], '201011110001');
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['body']['text']['body'])->toBe('الأسعار على صفحة كل منتج يا Mona')
        ->and($sent[0]['automatic'])->toBeTrue();
    $run = autoRuns($this->a['ws'])[0];
    expect($run->status)->toBe('completed')
        ->and(json_decode((string) $run->context, true))->toMatchArray(['keyword' => 'السعر']);
    $step = autoSteps($this->a['ws'], $run->id)[0];
    expect($step->status)->toBe('done')->and((int) $step->cost_micros)->toBe(0)->and($step->message_id)->not->toBeNull();

    // the conversation stays waiting for a person: an automatic message answers nothing (#231)
    expect(inboxAs($this->a['headers'])->getJson('/v1/inbox/conversations')->json('data.0.response.awaiting_since'))->not->toBeNull();
});

it('matches Arabic-Indic digits, whole words only in word mode, and the whole message in exact mode', function (): void {
    autoPriceRule($this->a['headers'], ['عرض 3'], 'word', 10, 'عرض ٣ متاح');
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['hi'], 'match' => 'exact'],
        'steps' => [['id' => 'hello', 'type' => 'send_text', 'text' => ['en' => 'Hello!']]]], 'Hi');

    autoWrites($this->a['number'], '201011110002', 'عايز عرض ٣ لو سمحت');
    autoWrites($this->a['number'], '201011110003', 'عايز عرضين');
    autoWrites($this->a['number'], '201011110004', 'Hi!');
    autoWrites($this->a['number'], '201011110005', 'hi, how much is it');

    expect(autoSent($this->a['ws'], '201011110002'))->toHaveCount(1)
        ->and(autoSent($this->a['ws'], '201011110003'))->toBe([])
        ->and(autoSent($this->a['ws'], '201011110004')[0]['body']['text']['body'])->toBe('Hello!')
        ->and(autoSent($this->a['ws'], '201011110005'))->toBe([]);
});

it('answers once per message with the rule of the lowest priority, and a keyword answer wins over "message received"', function (): void {
    $first = autoPriceRule($this->a['headers'], ['price'], 'word', 5, 'first');
    autoPriceRule($this->a['headers'], ['price'], 'word', 50, 'second');
    $generic = autoLive($this->a['headers'], ['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'hi', 'type' => 'send_text', 'text' => ['ar' => 'generic']]]], 'Any');

    autoWrites($this->a['number'], '201011110006', 'what is the price?', 'wamid.P1');
    expect(array_map(fn (array $m): string => $m['body']['text']['body'], autoSent($this->a['ws'], '201011110006')))->toBe(['first']);

    autoWrites($this->a['number'], '201011110006', 'thanks', 'wamid.P2');
    expect(array_column(autoRuns($this->a['ws']), 'automation_id'))->toBe([$first, $generic]);

    // the same message redelivered starts nothing
    autoWrites($this->a['number'], '201011110006', 'what is the price?', 'wamid.P1');
    expect(autoRuns($this->a['ws']))->toHaveCount(2);
});

it('never answers a customer in the middle of a confirmation, nor a stop word', function (): void {
    autoPriceRule($this->a['headers'], ['price', 'stop']);
    inboxAs($this->a['headers'])->putJson('/v1/confirmation/settings', [
        'enabled' => true, 'number_id' => $this->a['number']->id, 'template_name' => 'order_confirmation', 'template_language' => 'ar',
    ])->assertOk();
    inWs($this->a['ws'], fn () => app(RecordOrder::class)->handle(powerupOrder('AU-1', '01011110007')));

    autoWrites($this->a['number'], '201011110007', 'price?');
    autoWrites($this->a['number'], '201011110008', 'STOP');

    expect(autoRuns($this->a['ws']))->toBe([]);
});

it('skips a customer who opted out, and keeps the cooldown and the daily limit per customer', function (): void {
    config(['automations.max_runs_per_contact_per_day' => 2]);
    autoLive($this->a['headers'], ['trigger' => ['type' => 'keyword', 'keywords' => ['price']], 'settings' => ['cooldown_minutes' => 60],
        'steps' => [['id' => 'a', 'type' => 'send_text', 'text' => ['en' => 'A']]]], 'Cooldown');
    autoLive($this->a['headers'], ['trigger' => ['type' => 'message_received'], 'steps' => [['id' => 'b', 'type' => 'send_text', 'text' => ['en' => 'B']]]], 'Any');

    autoWrites($this->a['number'], '201011110009', 'price');   // A ("any" stays back for the keyword's answer)
    autoWrites($this->a['number'], '201011110009', 'price');   // cooldown: the keyword's run doesn't start, so "any" answers: B (2 runs today)
    autoWrites($this->a['number'], '201011110009', 'hello');   // the daily limit
    autoWrites($this->a['number'], '201011110009', 'hello 2'); // the daily limit
    expect(array_map(fn (array $m): string => $m['body']['text']['body'], autoSent($this->a['ws'], '201011110009')))->toBe(['A', 'B']);

    $contact = inWs($this->a['ws'], fn () => app(ContactDirectory::class)->idForPhone('201011110010'));
    expect($contact)->toBeNull();
    autoWrites($this->a['number'], '201011110010', 'hello');
    $contact = (string) inWs($this->a['ws'], fn () => app(ContactDirectory::class)->idForPhone('201011110010'));
    inWs($this->a['ws'], fn () => app(ContactConsents::class)->revoke($contact, ConsentPurpose::Utility, ConsentSource::Manual, null));
    $this->travel(2)->days();
    autoWrites($this->a['number'], '201011110010', 'hello again');
    $runs = array_values(array_filter(autoRuns($this->a['ws']), fn (object $r): bool => $r->contact_id === $contact));
    expect(autoSteps($this->a['ws'], $runs[1]->id)[0]->code)->toBe('opted-out')
        ->and(autoSent($this->a['ws'], '201011110010'))->toHaveCount(1);
});

it('lets a keyword answer replace the welcome message, but not the away message', function (): void {
    autoPriceRule($this->a['headers'], ['price'], 'word', 1, 'Price answer');
    inboxAs($this->a['headers'])->patchJson('/v1/team/rules', ['messages' => ['welcome' => ['enabled' => true, 'text' => ['en' => 'Welcome!']]]])->assertOk();

    autoWrites($this->a['number'], '201011110011', 'price please');
    autoWrites($this->a['number'], '201011110012', 'hello there');

    expect(array_map(fn (array $m): string => $m['body']['text']['body'], autoSent($this->a['ws'], '201011110011')))->toBe(['Price answer'])
        ->and(array_map(fn (array $m): string => $m['body']['text']['body'], autoSent($this->a['ws'], '201011110012')))->toBe(['Welcome!']);
});

it('keeps the webhook batch within its query budget with keyword rules published', function (): void {
    autoPriceRule($this->a['headers']);
    autoWrites($this->a['number'], '201011110013', 'warm up'); // the index is cached by the first batch

    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    autoWrites($this->a['number'], '201011110014', 'no keyword here');
    $withoutMatch = $queries;

    // a message that matches nothing: the cached index, no query of ours (the webhook request itself costs the rest)
    expect(autoRuns($this->a['ws']))->toBe([])->and($withoutMatch)->toBeLessThan(60);
});
