<?php

declare(strict_types=1);

// What every email shares (App\Support\Mail). Each module's own emails are in its lang/<locale>/mail.php.
return [
    'hello' => 'أهلاً،',
    'hello_name' => 'أهلاً :name،',
    'address' => 'تريك، القاهرة، مصر',
    'help' => 'المساعدة',
    'privacy' => 'الخصوصية',
    'range' => ':from لـ :to',
    'zones' => [
        'Africa/Cairo' => 'بتوقيت القاهرة', 'Asia/Riyadh' => 'بتوقيت الرياض', 'Asia/Dubai' => 'بتوقيت دبي', 'Asia/Kuwait' => 'بتوقيت الكويت',
        'Asia/Qatar' => 'بتوقيت الدوحة', 'Asia/Bahrain' => 'بتوقيت المنامة', 'Asia/Muscat' => 'بتوقيت مسقط', 'Asia/Amman' => 'بتوقيت عمّان',
    ],
];
