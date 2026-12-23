<?php

declare(strict_types=1);

// The number health alert (E9), in the language of the person receiving it.
return [
    'number' => [
        'number' => 'Number',
        'quality' => 'Quality rating',
        'was' => 'Was :quality, now',
        'ratings' => ['green' => 'high', 'yellow' => 'medium', 'red' => 'low'],
        'used' => 'Customers in the last 24 hours',
        'limit' => 'Messaging limit',
        'per_day' => ':limit customers every 24 hours',
        'name' => 'Display name',
        'changed' => 'Changed',
        'action' => 'Open number health',
        'why' => 'You got this email because you are the owner of the :workspace workspace. WhatsApp number alerts are sent to its owners.',
        'settings' => 'WhatsApp settings',
        'quality_dropped' => [
            'subject' => ':workspace · The quality of :number dropped',
            'title' => 'Your WhatsApp number\'s quality dropped',
            'line' => 'WhatsApp lowered the quality rating of :number. It still works and sends as usual, but if the rating drops again WhatsApp may restrict it.',
            'do' => '**What to do now:** send fewer marketing messages, and only to customers who agreed to get them.',
        ],
        'tier_limit_near' => [
            'subject' => ':workspace · :number is close to its WhatsApp limit',
            'title' => 'Your number is close to its limit',
            'line' => ':number reached :used of its :limit customers in the last 24 hours.',
            'do' => '**At the limit** WhatsApp stops new conversations until the 24 hours roll over. Leave big campaigns for tomorrow.',
        ],
        'number_restricted' => [
            'subject' => ':workspace · WhatsApp restricted :number',
            'title' => 'WhatsApp restricted your number',
            'line' => 'WhatsApp put a restriction on :number. Some messages may not go out until it is lifted.',
            'do' => '**What to do now:** open the number\'s health page to see the reason, and pause marketing messages.',
        ],
        'number_flagged' => [
            'subject' => ':workspace · WhatsApp put a warning on :number',
            'title' => 'WhatsApp put a warning on your number',
            'line' => 'WhatsApp put a warning on :number. If it goes on, WhatsApp may restrict the number.',
            'do' => '**What to do now:** open the number\'s health page to see the reason, and pause marketing messages.',
        ],
        'name_declined' => [
            'subject' => ':workspace · The display name of :number was declined',
            'title' => 'Your display name was declined',
            'line' => 'WhatsApp declined the display name of :number.',
            'do' => '**What to do now:** choose a name that matches your business and submit it again.',
        ],
    ],
];
