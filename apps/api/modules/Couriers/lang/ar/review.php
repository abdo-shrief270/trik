<?php

declare(strict_types=1);

// The review request after delivery (#114). Western digits only. Buttons: 20 characters at most.
return [
    'ask' => 'أهلاً :name 👋 وصلك طلبك رقم :number؟ يهمنا رأيك، كانت تجربتك معانا إزاي؟',
    'buttons' => [
        'good' => 'ممتازة 😍',
        'okay' => 'كويسة 🙂',
        'bad' => 'مش راضي 😞',
    ],
    'thanks' => [
        'good' => 'شكراً جداً على رأيك 🙏 مبسوطين إنك مبسوط!',
        'okay' => 'شكراً على رأيك 🙏 هنحاول نكون أحسن المرة الجاية.',
        'bad' => 'آسفين جداً إن التجربة ما كانتش زي ما تستاهل 🙏 حد من فريقنا هيتواصل معاك حالاً يحل المشكلة.',
    ],
    'link' => 'ولو حابب تكتب تقييمك: :link',
];
