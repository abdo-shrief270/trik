<?php

declare(strict_types=1);

// The message budget alert (E10), in the language of the person receiving it.
return [
    'scopes' => [
        'total' => 'message budget', 'marketing' => 'marketing messages cap', 'utility' => 'utility messages cap',
        'authentication' => 'authentication messages cap', 'service' => 'service messages cap',
    ],
    'categories' => [
        'marketing' => 'Marketing messages', 'utility' => 'Utility messages', 'authentication' => 'Authentication messages', 'service' => 'Service messages',
    ],
    'subject' => ['part' => ':workspace · :percent% of your monthly :budget', 'full' => ':workspace · Your monthly :budget is used up'],
    'title' => ['part' => 'You have used :percent% of your :budget', 'full' => 'Your :budget is used up'],
    'line' => ':workspace has spent :spent of its :limit :budget for :month (about :egp, an estimate).',
    'this_month' => 'this month',
    'left' => '{0} Today is the last day of the month.|{1} There is 1 day left in the month.|[2,*] There are :count days left in the month.',
    'spent' => '**:spent** spent',
    'of' => 'of :limit this month',
    'total' => 'Spent this month',
    'stop' => [
        'part' => 'At 100% new marketing campaigns will not start, because the hard stop is on. Order confirmations are never stopped.',
        'full' => 'New marketing campaigns will not start until next month, or until you raise the budget, because the hard stop is on. Order confirmations are never stopped.',
    ],
    'action' => 'Open message costs',
    'estimate' => 'The cost in EGP is an estimate. Meta bills message costs in US dollars.',
    'why' => 'You got this email because budget alerts of :workspace are sent to its owners and admins at 50%, 80% and 100%.',
    'settings' => 'Message costs settings',
];
