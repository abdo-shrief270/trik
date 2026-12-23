<?php

declare(strict_types=1);

// The "orders export is ready" email (E13, like the contacts one), in the language of the person who asked for it.
return [
    'export' => [
        'subject' => ':workspace · ملف الأوردرات جاهز',
        'title' => 'ملف الأوردرات جاهز',
        'line' => 'الملف اللي طلبته جاهز للتحميل.',
        'file' => 'الملف',
        'name' => 'أوردرات :workspace، ملف CSV',
        'rows' => 'العدد',
        'orders' => '{1} أوردر واحد|{2} أوردرين|[3,10] :count أوردرات|[0,*] :count أوردر',
        'asked' => 'وقت الطلب',
        'until' => 'جاهز لحد',
        'action' => 'حمّل الملف',
        'safe' => 'لازم تدخل بحسابك علشان تحمّله. الملف فيه بيانات العملاء: احفظه في مكان آمن.',
        'why' => 'وصلك الإيميل ده علشان طلبت الملف ده من مساحة عمل :workspace.',
        'all' => 'الأوردرات',
    ],
];
