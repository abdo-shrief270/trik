<?php

declare(strict_types=1);

// The digests (E7) and scheduled reports (E8), in the language of the person receiving them.
return [
    'about' => 'حوالي :amount',
    'settings' => 'إيميلات التقارير',
    'digest' => [
        'daily' => [
            'subject' => ':workspace · ملخص يوم :day',
            'title' => 'امبارح في :workspace',
            'line' => 'صباح الخير. ده ملخص يوم :weekday :day.',
            'why' => 'وصلك الإيميل ده علشان الملخص اليومي لـ :workspace بيتبعت لـ :email كل يوم الساعة :time.',
            'stop' => 'وقّف الملخص اليومي',
        ],
        'weekly' => [
            'subject' => ':workspace · ملخص الأسبوع، :range',
            'title' => 'الأسبوع اللي فات في :workspace',
            'line' => 'صباح الخير. ده ملخص الأسبوع من :range.',
            'why' => 'وصلك الإيميل ده علشان الملخص الأسبوعي لـ :workspace بيتبعت لـ :email كل سبت الساعة :time.',
            'stop' => 'وقّف الملخص الأسبوعي',
        ],
        'orders' => 'الأوردرات',
        'conversations' => 'المحادثات',
        'money' => 'الفلوس',
        'new' => 'جديدة',
        'confirmed' => 'اتأكدت',
        'cancelled' => 'اتلغت',
        'waiting' => 'لسه مستنية',
        'unread' => 'مش مقروءة دلوقتي',
        'overdue' => 'متأخرة دلوقتي',
        'revenue' => 'الإيراد المؤكد',
        'costs' => 'تكلفة الرسايل',
        'todo' => 'المطلوب النهارده: :what.',
        'and' => ' و',
        'todo_orders' => '{1} **أوردر واحد** مستني التأكيد|{2} **أوردرين** مستنيين التأكيد|[3,10] **:count أوردرات** مستنية التأكيد|[11,*] **:count أوردر** مستني التأكيد',
        'todo_overdue' => '{1} **محادثة واحدة** متأخرة|{2} **محادثتين** متأخرين|[3,10] **:count محادثات** متأخرة|[11,*] **:count محادثة** متأخرة',
        'action' => 'افتح التقارير',
        'estimate' => 'التكلفة بالجنيه تقديرية. Meta بتحاسب على الرسايل بالدولار.',
    ],
    'report' => [
        'names' => ['dashboard' => 'لوحة المتابعة', 'funnel' => 'مسار الأوردرات', 'agents' => 'أداء الفريق', 'campaigns' => 'نتائج الحملات', 'costs' => 'تكلفة الرسايل'],
        'subject' => ':workspace · :report، :range',
        // inside a sentence
        'in_text' => ['dashboard' => 'لوحة المتابعة', 'funnel' => 'مسار الأوردرات', 'agents' => 'أداء الفريق', 'campaigns' => 'نتائج الحملات', 'costs' => 'تكلفة الرسايل'],
        'title' => ['weekly' => 'تقريرك الأسبوعي: :name', 'monthly' => 'تقريرك الشهري: :name'],
        'line' => 'مرفق تقرير :name من **:range**.',
        'file' => 'مرفق · :size كيلوبايت · بيفتح في Excel',
        'placed' => 'أوردرات اتعملت',
        'confirmed' => 'اتأكدت',
        'shipped' => 'اتشحنت',
        'delivered' => 'اتسلمت',
        'of_placed' => ':share من اللي اتعمل',
        'refused' => 'اترفضت عند الباب',
        'action' => 'افتح التقرير في تريك',
        'when' => ['weekly' => 'كل اتنين الساعة :time', 'monthly' => 'أول كل شهر الساعة :time'],
        'why_by' => 'وصلك الإيميل ده علشان التقرير ده متظبط من :by إنه يتبعتلك :when.',
        'why' => 'وصلك الإيميل ده علشان التقرير ده بتاع :workspace متظبط إنه يتبعتلك :when.',
    ],
];
