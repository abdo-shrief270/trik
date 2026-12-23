<?php

declare(strict_types=1);

use Modules\Workspaces\Domain\WorkspaceRole;

require_once __DIR__.'/../AutomationsHelpers.php';

/* The automations list (W41): every automation's 30-day numbers in one call, and the list by priority. */
beforeEach(function (): void {
    $this->a = autoWorkspace('List Store');
});

function alRule(array $headers, string $keyword, int $priority, string $name): string
{
    return autoLive($headers, [
        'trigger' => ['type' => 'keyword', 'keywords' => [$keyword], 'match' => 'word'],
        'settings' => ['purpose' => 'utility'],
        'steps' => [['id' => 'answer', 'type' => 'send_text', 'text' => ['ar' => 'تمام', 'en' => 'OK']]],
    ], $name, ['priority' => $priority]);
}

it('sums every automation\'s runs and messages over the window in one call', function (): void {
    $price = alRule($this->a['headers'], 'price', 50, 'Price');
    $hours = alRule($this->a['headers'], 'hours', 10, 'Hours');
    autoWrites($this->a['number'], '201011110001', 'price?');
    autoWrites($this->a['number'], '201011110002', 'price please');

    $res = inboxAs($this->a['headers'])->getJson('/v1/automations/summary')->assertOk()->assertJsonPath('meta.days', 30);
    $rows = collect($res->json('data'))->keyBy('automation_id');
    expect($rows[$price]['runs'])->toBe(2)->and($rows[$price]['completed'])->toBe(2)->and($rows[$price]['messages'])->toBe(2)
        ->and($rows[$price]['cost_egp']['currency'])->toBe('EGP')->and($rows->has($hours))->toBeFalse();

    // outside the window, nothing
    $this->travel(8)->days();
    inboxAs($this->a['headers'])->getJson('/v1/automations/summary?days=7')->assertOk()->assertJsonCount(0, 'data');
    inboxAs($this->a['headers'])->getJson('/v1/automations/summary?days=91')->assertUnprocessable();

    // another workspace sees none; an agent may not look
    $other = autoWorkspace('Other');
    inboxAs($other['headers'])->getJson('/v1/automations/summary')->assertOk()->assertJsonCount(0, 'data');
    $agent = teammate($this->a['ws'], WorkspaceRole::Agent);
    inboxAs($agent['headers'])->getJson('/v1/automations/summary')->assertForbidden();
});

it('lists by priority, lower first, a page at a time', function (): void {
    $c = alRule($this->a['headers'], 'c', 300, 'C');
    $a = alRule($this->a['headers'], 'a', 5, 'A');
    $b = alRule($this->a['headers'], 'b', 40, 'B');

    $first = inboxAs($this->a['headers'])->getJson('/v1/automations?sort=priority&per_page=2')->assertOk();
    expect($first->json('data.*.id'))->toBe([$a, $b]);
    $next = $first->json('meta.next_cursor');
    inboxAs($this->a['headers'])->getJson('/v1/automations?sort=priority&per_page=2&cursor='.urlencode((string) $next))->assertOk()->assertJsonPath('data.*.id', [$c]);
    expect(inboxAs($this->a['headers'])->getJson('/v1/automations')->json('data.*.id'))->toBe([$b, $a, $c]);
    inboxAs($this->a['headers'])->getJson('/v1/automations?sort=name')->assertUnprocessable();
});
