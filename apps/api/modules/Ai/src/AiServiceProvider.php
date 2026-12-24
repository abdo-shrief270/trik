<?php

declare(strict_types=1);

namespace Modules\Ai;

use App\Support\Modules\ModuleServiceProvider;
use App\Support\Privacy\PersonalDataRegistry;
use Illuminate\Support\Facades\Event;
use Modules\Ai\Application\AiPersonalData;
use Modules\Ai\Application\Contracts\LlmProvider;
use Modules\Ai\Application\Listeners;
use Modules\Ai\Infrastructure\Llm\AnthropicLlmProvider;
use Modules\Ai\Infrastructure\Llm\DisabledLlmProvider;
use Modules\Ai\Infrastructure\Llm\FakeLlmProvider;
use Modules\Inbox\Application\Events\CustomersWrote;
use Modules\WhatsApp\Application\Events\MessagesLogged;

/** The AI assistant and AI agent (WP22): see modules/Ai/README.md. */
final class AiServiceProvider extends ModuleServiceProvider
{
    protected function permissions(): array
    {
        return [
            'ai.assist.use' => 'Use the AI assistant: suggested replies, summaries, rewrites, translation, voice note transcripts; pause or resume the agent in a conversation',
            'ai.settings.view' => 'See the AI agent\'s settings, knowledge, answers, results and AI usage',
            'ai.settings.manage' => 'Configure the AI agent (persona, rules, allowed order actions), its knowledge and the AI budget',
            'ai.answers.review' => 'Rate and correct the AI agent\'s answers (corrections can join its knowledge)',
        ];
    }

    protected function registerModule(): void
    {
        // scoped: Octane and queue workers start each request or job with a fresh fake (its script and log)
        $this->app->scoped(FakeLlmProvider::class);
        $this->app->bind(LlmProvider::class, fn (): LlmProvider => match (config('ai.provider')) {
            'anthropic' => new AnthropicLlmProvider,
            // never in production (lab workspaces get it from AiClient): made-up answers would reach real customers
            'fake' => app()->isProduction() ? new DisabledLlmProvider : app(FakeLlmProvider::class),
            default => new DisabledLlmProvider,
        });
    }

    protected function bootModule(): void
    {
        Event::listen(CustomersWrote::class, [Listeners::class, 'customersWrote']);
        // Synchronous, inside the transaction that logs the message (MessagesLogged's in-transaction rules): one statement.
        Event::listen(MessagesLogged::class, [Listeners::class, 'messagesLogged']);
        app(PersonalDataRegistry::class)->register(AiPersonalData::class);
    }
}
