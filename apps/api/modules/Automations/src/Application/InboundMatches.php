<?php

declare(strict_types=1);

namespace Modules\Automations\Application;

use App\Support\Automations\KeywordAnswers;
use App\Support\Features\Features;
use Modules\Automations\Domain\KeywordMatcher;
use Modules\Automations\Domain\TextNormalizer;
use Modules\Automations\Domain\TriggerType;
use Modules\Automations\Infrastructure\Models\Run;
use Modules\Contacts\Domain\StopWords;

/**
 * Which active automations a customer's message starts (#131, #247), from the cached index (no query on a hit):
 *  - keyword rules: the first that matches by priority answers, and only it (one answer per message);
 *  - "message received" automations: all of them, unless a keyword rule answers (the specific answer wins: they are
 *    listed as `fallback` and start only when the answer's run doesn't), and those for new conversations only when the
 *    conversation is new or reopened;
 *  - "campaign reply" automations: all of them (the job checks the campaign message);
 *  - "button reply" automations (#66): a reply button or list row whose id they name (or any), ahead of keywords.
 * A stop word starts nothing: Contacts records the opt-out and nobody answers it.
 */
final class InboundMatches implements KeywordAnswers
{
    /** A keyword rule's run this recent for the customer is taken as this message's own answer (it started first). */
    public const int RECENT_SECONDS = 120;

    /**
     * The active automations a customer's message can start.
     *
     * @return list<array{id: string, version_id: string, status: string, trigger: string, priority: int, exit_on_order: bool, params: array<string, mixed>, keywords: list<string>}>
     */
    public static function index(string $workspaceId): array
    {
        return AutomationIndex::forTriggers($workspaceId, [TriggerType::Keyword, TriggerType::MessageReceived, TriggerType::CampaignReply, TriggerType::ButtonReply]);
    }

    /**
     * @param  string|null  $replyId  the button or list row the message chose (#66)
     * @param  list<array{id: string, version_id: string, status: string, trigger: string, priority: int, exit_on_order: bool, params: array<string, mixed>, keywords: list<string>}>|null  $index  index(), read once for a batch
     * @return list<array{automation_id: string, version_id: string, trigger: string, keyword: string|null, fallback?: bool}>
     */
    public static function for(string $workspaceId, ?string $text, ?string $opened, ?string $replyId = null, ?array $index = null): array
    {
        $index ??= self::index($workspaceId);
        if ($index === [] || StopWords::matches($text)) {
            return [];
        }
        $folded = $text === null ? '' : TextNormalizer::fold($text);
        $out = [];
        $answered = false;
        // a button or row choice is the most specific answer: its automations answer it, and no keyword rule does
        if ($replyId !== null) {
            foreach ($index as $a) {
                $ids = is_array($a['params']['reply_ids'] ?? null) ? $a['params']['reply_ids'] : [];
                if ($a['trigger'] === TriggerType::ButtonReply->value && ($ids === [] || in_array($replyId, $ids, true))) {
                    $out[] = ['automation_id' => $a['id'], 'version_id' => $a['version_id'], 'trigger' => $a['trigger'], 'keyword' => null];
                    $answered = true;
                }
            }
        }
        foreach ($index as $a) {
            if ($a['trigger'] !== TriggerType::Keyword->value || $answered) {
                continue;
            }
            $keyword = KeywordMatcher::matches($folded, $a['keywords'], is_string($a['params']['match'] ?? null) ? $a['params']['match'] : 'word');
            if ($keyword !== null) {
                $out[] = ['automation_id' => $a['id'], 'version_id' => $a['version_id'], 'trigger' => $a['trigger'], 'keyword' => $keyword];
                $answered = true;
            }
        }
        foreach ($index as $a) {
            $generic = $a['trigger'] === TriggerType::MessageReceived->value
                && (($a['params']['new_conversation_only'] ?? false) !== true || $opened !== null);
            if ($generic && $answered) {
                // held back for the specific answer, unless its run doesn't start (HandleInbound)
                $out[] = ['automation_id' => $a['id'], 'version_id' => $a['version_id'], 'trigger' => $a['trigger'], 'keyword' => null, 'fallback' => true];
            } elseif ($generic || $a['trigger'] === TriggerType::CampaignReply->value) {
                $out[] = ['automation_id' => $a['id'], 'version_id' => $a['version_id'], 'trigger' => $a['trigger'], 'keyword' => null];
            }
        }

        return $out;
    }

    /**
     * With the customer, only when the matching rule's run starts (or started for this message: a run of it in the
     * last RECENT_SECONDS): a rule that won't start for them (blocked, once per customer, cooldown, the daily limit, its
     * conditions) doesn't hold back the welcome message. Without the customer, any matching rule answers (as before).
     */
    public function answers(string $workspaceId, ?string $text, ?string $contactId = null): bool
    {
        if ($text === null || ! Features::enabled('automations', $workspaceId) || StopWords::matches($text)) {
            return false;
        }
        $folded = TextNormalizer::fold($text);
        foreach (AutomationIndex::forTriggers($workspaceId, [TriggerType::Keyword]) as $a) {
            $keyword = KeywordMatcher::matches($folded, $a['keywords'], is_string($a['params']['match'] ?? null) ? $a['params']['match'] : 'word');
            if ($keyword === null) {
                continue;
            }
            if ($contactId === null) {
                return true;
            }

            // the first matching rule is the one that answers (InboundMatches::for)
            return Run::query()->where('automation_id', $a['id'])->where('contact_id', $contactId)
                ->where('created_at', '>', now()->subSeconds(self::RECENT_SECONDS))->exists()
                || app(Enrollment::class)->wouldStart($a['id'], $contactId, TriggerType::Keyword, ['keyword' => $keyword]);
        }

        return false;
    }
}
