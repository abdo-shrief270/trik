<?php

declare(strict_types=1);

// A workspace's emails (E3 and the feature notices), in the language of the person receiving them.
return [
    'roles' => [
        'owner' => 'المالك', 'admin' => 'مدير', 'supervisor' => 'مشرف', 'agent' => 'موظف', 'confirmation_agent' => 'موظف تأكيد',
        'marketer' => 'مسوّق', 'read_only' => 'مشاهدة فقط', 'custom' => 'دور مخصص',
    ],
    'invitation' => [
        'subject' => ':workspace · دعوة للانضمام إلى تريك',
        'title' => ['by' => 'دعوة من :inviter لفريق :workspace', 'nobody' => 'اتدعيت لفريق :workspace'],
        'line' => [
            'by' => 'وصلتك دعوة من :inviter تنضم لفريق :workspace على تريك. هتردّوا على رسايل العملاء وتأكدوا الأوردرات مع بعض من مكان واحد.',
            'nobody' => 'اتدعيت تنضم لفريق :workspace على تريك. هتردّوا على رسايل العملاء وتأكدوا الأوردرات مع بعض من مكان واحد.',
        ],
        'for' => 'الدعوة لـ',
        'role' => 'دورك في الفريق',
        'until' => 'الرابط شغال لحد',
        'once' => ':date، ولمرة واحدة',
        'action' => 'انضم للفريق',
        'ignore' => 'لو مش متوقع الدعوة دي، تجاهل الإيميل. مفيش حساب هيتعمل من غير ما تدوس على الزرار.',
        'why' => [
            'by' => 'وصلك الإيميل ده علشان عنوانك اتكتب في دعوة من :inviter لمساحة عمل :workspace على تريك.',
            'nobody' => 'وصلك الإيميل ده علشان عنوانك اتكتب في دعوة من مساحة عمل :workspace على تريك.',
        ],
    ],
    'feature_ready' => [
        'subject' => ':workspace · :feature جاهزة',
        'title' => ':feature: جاهزة دلوقتي',
        'line' => ':feature اتفتحت لـ :workspace زي ما طلبت.',
        'action' => 'افتح تريك',
        'why' => 'وصلك الإيميل ده علشان طلبت نقولك لما :feature تكون جاهزة. بيتبعت مرة واحدة بس.',
    ],
    'upgrade' => [
        'subject' => ':workspace · طلب ترقية الباقة من :asker',
        'title' => 'طلب ترقية من :asker',
        'line' => 'في طلب من :asker لاستخدام :feature في :workspace.',
        'someone' => 'حد من فريقك',
        'feature' => 'الميزة',
        'plan' => 'موجودة في باقة',
        'action' => 'شوف الباقات',
        'why' => 'وصلك الإيميل ده علشان إنت مالك مساحة عمل :workspace على تريك.',
    ],
];
