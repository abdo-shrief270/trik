<?php

declare(strict_types=1);

/*
 * Saudi Arabia's 13 regions (ISO 3166-2:SA, written with the country prefix: "SA-01") and their main cities and
 * districts (#296). Reference data, the same for every workspace, copied into `addresses_districts` by a migration
 * (GulfSeed) and read in memory by `GulfPlaces`. Codes are "<region>.<slug>" and never change once shipped.
 *
 * Coverage (version 2026.12.1): every region's capital and its main cities; Riyadh, Jeddah, Makkah, Madinah and
 * Dammam/Khobar with their best-known districts. Not yet: villages, every district of every city, national address
 * (short address) codes. Change the data → bump the version and add a migration that calls GulfSeed::sync().
 */
return [
    'country' => 'SA',
    'version' => '2026.12.1',
    'regions' => [
        ['SA-01', 'منطقة الرياض', 'Riyadh', ['riyadh', 'الرياض', 'riyad']],
        ['SA-02', 'منطقة مكة المكرمة', 'Makkah', ['makkah', 'mecca', 'مكه', 'مكة']],
        ['SA-03', 'منطقة المدينة المنورة', 'Madinah', ['madinah', 'medina', 'المدينه', 'المدينة']],
        ['SA-04', 'المنطقة الشرقية', 'Eastern Province', ['eastern province', 'sharqiya', 'الشرقيه']],
        ['SA-05', 'منطقة القصيم', 'Al-Qassim', ['qassim', 'qaseem', 'القصيم']],
        ['SA-06', 'منطقة حائل', 'Ha\'il', ['hail', 'حائل']],
        ['SA-07', 'منطقة تبوك', 'Tabuk', ['tabuk', 'tabouk', 'تبوك']],
        ['SA-08', 'منطقة الحدود الشمالية', 'Northern Borders', ['northern borders', 'الحدود الشماليه']],
        ['SA-09', 'منطقة جازان', 'Jazan', ['jazan', 'jizan', 'gizan', 'جيزان', 'جازان']],
        ['SA-10', 'منطقة نجران', 'Najran', ['najran', 'نجران']],
        ['SA-11', 'منطقة الباحة', 'Al-Bahah', ['bahah', 'baha', 'الباحه']],
        ['SA-12', 'منطقة الجوف', 'Al-Jawf', ['jawf', 'jouf', 'الجوف']],
        ['SA-14', 'منطقة عسير', 'Asir', ['asir', 'aseer', 'عسير']],
    ],
    'districts' => [
        // Riyadh
        ['SA-01', 'riyadh', 'city', 'الرياض', 'Riyadh', ['riyadh', 'riyad', 'el riyadh']],
        ['SA-01', 'olaya', 'district', 'العليا', 'Al Olaya', ['olaya', 'olaia', 'العليه']],
        ['SA-01', 'malqa', 'district', 'الملقا', 'Al Malqa', ['malqa', 'malga', 'الملقى']],
        ['SA-01', 'sulaimaniyah', 'district', 'السليمانية', 'As Sulimaniyah', ['sulaimaniyah', 'sulaymaniyah', 'السليمانيه']],
        ['SA-01', 'naseem', 'district', 'النسيم', 'An Naseem', ['naseem', 'nasim']],
        ['SA-01', 'yasmin', 'district', 'الياسمين', 'Al Yasmin', ['yasmin', 'yasmeen']],
        ['SA-01', 'kharj', 'city', 'الخرج', 'Al Kharj', ['kharj', 'al kharj']],
        ['SA-01', 'diriyah', 'city', 'الدرعية', 'Diriyah', ['diriyah', 'dir3iya', 'الدرعيه']],
        ['SA-01', 'majmaah', 'city', 'المجمعة', 'Al Majmaah', ['majmaah', 'المجمعه']],
        // Makkah
        ['SA-02', 'jeddah', 'city', 'جدة', 'Jeddah', ['jeddah', 'jidda', 'jedda', 'جده']],
        ['SA-02', 'jeddah-rawdah', 'district', 'الروضة (جدة)', 'Ar Rawdah, Jeddah', ['rawdah', 'rawda', 'الروضه']],
        ['SA-02', 'jeddah-salamah', 'district', 'السلامة', 'As Salamah', ['salamah', 'salama', 'السلامه']],
        ['SA-02', 'jeddah-hamra', 'district', 'الحمراء', 'Al Hamra', ['hamra', 'al hamraa']],
        ['SA-02', 'jeddah-shati', 'district', 'الشاطئ', 'Ash Shati', ['shati', 'shatee', 'الشاطي']],
        ['SA-02', 'makkah', 'city', 'مكة المكرمة', 'Makkah', ['makkah', 'mecca', 'makka', 'مكه']],
        ['SA-02', 'taif', 'city', 'الطائف', 'Taif', ['taif', 'taef', 'الطايف']],
        ['SA-02', 'rabigh', 'city', 'رابغ', 'Rabigh', ['rabigh', 'rabegh']],
        ['SA-02', 'qunfudhah', 'city', 'القنفذة', 'Al Qunfudhah', ['qunfudhah', 'qunfudah', 'القنفذه']],
        // Madinah
        ['SA-03', 'madinah', 'city', 'المدينة المنورة', 'Madinah', ['madinah', 'medina', 'al madinah', 'المدينه المنوره']],
        ['SA-03', 'yanbu', 'city', 'ينبع', 'Yanbu', ['yanbu', 'yanbo', 'yanbou']],
        ['SA-03', 'ula', 'city', 'العلا', 'AlUla', ['ula', 'alula', 'al ula']],
        // Eastern Province
        ['SA-04', 'dammam', 'city', 'الدمام', 'Dammam', ['dammam', 'damam', 'el dammam']],
        ['SA-04', 'khobar', 'city', 'الخبر', 'Al Khobar', ['khobar', 'al khobar', 'khubar']],
        ['SA-04', 'dhahran', 'city', 'الظهران', 'Dhahran', ['dhahran', 'dahran', 'الظهران']],
        ['SA-04', 'ahsa', 'city', 'الأحساء', 'Al Ahsa', ['ahsa', 'al ahsa', 'hasa', 'hofuf', 'الهفوف', 'الاحساء']],
        ['SA-04', 'jubail', 'city', 'الجبيل', 'Jubail', ['jubail', 'jubayl']],
        ['SA-04', 'qatif', 'city', 'القطيف', 'Qatif', ['qatif', 'katif']],
        ['SA-04', 'hafar-al-batin', 'city', 'حفر الباطن', 'Hafar Al-Batin', ['hafar al batin', 'hafr albatin']],
        // the other regions: their capitals and main cities
        ['SA-05', 'buraydah', 'city', 'بريدة', 'Buraydah', ['buraydah', 'buraidah', 'breda', 'بريده']],
        ['SA-05', 'unaizah', 'city', 'عنيزة', 'Unaizah', ['unaizah', 'onaizah', 'عنيزه']],
        ['SA-06', 'hail', 'city', 'حائل', 'Ha\'il', ['hail', 'hayel']],
        ['SA-07', 'tabuk', 'city', 'تبوك', 'Tabuk', ['tabuk', 'tabouk']],
        ['SA-07', 'neom', 'area', 'نيوم', 'NEOM', ['neom']],
        ['SA-08', 'arar', 'city', 'عرعر', 'Arar', ['arar']],
        ['SA-09', 'jazan', 'city', 'جازان', 'Jazan', ['jazan', 'jizan', 'gizan', 'جيزان']],
        ['SA-10', 'najran', 'city', 'نجران', 'Najran', ['najran']],
        ['SA-11', 'bahah', 'city', 'الباحة', 'Al Bahah', ['bahah', 'baha', 'الباحه']],
        ['SA-12', 'sakaka', 'city', 'سكاكا', 'Sakaka', ['sakaka', 'skaka']],
        ['SA-14', 'abha', 'city', 'أبها', 'Abha', ['abha', 'ابها']],
        ['SA-14', 'khamis-mushait', 'city', 'خميس مشيط', 'Khamis Mushait', ['khamis mushait', 'khamis mushayt', 'خميس']],
    ],
];
