<?php

declare(strict_types=1);

namespace Modules\Platform\Application\Demo;

/** Made-up names, products and street details for the demo dataset. Nothing here is a real person or business. */
final class DemoData
{
    public const array FIRST_AR = ['أحمد', 'محمد', 'محمود', 'مصطفى', 'عمر', 'يوسف', 'كريم', 'عبدالرحمن', 'حسن', 'طارق', 'مي', 'منى', 'سارة', 'نورهان', 'هدى', 'آية', 'ياسمين', 'دينا', 'رنا', 'فاطمة', 'نهى', 'هبة', 'مروة', 'شيماء', 'سلمى'];

    public const array LAST_AR = ['السيد', 'عبدالله', 'حسين', 'إبراهيم', 'مصطفى', 'الشريف', 'فؤاد', 'سليمان', 'عثمان', 'النجار', 'عبدالعزيز', 'منصور', 'شحاتة', 'الجمال', 'رمضان', 'عيسى', 'خليل', 'البدري'];

    public const array FIRST_EN = ['Ahmed', 'Mohamed', 'Mahmoud', 'Mostafa', 'Omar', 'Youssef', 'Karim', 'Abdelrahman', 'Hassan', 'Tarek', 'Mai', 'Mona', 'Sara', 'Nourhan', 'Hoda', 'Aya', 'Yasmin', 'Dina', 'Rana', 'Fatma', 'Noha', 'Heba', 'Marwa', 'Shaimaa', 'Salma'];

    public const array LAST_EN = ['El-Sayed', 'Abdullah', 'Hussein', 'Ibrahim', 'Mostafa', 'El-Sherif', 'Fouad', 'Soliman', 'Othman', 'El-Naggar', 'Abdelaziz', 'Mansour', 'Shehata', 'El-Gamal', 'Ramadan', 'Eissa', 'Khalil', 'El-Badry'];

    /** Governorate code => weight (where Egyptian online orders come from). */
    public const array GOVERNORATES = ['C' => 28, 'GZ' => 18, 'ALX' => 12, 'KB' => 7, 'SHR' => 6, 'DK' => 5, 'GH' => 5, 'MNF' => 4, 'BH' => 3, 'IS' => 2, 'PTS' => 2, 'AST' => 2, 'MN' => 2, 'FYM' => 2, 'SUZ' => 2];

    public const array STREETS_AR = ['شارع التحرير', 'شارع الهرم', 'شارع الجمهورية', 'شارع فيصل', 'شارع الثورة', 'شارع النصر', 'شارع جمال عبد الناصر', 'شارع مكرم عبيد', 'شارع الجيش', 'شارع 9', 'شارع الميرغني', 'شارع البحر الأعظم', 'طريق الحرية', 'شارع سعد زغلول', 'شارع الأمل'];

    public const array STREETS_EN = ['Tahrir St.', 'El Haram St.', 'El Gomhoureya St.', 'Faisal St.', 'El Thawra St.', 'El Nasr St.', 'Gamal Abdel Nasser St.', 'Makram Ebeid St.', 'El Geish St.', 'Street 9', 'El Merghany St.', 'El Bahr El Azam St.', 'El Horreya Rd.', 'Saad Zaghloul St.', 'El Amal St.'];

    public const array LANDMARKS_AR = ['بجوار مسجد الرحمن', 'أمام صيدلية العزبي', 'خلف مدرسة النيل', 'بجوار محطة المترو', 'أمام كارفور', 'بجوار بنك مصر', 'قرب كوبري المشاة'];

    public const array LANDMARKS_EN = ['next to El Rahman Mosque', 'in front of El Ezaby Pharmacy', 'behind Nile School', 'next to the metro station', 'in front of Carrefour', 'next to Banque Misr', 'near the pedestrian bridge'];

    /** Addresses a customer types in one line: no governorate, no street, nothing a courier can use. */
    public const array VAGUE_AR = ['بجوار المسجد الكبير، الدور التالت', 'عند الكوبري، اسألوا على محل الحلويات', 'العمارة اللي ورا الصيدلية', 'جنب المدرسة، شقة 5', 'اتصلوا بي وأنا أوصفلكم المكان'];

    public const array VAGUE_EN = ['near the big mosque, 3rd floor', 'by the bridge, ask for the sweets shop', 'the building behind the pharmacy', 'next to the school, flat 5', 'call me and I will describe the place'];

    /**
     * Products as [title, variants, price in piastres].
     *
     * @var array<string, list<array{string, list<string>, int}>>
     */
    public const array PRODUCTS = [
        'ar' => [
            ['فستان سهرة ساتان', ['أسود / M', 'أحمر / L', 'أخضر زيتي / S'], 145000],
            ['عباية كريب مطرزة', ['أسود / 54', 'كحلي / 56'], 98000],
            ['طقم كاجوال قطن', ['رمادي / L', 'بيج / M'], 62000],
            ['حجاب شيفون', ['بيج', 'أسود', 'وردي'], 18000],
            ['بلوزة كتان', ['أبيض / M', 'أزرق / S'], 34000],
            ['جاكيت جينز', ['أزرق / M', 'أسود / L'], 75000],
            ['حذاء بكعب', ['ذهبي / 38', 'أسود / 39'], 89000],
            ['شنطة جلد طبيعي', ['بني', 'أسود'], 120000],
            ['جيبة بليسيه', ['كحلي / M', 'نبيتي / S'], 41000],
        ],
        'en' => [
            ['Wireless Earbuds Pro', ['Black', 'White'], 89000],
            ['20,000 mAh Power Bank', ['Black'], 54000],
            ['Smart Watch Series 5', ['Black / 44mm', 'Silver / 40mm'], 215000],
            ['Bluetooth Speaker Mini', ['Blue', 'Red'], 48000],
            ['USB-C Fast Charger 65W', ['White'], 39000],
            ['Mechanical Keyboard', ['Blue switch', 'Red switch'], 125000],
            ['Gaming Mouse 7200 DPI', ['Black'], 42000],
            ['4K HDMI Cable 2m', ['Black'], 9500],
            ['Phone Case (clear)', ['iPhone 15', 'Galaxy S24'], 12000],
        ],
    ];

    public const array COURIERS = ['Bosta', 'Aramex', 'Mylerz'];

    /** What the customer said in chat: [customer line, the team's reply]. */
    public const array CHATS = [
        'ar' => [
            [['السلام عليكم، المقاس المتاح من الفستان الأسود إيه؟', 'وعليكم السلام! متاح S و M و L. تحبي أي مقاس؟'], ['تمام، M من فضلك', 'تم، هنأكد الطلب حالاً وهيوصلك خلال يومين.']],
            [['ممكن أغير العنوان؟', 'أكيد، ابعتيلي العنوان الجديد بالتفصيل.'], ['شارع فيصل، عمارة 12، الدور 3', 'تمام، اتحدّث العنوان. شكراً ليكي!']],
            [['الطلب وصل متأخر ليه؟', 'نعتذر عن التأخير، الشحنة مع المندوب وهتوصل النهارده.'], ['تمام شكراً', 'العفو، أي خدمة.']],
            [['في خصم على الطقم الكاجوال؟', 'في خصم ١٠٪ لو اشتريتي قطعتين.'], ['حلو، هاخد اتنين', 'ممتاز! هنسجل الطلب لحضرتك.']],
            [['عايزة أرجع الجاكيت', 'بإذن الله، ابعتيلي رقم الطلب وسبب الإرجاع.'], ['مش مقاسي، الطلب 1042', 'تم تسجيل طلب الإرجاع وهيتواصل معاك المندوب.']],
        ],
        'en' => [
            [['Hi, is the smart watch in stock in silver?', 'Hello! Yes, silver 40mm is in stock. Want me to place the order?'], ['Yes please, cash on delivery', 'Done. We will confirm it on WhatsApp in a minute.']],
            [['Can I change my delivery address?', 'Of course, send the new address with the street and floor.'], ['Street 9, building 4, 2nd floor, Maadi', 'Updated. Thank you!']],
            [['My order is late, where is it?', 'Sorry for the delay. It is with the courier and arrives today.'], ['Ok thanks', 'You are welcome.']],
            [['Do you have a warranty on the earbuds?', 'Yes, 12 months, handled by us.'], ['Great, I will order two', 'Excellent! We will register your order.']],
            [['I want to return the keyboard', 'Sure, send the order number and the reason.'], ['Order 1042, wrong switch type', 'Return registered, the courier will contact you.']],
        ],
    ];
}
