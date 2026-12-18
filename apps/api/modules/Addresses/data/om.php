<?php

declare(strict_types=1);

/*
 * Oman's 11 governorates (ISO 3166-2:OM, with the country prefix: "OM-MA") and their main wilayats and areas (#296).
 * Same format and rules as data/sa.php.
 *
 * Coverage (version 2026.12.1): every governorate's main towns and the best-known areas of Muscat.
 */
return [
    'country' => 'OM',
    'version' => '2026.12.1',
    'regions' => [
        ['OM-MA', 'محافظة مسقط', 'Muscat', ['muscat', 'masqat', 'مسقط']],
        ['OM-ZU', 'محافظة ظفار', 'Dhofar', ['dhofar', 'dhufar', 'ظفار']],
        ['OM-MU', 'محافظة مسندم', 'Musandam', ['musandam', 'مسندم']],
        ['OM-BU', 'محافظة البريمي', 'Al Buraimi', ['buraimi', 'al buraimi', 'البريمي']],
        ['OM-DA', 'محافظة الداخلية', 'Ad Dakhiliyah', ['dakhiliyah', 'dakhiliya', 'الداخليه', 'الداخلية']],
        ['OM-BS', 'محافظة شمال الباطنة', 'North Al Batinah', ['north batinah', 'north al batinah', 'شمال الباطنه']],
        ['OM-BJ', 'محافظة جنوب الباطنة', 'South Al Batinah', ['south batinah', 'south al batinah', 'جنوب الباطنه']],
        ['OM-SS', 'محافظة شمال الشرقية', 'North Ash Sharqiyah', ['north sharqiyah', 'north ash sharqiyah', 'شمال الشرقيه']],
        ['OM-SJ', 'محافظة جنوب الشرقية', 'South Ash Sharqiyah', ['south sharqiyah', 'south ash sharqiyah', 'جنوب الشرقيه']],
        ['OM-ZA', 'محافظة الظاهرة', 'Ad Dhahirah', ['dhahirah', 'dhahira', 'الظاهره', 'الظاهرة']],
        ['OM-WU', 'محافظة الوسطى', 'Al Wusta', ['wusta', 'al wusta', 'الوسطي', 'الوسطى']],
    ],
    'districts' => [
        ['OM-MA', 'muscat', 'city', 'مسقط', 'Muscat', ['muscat', 'old muscat']],
        ['OM-MA', 'muttrah', 'city', 'مطرح', 'Muttrah', ['muttrah', 'matrah']],
        ['OM-MA', 'bawshar', 'city', 'بوشر', 'Bawshar', ['bawshar', 'bausher', 'boshar']],
        ['OM-MA', 'seeb', 'city', 'السيب', 'Seeb', ['seeb', 'as seeb', 'al seeb']],
        ['OM-MA', 'al-amerat', 'city', 'العامرات', 'Al Amerat', ['amerat', 'al amerat', 'amrat']],
        ['OM-MA', 'qurayyat', 'city', 'قريات', 'Qurayyat', ['qurayyat', 'quriyat']],
        ['OM-MA', 'al-khuwair', 'area', 'الخوير', 'Al Khuwair', ['khuwair', 'al khuwair', 'khuwayr']],
        ['OM-MA', 'qurum', 'area', 'القرم', 'Qurum', ['qurum', 'al qurum']],
        ['OM-MA', 'ruwi', 'area', 'روي', 'Ruwi', ['ruwi']],
        ['OM-MA', 'al-ghubrah', 'area', 'الغبرة', 'Al Ghubrah', ['ghubrah', 'al ghubra', 'الغبره']],
        ['OM-MA', 'al-mawaleh', 'area', 'الموالح', 'Al Mawaleh', ['mawaleh', 'al mawaleh', 'mabelah', 'المعبيله']],
        ['OM-MA', 'al-khoudh', 'area', 'الخوض', 'Al Khoudh', ['khoudh', 'al khoud']],
        ['OM-ZU', 'salalah', 'city', 'صلالة', 'Salalah', ['salalah', 'salala', 'صلاله']],
        ['OM-ZU', 'taqah', 'city', 'طاقة', 'Taqah', ['taqah', 'taqa', 'طاقه']],
        ['OM-ZU', 'mirbat', 'city', 'مرباط', 'Mirbat', ['mirbat', 'merbat']],
        ['OM-MU', 'khasab', 'city', 'خصب', 'Khasab', ['khasab']],
        ['OM-BU', 'al-buraimi', 'city', 'البريمي', 'Al Buraimi', ['buraimi']],
        ['OM-DA', 'nizwa', 'city', 'نزوى', 'Nizwa', ['nizwa', 'nazwa', 'نزوي']],
        ['OM-DA', 'bahla', 'city', 'بهلا', 'Bahla', ['bahla']],
        ['OM-DA', 'samail', 'city', 'سمائل', 'Samail', ['samail', 'sumail']],
        ['OM-BS', 'sohar', 'city', 'صحار', 'Sohar', ['sohar', 'suhar']],
        ['OM-BS', 'saham', 'city', 'صحم', 'Saham', ['saham']],
        ['OM-BS', 'shinas', 'city', 'شناص', 'Shinas', ['shinas']],
        ['OM-BJ', 'rustaq', 'city', 'الرستاق', 'Rustaq', ['rustaq', 'al rustaq']],
        ['OM-BJ', 'barka', 'city', 'بركاء', 'Barka', ['barka', 'barkaa']],
        ['OM-BJ', 'al-musanaah', 'city', 'المصنعة', 'Al Musanaah', ['musanaah', 'al musanna', 'المصنعه']],
        ['OM-SS', 'ibra', 'city', 'إبراء', 'Ibra', ['ibra', 'ابراء']],
        ['OM-SS', 'al-mudhaibi', 'city', 'المضيبي', 'Al Mudhaibi', ['mudhaibi', 'al mudaybi']],
        ['OM-SJ', 'sur', 'city', 'صور', 'Sur', ['sur', 'soor']],
        ['OM-SJ', 'jalan-bani-bu-ali', 'city', 'جعلان بني بو علي', 'Jalan Bani Bu Ali', ['jalan bani bu ali', 'jaalan']],
        ['OM-ZA', 'ibri', 'city', 'عبري', 'Ibri', ['ibri']],
        ['OM-WU', 'haima', 'city', 'هيماء', 'Haima', ['haima', 'haimaa']],
        ['OM-WU', 'duqm', 'city', 'الدقم', 'Duqm', ['duqm', 'al duqm']],
    ],
];
