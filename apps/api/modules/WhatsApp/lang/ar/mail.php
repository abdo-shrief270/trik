<?php

declare(strict_types=1);

// The number health alert (E9), in the language of the person receiving it.
return [
    'number' => [
        'number' => 'الرقم',
        'quality' => 'تقييم الجودة',
        'was' => 'كان :quality، بقى',
        'ratings' => ['green' => 'عالي', 'yellow' => 'متوسط', 'red' => 'منخفض'],
        'used' => 'العملاء في آخر 24 ساعة',
        'limit' => 'حد الرسايل',
        'per_day' => ':limit عميل كل 24 ساعة',
        'name' => 'اسم العرض',
        'changed' => 'اتغيّر',
        'action' => 'افتح صحة الرقم',
        'why' => 'وصلك الإيميل ده علشان إنت مالك مساحة عمل :workspace. تنبيهات أرقام WhatsApp بتتبعت للمالك.',
        'settings' => 'إعدادات WhatsApp',
        'quality_dropped' => [
            'subject' => ':workspace · جودة رقم :number نزلت',
            'title' => 'جودة رقم WhatsApp نزلت',
            'line' => 'WhatsApp نزّل تقييم جودة رقم :number. الرقم لسه شغال وبيبعت عادي، بس لو التقييم نزل تاني WhatsApp ممكن يقيّده.',
            'do' => '**تعمل إيه دلوقتي:** قلل الرسايل التسويقية، وابعت بس للعملاء اللي وافقوا يستقبلوا رسايل.',
        ],
        'tier_limit_near' => [
            'subject' => ':workspace · رقم :number قرب من حد الرسايل',
            'title' => 'رقمك قرب من حد الرسايل',
            'line' => 'رقم :number وصل لـ :used عميل من حده :limit في آخر 24 ساعة.',
            'do' => '**لما يوصل للحد** WhatsApp هيوقف المحادثات الجديدة لحد ما الـ 24 ساعة يعدوا. سيب الحملات الكبيرة لبكرة.',
        ],
        'number_restricted' => [
            'subject' => ':workspace · WhatsApp قيّد رقم :number',
            'title' => 'WhatsApp قيّد رقمك',
            'line' => 'WhatsApp حط قيد على رقم :number. ممكن رسايل ما تتبعتش لحد ما القيد يتشال.',
            'do' => '**تعمل إيه دلوقتي:** افتح صفحة صحة الرقم علشان تعرف السبب، ووقّف الرسايل التسويقية.',
        ],
        'number_flagged' => [
            'subject' => ':workspace · تحذير من WhatsApp على رقم :number',
            'title' => 'تحذير من WhatsApp على رقمك',
            'line' => 'WhatsApp حط تحذير على رقم :number. لو استمر، WhatsApp ممكن يقيّد الرقم.',
            'do' => '**تعمل إيه دلوقتي:** افتح صفحة صحة الرقم علشان تعرف السبب، ووقّف الرسايل التسويقية.',
        ],
        'name_declined' => [
            'subject' => ':workspace · اسم العرض لرقم :number اترفض',
            'title' => 'اسم العرض اترفض',
            'line' => 'WhatsApp رفض اسم العرض لرقم :number.',
            'do' => '**تعمل إيه دلوقتي:** اختار اسم يطابق اسم نشاطك وابعته تاني.',
        ],
    ],
];
