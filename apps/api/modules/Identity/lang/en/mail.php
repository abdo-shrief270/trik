<?php

declare(strict_types=1);

// Emails to a signed-up person, in their language (#89): users.locale, applied by Laravel when the mail is sent.
return [
    'device' => ':browser on :os',
    'verify' => [
        'subject' => 'Confirm your email for Trik',
        'title' => 'Confirm your email',
        'line' => 'Tap the button below to confirm your email address. After that you can connect your WhatsApp number and your store.',
        'action' => 'Confirm my email',
        'expires' => 'The button works for :count minutes. If it doesn\'t open, copy this link into your browser:',
        'ignore' => 'If you did not create a Trik account, ignore this email.',
        'why' => 'You got this email because someone signed up for Trik with :email.',
    ],
    'reset' => [
        'subject' => 'Reset your Trik password',
        'title' => 'Choose a new password',
        'line' => 'You asked to reset the password of your Trik account. The button opens a page where you choose a new one.',
        'asked' => 'Asked',
        'from' => 'From',
        'works' => 'Link works for',
        'expires' => ':count minutes, once',
        'action' => 'Choose a new password',
        'ignore' => 'If you did not ask for this, ignore this email: your password stays the same.',
        'why' => 'You got this email because a password reset was asked for :email.',
    ],
    'change_email' => [
        'subject' => 'Confirm your new email for Trik',
        'title' => 'Confirm your new email',
        'line' => 'You asked to use this address for your Trik account. Tap the button below to confirm it.',
        'action' => 'Confirm my new email',
        'expires' => 'The button works for :count minutes. If it doesn\'t open, copy this link into your browser:',
        'ignore' => 'If you did not ask for this, ignore this email: nothing changes.',
        'why' => 'You got this email because someone asked to use :email for their Trik account.',
    ],
    'notice' => [
        'when' => 'When',
        'new_email' => 'New email',
        'you' => 'If this was you, there is nothing to do.',
        'never_asks' => 'Trik never asks for your password or a code by email, WhatsApp or phone.',
        'why' => 'You got this email because security notices are always sent to the owner of an account. They cannot be turned off.',
        'settings' => 'Security settings',
        'password_changed' => [
            'subject' => 'Your Trik password was changed',
            'title' => 'Your password was changed',
            'line' => 'The password of your Trik account was just changed, and your other devices were signed out.',
            'not_you' => '**Not you?** Choose a new password right away with "Forgot password" on the sign-in page, then tell Trik support on WhatsApp.',
            'action' => 'Review signed-in devices',
        ],
        'email_change_requested' => [
            'subject' => 'Someone asked to change the email on your Trik account',
            'title' => 'A new email was asked for',
            'line' => 'A request was made to change the email on your account to :email. It changes only once that address confirms it.',
            'not_you' => '**Not you?** Change your password now: that cancels the request and signs out your other devices.',
            'action' => 'Open security settings',
        ],
        'email_in_use' => [
            'subject' => 'Someone tried to use your email on another Trik account',
            'title' => 'Your email already has an account',
            'line' => 'Someone asked to use this address on their Trik account, but it already has an account of its own.',
            'next' => 'Nothing changed. If it was you, sign in with this address instead; if not, you can ignore this email.',
            'why' => 'You got this email because this address has a Trik account.',
        ],
        'email_changed_self' => [
            'subject' => 'The email on your Trik account was changed',
            'title' => 'Your email was changed',
            'line' => 'The email on your Trik account is now :email.',
            'not_you' => '**Not you?** Tell Trik support on WhatsApp right away.',
        ],
        'email_changed' => [
            'subject' => 'The email on your Trik account was changed',
            'title' => 'Your email was changed',
            'line' => 'At your request, Trik support changed the email on your account to :email.',
            'not_you' => '**Not you?** Tell Trik support on WhatsApp right away.',
        ],
        'two_factor_reset' => [
            'subject' => 'Two-step sign-in was turned off on your Trik account',
            'title' => 'Two-step sign-in was turned off',
            'line' => 'At your request, Trik support turned off two-step sign-in on your account and signed you out everywhere. Turn it back on as soon as you sign in.',
            'not_you' => '**Not you?** Tell Trik support on WhatsApp right away.',
            'action' => 'Turn it back on',
        ],
    ],
];
