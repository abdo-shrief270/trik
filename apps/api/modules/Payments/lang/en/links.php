<?php

declare(strict_types=1);

// Payment links (#215) and the prepaid offer (#189), sent inside the 24-hour window.
return [
    'order' => 'You can pay for order :number (:amount) online here: :url',
    'prepaid' => 'Pay for order :number online now and save :saved: just :amount instead of cash on delivery. The link works for :hours hours: :url',
];
