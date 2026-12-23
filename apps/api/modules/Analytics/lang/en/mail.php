<?php

declare(strict_types=1);

// The digests (E7) and scheduled reports (E8), in the language of the person receiving them.
return [
    'about' => 'about :amount',
    'settings' => 'Report emails',
    'digest' => [
        'daily' => [
            'subject' => ':workspace · Daily summary, :day',
            'title' => 'Yesterday at :workspace',
            'line' => 'Good morning. Here is :weekday :day.',
            'why' => 'You got this email because the daily summary of :workspace is sent to :email every day at :time.',
            'stop' => 'Stop the daily summary',
        ],
        'weekly' => [
            'subject' => ':workspace · Weekly summary, :range',
            'title' => 'Last week at :workspace',
            'line' => 'Good morning. Here is the week of :range.',
            'why' => 'You got this email because the weekly summary of :workspace is sent to :email every Saturday at :time.',
            'stop' => 'Stop the weekly summary',
        ],
        'orders' => 'Orders',
        'conversations' => 'Conversations',
        'money' => 'Money',
        'new' => 'New',
        'confirmed' => 'Confirmed',
        'cancelled' => 'Cancelled',
        'waiting' => 'Still waiting',
        'unread' => 'Unread now',
        'overdue' => 'Overdue now',
        'revenue' => 'Confirmed revenue',
        'costs' => 'Message costs',
        'todo' => 'To do today: :what.',
        'and' => ' and ',
        'todo_orders' => '{1} **1 order** waits for confirmation|[2,*] **:count orders** wait for confirmation',
        'todo_overdue' => '{1} **1 conversation** is overdue|[2,*] **:count conversations** are overdue',
        'action' => 'Open reports',
        'estimate' => 'The cost in EGP is an estimate. Meta bills message costs in US dollars.',
    ],
    'report' => [
        'names' => ['dashboard' => 'Dashboard', 'funnel' => 'Order funnel', 'agents' => 'Agent performance', 'campaigns' => 'Campaign results', 'costs' => 'Message costs'],
        'subject' => ':workspace · :report, :range',
        // inside a sentence
        'in_text' => ['dashboard' => 'dashboard', 'funnel' => 'order funnel', 'agents' => 'agent performance', 'campaigns' => 'campaign results', 'costs' => 'message costs'],
        'title' => ['weekly' => 'Your weekly :name report', 'monthly' => 'Your monthly :name report'],
        'line' => 'The :name report for **:range** is attached.',
        'file' => 'Attached · :size KB · opens in Excel',
        'placed' => 'Orders placed',
        'confirmed' => 'Confirmed',
        'shipped' => 'Shipped',
        'delivered' => 'Delivered',
        'of_placed' => ':share of placed',
        'refused' => 'Refused at the door',
        'action' => 'Open the report in Trik',
        'when' => ['weekly' => 'every Monday at :time', 'monthly' => 'on the 1st of every month at :time'],
        'why_by' => 'You got this email because :by set this report to be sent to you :when.',
        'why' => 'You got this email because this report of :workspace is set to be sent to you :when.',
    ],
];
