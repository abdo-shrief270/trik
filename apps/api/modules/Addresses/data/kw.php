<?php

declare(strict_types=1);

/*
 * Kuwait's 6 governorates (ISO 3166-2:KW, with the country prefix: "KW-HA") and their main areas (#296). Same format
 * and rules as data/sa.php. Kuwaiti addresses are written by area, block (قطعة), street and house (منزل).
 *
 * Coverage (version 2026.12.1): every governorate and its best-known residential and commercial areas.
 */
return [
    'country' => 'KW',
    'version' => '2026.12.1',
    'regions' => [
        ['KW-KU', 'محافظة العاصمة', 'Al Asimah (Capital)', ['capital', 'asimah', 'al asimah', 'العاصمه', 'العاصمة']],
        ['KW-HA', 'محافظة حولي', 'Hawalli', ['hawalli', 'hawally', 'حولي']],
        ['KW-FA', 'محافظة الفروانية', 'Al Farwaniyah', ['farwaniya', 'farwaniyah', 'الفروانيه', 'الفروانية']],
        ['KW-AH', 'محافظة الأحمدي', 'Al Ahmadi', ['ahmadi', 'al ahmadi', 'الاحمدي']],
        ['KW-JA', 'محافظة الجهراء', 'Al Jahra', ['jahra', 'al jahra', 'الجهراء']],
        ['KW-MU', 'محافظة مبارك الكبير', 'Mubarak Al-Kabeer', ['mubarak al kabeer', 'mubarak alkabeer', 'مبارك الكبير']],
    ],
    'districts' => [
        ['KW-KU', 'kuwait-city', 'city', 'مدينة الكويت', 'Kuwait City', ['kuwait city', 'madinat al kuwait', 'الكويت']],
        ['KW-KU', 'sharq', 'area', 'شرق', 'Sharq', ['sharq', 'shark']],
        ['KW-KU', 'dasman', 'area', 'دسمان', 'Dasman', ['dasman']],
        ['KW-KU', 'shuwaikh', 'area', 'الشويخ', 'Shuwaikh', ['shuwaikh', 'shuwaik', 'الشويخ']],
        ['KW-KU', 'kaifan', 'area', 'كيفان', 'Kaifan', ['kaifan', 'kaifaan']],
        ['KW-KU', 'qadsiya', 'area', 'القادسية', 'Qadsiya', ['qadsiya', 'qadisiya', 'القادسيه']],
        ['KW-KU', 'sulaibikhat', 'area', 'الصليبيخات', 'Sulaibikhat', ['sulaibikhat']],
        ['KW-HA', 'hawalli', 'area', 'حولي', 'Hawalli', ['hawalli', 'hawally']],
        ['KW-HA', 'salmiya', 'area', 'السالمية', 'Salmiya', ['salmiya', 'salmiyah', 'السالميه']],
        ['KW-HA', 'jabriya', 'area', 'الجابرية', 'Jabriya', ['jabriya', 'jabriyah', 'الجابريه']],
        ['KW-HA', 'rumaithiya', 'area', 'الرميثية', 'Rumaithiya', ['rumaithiya', 'rumaithiyah', 'الرميثيه']],
        ['KW-HA', 'salwa', 'area', 'سلوى', 'Salwa', ['salwa', 'سلوي']],
        ['KW-HA', 'mishref', 'area', 'مشرف', 'Mishref', ['mishref', 'mishrif']],
        ['KW-HA', 'bayan', 'area', 'بيان', 'Bayan', ['bayan']],
        ['KW-FA', 'farwaniya', 'area', 'الفروانية', 'Farwaniya', ['farwaniya', 'farwaniyah']],
        ['KW-FA', 'khaitan', 'area', 'خيطان', 'Khaitan', ['khaitan', 'kheitan']],
        ['KW-FA', 'jleeb', 'area', 'جليب الشيوخ', 'Jleeb Al-Shuyoukh', ['jleeb', 'jleeb al shuyoukh', 'جليب']],
        ['KW-FA', 'ardiya', 'area', 'العارضية', 'Ardiya', ['ardiya', 'ardiyah', 'العارضيه']],
        ['KW-FA', 'abdullah-al-mubarak', 'area', 'عبدالله المبارك', 'Abdullah Al-Mubarak', ['abdullah al mubarak', 'west jleeb']],
        ['KW-AH', 'ahmadi', 'area', 'الأحمدي', 'Ahmadi', ['ahmadi', 'al ahmadi', 'الاحمدي']],
        ['KW-AH', 'fahaheel', 'area', 'الفحيحيل', 'Fahaheel', ['fahaheel', 'fahahil', 'الفحيحيل']],
        ['KW-AH', 'mangaf', 'area', 'المنقف', 'Mangaf', ['mangaf', 'manqaf']],
        ['KW-AH', 'fintas', 'area', 'الفنطاس', 'Fintas', ['fintas', 'fintass']],
        ['KW-AH', 'sabah-al-ahmad', 'city', 'مدينة صباح الأحمد', 'Sabah Al-Ahmad City', ['sabah al ahmad', 'صباح الاحمد']],
        ['KW-JA', 'jahra', 'city', 'الجهراء', 'Jahra', ['jahra', 'al jahra']],
        ['KW-JA', 'saad-al-abdullah', 'city', 'مدينة سعد العبدالله', 'Saad Al-Abdullah City', ['saad al abdullah', 'سعد العبدالله']],
        ['KW-JA', 'sulaibiya', 'area', 'الصليبية', 'Sulaibiya', ['sulaibiya', 'sulaibiyah', 'الصليبيه']],
        ['KW-MU', 'mubarak-al-kabeer', 'area', 'مبارك الكبير', 'Mubarak Al-Kabeer', ['mubarak al kabeer']],
        ['KW-MU', 'qurain', 'area', 'القرين', 'Qurain', ['qurain', 'grain']],
        ['KW-MU', 'adan', 'area', 'العدان', 'Adan', ['adan', 'al adan']],
        ['KW-MU', 'sabah-al-salem', 'area', 'صباح السالم', 'Sabah Al-Salem', ['sabah al salem', 'sabah alsalem']],
        ['KW-MU', 'messila', 'area', 'المسيلة', 'Messila', ['messila', 'masayel', 'المسيله']],
    ],
];
