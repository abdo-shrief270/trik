<?php

declare(strict_types=1);

namespace Modules\Automations\Application\Jobs;

use App\Support\Queue\InOrder;
use App\Support\Queue\Turn;
use App\Support\Queue\WaitsItsTurn;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Modules\Automations\Application\AutomationIndex;
use Modules\Automations\Application\Enrollment;
use Modules\Automations\Domain\TriggerType;
use Modules\Confirmation\Application\ActiveConfirmations;
use Modules\Contacts\Application\ContactDirectory;
use Modules\WhatsApp\Application\CampaignRecipients;
use Throwable;

/**
 * The automations customers' messages start (#131, #247), one job per customer and webhook batch, inside the workspace: one
 * query for the customers' phones, one for those in the middle of a confirmation (their messages are the
 * confirmation's: never answered by an automation), one for recent campaign messages when a "campaign reply"
 * automation matched; then each entry (Enrollment). The trigger key is the customer's message: a retry starts nothing
 * twice. A "message received" automation held back for a keyword or button answer (`fallback`) starts only when no
 * answer's run started (blocked, once per customer, cooldown, the daily limit, its conditions).
 */
final class HandleInbound implements InOrder, ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use WaitsItsTurn;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    /** @param list<array{contact_id: string, conversation_id: string, number_id: string|null, message_id: string, reply_id?: string|null, matches: list<array{automation_id: string, version_id: string, trigger: string, keyword: string|null, fallback?: bool}>}> $items */
    public function __construct(public readonly array $items, public readonly ?string $phone = null) {}

    public function turn(): ?Turn
    {
        return count($this->items) === 1 ? Turn::customer($this->phone ?? null, $this->items[0]['message_id']) : null;
    }

    public function handle(Enrollment $enrollment, ContactDirectory $contacts, ActiveConfirmations $confirmations, CampaignRecipients $campaigns, TenantContext $tenant): void
    {
        $phones = array_map(fn (array $c): string => $c['phone'], $contacts->find(array_column($this->items, 'contact_id')));
        $busy = array_flip($confirmations->phones(array_values($phones)));

        $replyHours = [];
        foreach (AutomationIndex::forTriggers($tenant->require(), [TriggerType::CampaignReply]) as $a) {
            $replyHours[$a['id']] = (int) ($a['params']['within_hours'] ?? 72);
        }
        $recent = [];
        if ($replyHours !== [] && array_filter($this->items, fn (array $i): bool => in_array(TriggerType::CampaignReply->value, array_column($i['matches'], 'trigger'), true)) !== []) {
            $recent = $campaigns->recent(array_values($phones), CarbonImmutable::now()->subHours(max($replyHours)));
        }

        $failed = null;
        foreach ($this->items as $item) {
            $phone = $phones[$item['contact_id']] ?? null;
            if ($phone === null || isset($busy[$phone])) {
                continue;
            }
            // a "message received" automation held back for a keyword or button answer starts when no answer's run did
            $answered = false;
            $key = 'msg:'.$item['message_id'];
            $matches = $item['matches'];
            usort($matches, fn (array $a, array $b): int => (int) ($a['fallback'] ?? false) <=> (int) ($b['fallback'] ?? false));
            foreach ($matches as $m) {
                if (($m['fallback'] ?? false) === true && $answered) {
                    continue;
                }
                $context = ['message_id' => $item['message_id'], 'number_id' => $item['number_id'], 'conversation_id' => $item['conversation_id']];
                if ($m['trigger'] === TriggerType::CampaignReply->value) {
                    $sent = $recent[$phone] ?? null;
                    if ($sent === null || CarbonImmutable::parse($sent['at'])->lt(CarbonImmutable::now()->subHours($replyHours[$m['automation_id']] ?? 72))) {
                        continue;
                    }
                    $context['campaign_id'] = $sent['campaign_id'];
                }
                if ($m['keyword'] !== null) {
                    $context['keyword'] = $m['keyword'];
                }
                if (is_string($item['reply_id'] ?? null)) {
                    $context['reply_id'] = $item['reply_id']; // branches read it (`message.reply_id`, #66)
                }
                try {
                    $result = $enrollment->enter($m['automation_id'], $item['contact_id'], TriggerType::from($m['trigger']), $key, $context);
                    // answered when this message's own run is there: started now, or by an earlier try of this job (then
                    // enter() says `duplicate`, or `once` or `cooldown` because of that very run). Another message's live
                    // run (`duplicate` too) answers nothing here: the fallback starts
                    if (! $answered && in_array($m['trigger'], [TriggerType::Keyword->value, TriggerType::ButtonReply->value], true)) {
                        $answered = $result === 'started' || $enrollment->startedBy($m['automation_id'], $key);
                    }
                } catch (Throwable $e) {
                    report($e);
                    $failed = $e;
                    $answered = true; // unknown: never a second answer next to one that may have started
                }
            }
        }
        if ($failed !== null) {
            throw $failed; // retried: entries already made are duplicates now and start nothing
        }
    }
}
