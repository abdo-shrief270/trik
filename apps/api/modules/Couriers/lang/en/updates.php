<?php

declare(strict_types=1);

// Delivery updates to customers (#113), inside the 24-hour window.
return [
    'picked_up' => 'Hi :name 👋 Your order :number has shipped and is with the courier 📦',
    'in_transit' => 'Hi :name 👋 Your order :number is on its way 🚚',
    'out_for_delivery' => 'Hi :name 👋 Your order :number is out for delivery today 🚚 Please keep your phone close so the courier can reach you.',
    'failed_attempt' => 'Hi :name, the courier could not deliver your order :number today. They will try again soon; if your address or a better time changed, tell us here.',
    'delivered' => 'Hi :name 👋 Your order :number was delivered ✅ Thank you for choosing us!',
    'returned' => 'Hi :name, your order :number came back to us. If you would like us to send it again, tell us here.',
    'track' => 'Track it: :link',
];
