<?php

declare(strict_types=1);

// The "webhook switched off" email (E14), in the language of the person receiving it.
return [
    'webhook' => [
        'subject' => ':workspace · A failing webhook was switched off',
        'title' => 'We switched off a failing webhook',
        'line' => 'A webhook of :workspace failed every time for more than :days days, so we stopped sending to it. Nothing else in Trik is affected.',
        'address' => 'Sends to',
        'failed' => 'Failed',
        'in_a_row' => '{1} once|[2,*] :count times in a row',
        'since' => 'First failure',
        'answer' => 'Last answer',
        'no_answer' => 'No answer',
        'missed' => 'Events not delivered',
        'kept' => ':count, kept for :days days',
        'next' => 'Fix the address or your server, switch the webhook back on, then replay the missed events from its delivery log.',
        'action' => 'Open developer settings',
        'why' => 'You got this email because you are the owner of the :workspace workspace and it has a webhook.',
        'settings' => 'Developer settings',
    ],
];
