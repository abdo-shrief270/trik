<?php

declare(strict_types=1);

// The "webhook switched off" email (E14), in the language of the person receiving it.
return [
    'webhook' => [
        'subject' => ':workspace · وقفنا Webhook بيفشل',
        'title' => 'وقفنا Webhook بيفشل',
        'line' => 'في webhook بتاع :workspace فشل كل مرة لأكتر من :days أيام، فوقفنا الإرسال ليه. مفيش حاجة تانية في تريك اتأثرت.',
        'address' => 'بيبعت لـ',
        'failed' => 'فشل',
        'in_a_row' => '{1} مرة واحدة|{2} مرتين ورا بعض|[3,10] :count مرات ورا بعض|[11,*] :count مرة ورا بعض',
        'since' => 'أول فشل',
        'answer' => 'آخر رد',
        'no_answer' => 'مفيش رد',
        'missed' => 'أحداث ما وصلتش',
        'kept' => ':count، محفوظة :days يوم',
        'next' => 'صلّح العنوان أو السيرفر، شغّل الـ webhook تاني، وبعدها أعد إرسال الأحداث اللي فاتت من سجل الإرسال.',
        'action' => 'افتح إعدادات المطورين',
        'why' => 'وصلك الإيميل ده علشان إنت مالك مساحة عمل :workspace وعندها webhook.',
        'settings' => 'إعدادات المطورين',
    ],
];
