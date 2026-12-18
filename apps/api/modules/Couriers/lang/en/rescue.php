<?php

declare(strict_types=1);

// Delivery rescue (#196): after a failed delivery attempt. Button titles: at most 20 characters.
return [
    'ask' => 'Hi :name, the courier couldn\'t deliver your order :number today. When should we try again? If the address needs fixing, tell us.',
    'buttons' => [
        'tomorrow' => 'Tomorrow',
        'later' => 'Another day',
        'address' => 'Fix the address',
    ],
    'pick_day' => 'Pick a day for the delivery:',
    'ask_address' => 'Please send the correct address for order :number in full (governorate, area, street, building, floor and flat), or share your location.',
    'rescheduled' => 'Done: the courier will come on :day.',
    'address_updated' => 'Done: we updated the address and told the courier. They will contact you.',
];
