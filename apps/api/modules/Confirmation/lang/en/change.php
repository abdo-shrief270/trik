<?php

declare(strict_types=1);

// What Trik writes to a customer who asks to change their order (#111). Buttons: 20 characters at most.
return [
    'menu' => 'Sure 👍 What would you like to change in order :number?',
    'buttons' => [
        'change_address' => 'Address',
        'change_items' => 'Items or quantity',
        'change_other' => 'Something else',
        'confirm' => 'Confirm',
        'change' => 'Change',
        'cancel' => 'Cancel',
    ],
    'ask_items' => 'Please write the change you would like (item, size, colour or quantity) and someone from our team will review it and get back to you.',
    'ask_other' => 'Please write the change you would like (for example the delivery day) and someone from our team will review it and get back to you.',
    'received' => 'We have your change request 🙏 Someone from our team will review it and reply.',
    'address_updated' => 'We saved your new address ✅ :line'."\n".'Shall we confirm order :number (:amount)?',
    'updated' => 'We updated your order :number ✅'."\n".':items'."\n".'Total on delivery: :amount',
    'confirm_question' => 'Shall we confirm the order?',
];
