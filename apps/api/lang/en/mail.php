<?php

declare(strict_types=1);

// What every email shares (App\Support\Mail). Each module's own emails are in its lang/<locale>/mail.php.
return [
    'hello' => 'Hello,',
    'hello_name' => 'Hello :name,',
    'address' => 'Trik, Cairo, Egypt',
    'help' => 'Help',
    'privacy' => 'Privacy',
    'range' => ':from to :to',
    'zones' => [
        'Africa/Cairo' => 'Cairo time', 'Asia/Riyadh' => 'Riyadh time', 'Asia/Dubai' => 'Dubai time', 'Asia/Kuwait' => 'Kuwait time',
        'Asia/Qatar' => 'Doha time', 'Asia/Bahrain' => 'Manama time', 'Asia/Muscat' => 'Muscat time', 'Asia/Amman' => 'Amman time',
    ],
];
