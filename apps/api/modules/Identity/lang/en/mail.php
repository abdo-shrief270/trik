<?php

declare(strict_types=1);

// Emails to a signed-up person, in their language (#89): users.locale, applied by Laravel when the mail is sent.
return [
    'hello' => 'Hello,',
    'verify' => [
        'subject' => 'Confirm your email for Trik',
        'line' => 'Tap the button below to confirm your email address.',
        'action' => 'Confirm my email',
        'ignore' => 'If you did not create a Trik account, ignore this email.',
    ],
    'reset' => [
        'subject' => 'Reset your Trik password',
        'line' => 'You asked to reset the password of your Trik account.',
        'action' => 'Choose a new password',
        'expires' => 'This link works for :count minutes.',
        'ignore' => 'If you did not ask for this, ignore this email: your password stays the same.',
    ],
    'change_email' => [
        'subject' => 'Confirm your new email for Trik',
        'line' => 'You asked to use this address for your Trik account. Tap the button below to confirm it.',
        'action' => 'Confirm my new email',
        'expires' => 'This link works for :count minutes.',
        'ignore' => 'If you did not ask for this, ignore this email: nothing changes.',
    ],
    'notice' => [
        'password_changed' => [
            'subject' => 'Your Trik password was changed',
            'line' => 'The password of your Trik account was just changed, and your other devices were signed out.',
        ],
        'email_change_requested' => [
            'subject' => 'Someone asked to change the email on your Trik account',
            'line' => 'A request was made to change the email on your account to :email. It changes only once that address confirms it.',
            'next' => 'If it was not you, change your password now: that cancels the request and signs out your other devices.',
        ],
        'email_in_use' => [
            'subject' => 'Someone tried to use your email on another Trik account',
            'line' => 'Someone asked to use this address on their Trik account, but it already has an account of its own.',
            'next' => 'Nothing changed. If it was you, sign in with this address instead; if not, you can ignore this email.',
        ],
        'email_changed_self' => [
            'line' => 'The email on your Trik account is now :email.',
        ],
        'two_factor_reset' => [
            'subject' => 'Two-step sign-in was turned off on your Trik account',
            'line' => 'At your request, Trik support turned off two-step sign-in on your account and signed you out everywhere.',
            'next' => 'Turn it back on in Settings → Account as soon as you sign in.',
        ],
        'email_changed' => [
            'subject' => 'The email on your Trik account was changed',
            'line' => 'At your request, Trik support changed the email on your account to :email.',
        ],
        'not_you' => 'If you did not ask for this, reply on WhatsApp to Trik support right away.',
    ],
];
