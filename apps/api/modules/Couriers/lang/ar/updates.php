<?php

declare(strict_types=1);

// Delivery updates to customers (#113), inside the 24-hour window. Western digits only.
return [
    'picked_up' => 'أهلاً :name 👋 طلبك رقم :number اتشحن وهو دلوقتي مع شركة الشحن 📦',
    'in_transit' => 'أهلاً :name 👋 طلبك رقم :number في الطريق ليك 🚚',
    'out_for_delivery' => 'أهلاً :name 👋 طلبك رقم :number خرج للتوصيل النهارده 🚚 خلي موبايلك جنبك علشان المندوب يكلمك.',
    'failed_attempt' => 'أهلاً :name، المندوب ما قدرش يوصلك النهارده بطلبك رقم :number. هنحاول تاني قريب، ولو في تعديل في العنوان أو الميعاد ابعتلنا هنا.',
    'delivered' => 'أهلاً :name 👋 طلبك رقم :number اتسلّم ✅ شكراً إنك اخترتنا!',
    'returned' => 'أهلاً :name، طلبك رقم :number رجع لنا. لو حابب نبعته تاني ابعتلنا هنا.',
    'track' => 'تتبع الشحنة: :link',
];
