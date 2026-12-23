<?php

declare(strict_types=1);

// A workspace's emails (E3 and the feature notices), in the language of the person receiving them.
return [
    'roles' => [
        'owner' => 'Owner', 'admin' => 'Admin', 'supervisor' => 'Supervisor', 'agent' => 'Agent', 'confirmation_agent' => 'Confirmation agent',
        'marketer' => 'Marketer', 'read_only' => 'Read-only', 'custom' => 'Custom role',
    ],
    'invitation' => [
        'subject' => ':workspace · An invitation to join Trik',
        'title' => ['by' => ':inviter invited you to :workspace', 'nobody' => 'You are invited to :workspace'],
        'line' => [
            'by' => ':inviter invited you to join the :workspace team on Trik. You will answer customers and confirm orders together, from one place.',
            'nobody' => 'You are invited to join the :workspace team on Trik. You will answer customers and confirm orders together, from one place.',
        ],
        'for' => 'Invitation for',
        'role' => 'Your role',
        'until' => 'Link works until',
        'once' => ':date, once',
        'action' => 'Join the team',
        'ignore' => 'If you weren\'t expecting this, ignore this email. No account is made unless you press the button.',
        'why' => [
            'by' => 'You got this email because :inviter typed your address in an invitation from the :workspace workspace on Trik.',
            'nobody' => 'You got this email because your address was typed in an invitation from the :workspace workspace on Trik.',
        ],
    ],
    'feature_ready' => [
        'subject' => ':workspace · :feature is ready',
        'title' => ':feature is ready',
        'line' => ':feature is now on for :workspace, as you asked.',
        'action' => 'Open Trik',
        'why' => 'You got this email because you asked to be told when :feature is ready. It is sent once.',
    ],
    'upgrade' => [
        'subject' => ':workspace · :asker asked for an upgrade',
        'title' => ':asker asked for an upgrade',
        'line' => ':asker would like to use :feature in :workspace.',
        'someone' => 'Someone on your team',
        'feature' => 'Feature',
        'plan' => 'Included in the plan',
        'action' => 'See the plans',
        'why' => 'You got this email because you are the owner of the :workspace workspace on Trik.',
    ],
];
