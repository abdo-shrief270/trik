<?php

declare(strict_types=1);

/*
 * The AI assistant and AI agent (WP22, modules/Ai/README.md). Behind the `ai_assist` and `ai_agent` features
 * (config/trik.php), off in production.
 */
return [
    // The language model: `fake` (deterministic, no network: tests and local), `anthropic` (the Messages API; needs
    // ANTHROPIC_API_KEY) or `none` (every AI request answers 503 `ai-unavailable` and the agent hands off). Production
    // defaults to `none` until a key is set and Abdo turns it on. System Lab (sandbox) workspaces always use `fake`.
    'provider' => env('AI_PROVIDER', env('APP_ENV', 'production') === 'production' ? 'none' : 'fake'),

    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'base_url' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
        'model' => env('AI_ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
        'version' => '2026-10-21',
        'timeout' => (int) env('AI_ANTHROPIC_TIMEOUT', 60),
        // a refused request (`stop_reason: refusal`) is re-run on a fallback model chosen by Anthropic (server side)
        'fallbacks' => (bool) env('AI_ANTHROPIC_FALLBACKS', true),
    ],

    // What a call costs, in millionths of a USD per million tokens (claude-sonnet-5-5: USD 2 in, USD 10 out). The fake
    // model is priced the same, so budgets behave the same in tests.
    'prices' => [
        'input_per_million' => (int) env('AI_PRICE_INPUT_PER_MILLION', 2_000_000),
        'output_per_million' => (int) env('AI_PRICE_OUTPUT_PER_MILLION', 10_000_000),
        'audio_per_minute' => (int) env('AI_PRICE_AUDIO_PER_MINUTE', 6_000),
    ],

    // The monthly AI budget of a workspace that set none (USD 20). The hard stop is always on: past the budget the
    // assistant answers 409 `ai-budget-reached` and the agent hands conversations to the team.
    'default_monthly_budget_micros' => (int) env('AI_DEFAULT_MONTHLY_BUDGET_MICROS', 20_000_000),

    'knowledge' => [
        // chunks per workspace (retrieval reads at most this many rows: no pgvector in CI's image)
        'max_chunks' => (int) env('AI_KNOWLEDGE_MAX_CHUNKS', 3000),
        'max_sources' => (int) env('AI_KNOWLEDGE_MAX_SOURCES', 200),
        // a fetched page or document is read up to this many bytes
        'max_bytes' => (int) env('AI_KNOWLEDGE_MAX_BYTES', 2_000_000),
        // pieces handed to the model per answer, and the least similarity worth handing
        'top_k' => (int) env('AI_KNOWLEDGE_TOP_K', 5),
        'min_score' => (float) env('AI_KNOWLEDGE_MIN_SCORE', 0.15),
    ],

    'agent' => [
        // model rounds per customer message (each tool call is a round)
        'max_rounds' => (int) env('AI_AGENT_MAX_ROUNDS', 4),
        // agent minutes a reply saves, for the results page (#265)
        'minutes_saved_per_reply' => (float) env('AI_AGENT_MINUTES_SAVED_PER_REPLY', 1.5),
        // a voice note still downloading or being scanned: the turn waits and tries again
        'voice_wait_seconds' => (int) env('AI_AGENT_VOICE_WAIT_SECONDS', 20),
    ],

    // per person, per minute
    'assist_rate_per_minute' => (int) env('AI_ASSIST_RATE_PER_MINUTE', 30),

    'queue' => env('AI_QUEUE', 'default'),
];
