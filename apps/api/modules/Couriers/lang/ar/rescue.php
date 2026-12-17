<?php

declare(strict_types=1);

// Delivery rescue (#196): after a failed delivery attempt. Button titles: at most 20 characters.
return [
    'ask' => 'أهلاً :name، المندوب ماقدرش يوصل طلبك رقم :number النهارده. تحب نوصله امتى؟ ولو العنوان محتاج تعديل قولنا.',
    'buttons' => [
        'tomorrow' => 'بكرة',
        'later' => 'يوم تاني',
        'address' => 'تعديل العنوان',
    ],
    'pick_day' => 'اختار اليوم المناسب للتوصيل:',
    'ask_address' => 'ابعتلنا العنوان الصحيح لطلب رقم :number بالتفصيل (المحافظة، المنطقة، الشارع، رقم العمارة، الدور والشقة) أو ابعت اللوكيشن.',
    'rescheduled' => 'تمام، بلغنا شركة الشحن والمندوب هيجيلك يوم :day.',
    'address_updated' => 'تمام، حدّثنا العنوان وبلغنا شركة الشحن. المندوب هيتواصل معاك.',
];
