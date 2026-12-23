<?php

declare(strict_types=1);

// The message budget alert (E10), in the language of the person receiving it.
return [
    'scopes' => [
        'total' => 'ميزانية الرسايل', 'marketing' => 'حد الرسايل التسويقية', 'utility' => 'حد رسايل الخدمة (utility)',
        'authentication' => 'حد رسايل التحقق', 'service' => 'حد رسايل الردود',
    ],
    'categories' => [
        'marketing' => 'رسايل تسويقية', 'utility' => 'رسايل خدمة (utility)', 'authentication' => 'رسايل تحقق', 'service' => 'رسايل الردود',
    ],
    'subject' => ['part' => ':workspace · صرفت :percent% من :budget الشهرية', 'full' => ':workspace · خلصت :budget الشهرية'],
    'title' => ['part' => 'صرفت :percent% من :budget', 'full' => 'خلصت :budget'],
    'line' => ':workspace صرفت :spent من :limit (:budget) في :month، يعني حوالي :egp، تقدير.',
    'this_month' => 'الشهر ده',
    'left' => '{0} النهارده آخر يوم في الشهر.|{1} فاضل يوم واحد على آخر الشهر.|{2} فاضل يومين على آخر الشهر.|[3,10] فاضل :count أيام على آخر الشهر.|[11,*] فاضل :count يوم على آخر الشهر.',
    'spent' => 'اتصرف **:spent**',
    'of' => 'من :limit الشهر ده',
    'total' => 'المصروف الشهر ده',
    'stop' => [
        'part' => 'عند 100% الحملات التسويقية الجديدة مش هتبدأ، علشان الإيقاف التلقائي شغال. تأكيد الأوردرات عمره ما بيقف.',
        'full' => 'الحملات التسويقية الجديدة مش هتبدأ لحد الشهر الجاي أو لحد ما تزود الميزانية، علشان الإيقاف التلقائي شغال. تأكيد الأوردرات عمره ما بيقف.',
    ],
    'action' => 'افتح تكلفة الرسايل',
    'estimate' => 'التكلفة بالجنيه تقديرية. Meta بتحاسب على الرسايل بالدولار.',
    'why' => 'وصلك الإيميل ده علشان تنبيهات ميزانية :workspace بتتبعت للمالك والمديرين عند 50% و80% و100%.',
    'settings' => 'إعدادات تكلفة الرسايل',
];
