<?php

declare(strict_types=1);

// The review request after delivery (#114). Buttons: 20 characters at most.
return [
    'ask' => 'Hi :name 👋 Did order :number reach you well? We would love to know how it went.',
    'buttons' => [
        'good' => 'Great 😍',
        'okay' => 'Okay 🙂',
        'bad' => 'Not happy 😞',
    ],
    'thanks' => [
        'good' => 'Thank you so much for your feedback 🙏 We are glad you are happy!',
        'okay' => 'Thank you for your feedback 🙏 We will do better next time.',
        'bad' => 'We are very sorry it was not the experience you deserve 🙏 Someone from our team will reach out to make it right.',
    ],
    'link' => 'If you would like to leave a review: :link',
];
