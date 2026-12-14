<?php

declare(strict_types=1);

// What Trik writes to a customer when it asks for their address (#108).
return [
    'ask' => 'Hi :name 👋 To deliver your order :number (:amount), please send your full address: governorate and area, street, building number, floor and flat, and a landmark nearby. Or simply share your location 📍',
    'follow_up' => [
        'area' => 'Thanks 🙏 Just the area and governorate, please (e.g. Nasr City, Cairo).',
        'district' => 'Thanks 🙏 Which area exactly? (e.g. Maadi, Dokki, Smouha)',
        'street' => 'Thanks 🙏 Please send the street name and the building number.',
        'details' => 'Thanks 🙏 Please send the building number and a landmark nearby, so the courier finds you easily.',
    ],
    'captured' => 'Thank you! We have your address ✅ :line',
    'escalated' => 'Thank you, someone from our team will call you to confirm the address.',
];
