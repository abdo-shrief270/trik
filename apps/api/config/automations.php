<?php

declare(strict_types=1);

// Automations (WP21: #245, #131, #130, #240). Defaults Abdo may change; see modules/Automations/README.md.
return [
    // Runs one customer may start in 24 hours, across all automations (a storm guard: keyword answers, order updates…).
    'max_runs_per_contact_per_day' => (int) env('AUTOMATIONS_MAX_RUNS_PER_CONTACT_DAY', 10),

    // Automations per workspace (archived ones aside), and how many may be active at once.
    'max_automations' => (int) env('AUTOMATIONS_MAX', 200),
    'max_active' => (int) env('AUTOMATIONS_MAX_ACTIVE', 50),

    // Messages one run may send (text and template steps that sent). The step past it fails the run
    // (`message-cap-reached`, audited as automation.message_cap_reached): a loop of sends never floods a customer.
    'max_messages_per_run' => (int) env('AUTOMATIONS_MAX_MESSAGES_PER_RUN', 10),

    // Steps one job takes before it queues itself again (a long chain of instant steps never holds a worker).
    'steps_per_job' => 25,

    // The minute tick: waits that are due, at most this many per shard per minute (the rest the next minute).
    'tick_limit' => (int) env('AUTOMATIONS_TICK_LIMIT', 2000),

    // A run left "running" this long (its worker died) is queued again by the tick.
    'stuck_minutes' => 10,

    // Scheduled triggers: abandoned carts read per tick, win-back customers per queued page.
    'scheduled_batch' => 500,

    // Webhook steps: seconds to answer, and the most of an answer read (only its status is used; longer answers are cut).
    'webhook_timeout' => 10,
    'webhook_max_response_bytes' => 65536,

    // Finished runs (and their steps) are deleted after this many days (`automations:tick --prune`, daily).
    'keep_days' => (int) env('AUTOMATIONS_KEEP_DAYS', 90),
];
