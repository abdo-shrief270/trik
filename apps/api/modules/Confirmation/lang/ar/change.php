<?php

declare(strict_types=1);

// What Trik writes to a customer who asks to change their order (#111). Western digits only. Buttons: 20 characters at most.
return [
    'menu' => 'تمام 👍 تحب تعدّل إيه في طلبك رقم :number؟',
    'buttons' => [
        'change_address' => 'العنوان',
        'change_items' => 'المنتجات أو الكمية',
        'change_other' => 'حاجة تانية',
        'confirm' => 'تأكيد',
        'change' => 'تعديل',
        'cancel' => 'إلغاء',
    ],
    'ask_items' => 'اكتبلنا التعديل اللي تحبه (المنتج، المقاس، اللون، أو الكمية) وحد من فريقنا هيراجعه ويأكدلك.',
    'ask_other' => 'اكتبلنا التعديل اللي تحبه (مثلاً ميعاد التوصيل) وحد من فريقنا هيراجعه ويأكدلك.',
    'received' => 'وصلنا طلب التعديل 🙏 حد من فريقنا هيراجعه ويرد عليك.',
    'address_updated' => 'سجلنا العنوان الجديد ✅ :line'."\n".'نأكد الطلب رقم :number (:amount)؟',
    'updated' => 'عدّلنا طلبك رقم :number ✅'."\n".':items'."\n".'الإجمالي عند الاستلام: :amount',
    'confirm_question' => 'نأكد الطلب؟',
];
