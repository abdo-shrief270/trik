<?php

declare(strict_types=1);

// The contacts export email (E13), in the language of the person who asked.
return [
    'export' => [
        'subject' => ':workspace · ملف العملاء جاهز',
        'title' => 'ملف العملاء جاهز',
        'line' => 'الملف اللي طلبته جاهز للتحميل.',
        'file' => 'الملف',
        'name' => 'عملاء :workspace، ملف CSV',
        'rows' => 'العدد',
        'customers' => '{1} عميل واحد|{2} عميلين|[3,10] :count عملاء|[0,*] :count عميل',
        'asked' => 'وقت الطلب',
        'until' => 'جاهز لحد',
        'action' => 'حمّل الملف',
        'safe' => 'لازم تدخل بحسابك علشان تحمّله. الملف فيه بيانات العملاء: احفظه في مكان آمن.',
        'why' => 'وصلك الإيميل ده علشان طلبت الملف ده من مساحة عمل :workspace.',
        'all' => 'الملفات',
    ],
];
