<?php

declare(strict_types=1);

/*
 * Bahrain's 4 governorates (ISO 3166-2:BH, with the country prefix: "BH-13") and their main cities and areas (#296).
 * Same format and rules as data/sa.php. Bahraini addresses are written as building (مبنى), road (طريق) and block (مجمع).
 *
 * Coverage (version 2026.12.1): every governorate and its main towns and areas.
 */
return [
    'country' => 'BH',
    'version' => '2026.12.1',
    'regions' => [
        ['BH-13', 'محافظة العاصمة', 'Capital Governorate', ['capital', 'manama governorate', 'العاصمه', 'العاصمة']],
        ['BH-14', 'المحافظة الجنوبية', 'Southern Governorate', ['southern', 'southern governorate', 'الجنوبيه', 'الجنوبية']],
        ['BH-15', 'محافظة المحرق', 'Muharraq Governorate', ['muharraq', 'muharraq governorate', 'المحرق']],
        ['BH-17', 'المحافظة الشمالية', 'Northern Governorate', ['northern', 'northern governorate', 'الشماليه', 'الشمالية']],
    ],
    'districts' => [
        ['BH-13', 'manama', 'city', 'المنامة', 'Manama', ['manama', 'al manamah', 'المنامه']],
        ['BH-13', 'seef', 'area', 'السيف', 'Seef', ['seef', 'al seef']],
        ['BH-13', 'juffair', 'area', 'الجفير', 'Juffair', ['juffair', 'jufair']],
        ['BH-13', 'adliya', 'area', 'العدلية', 'Adliya', ['adliya', 'adliyah', 'العدليه']],
        ['BH-13', 'gudaibiya', 'area', 'القضيبية', 'Gudaibiya', ['gudaibiya', 'qudaibiya', 'القضيبيه']],
        ['BH-13', 'sanabis', 'area', 'السنابس', 'Sanabis', ['sanabis']],
        ['BH-13', 'tubli', 'area', 'توبلي', 'Tubli', ['tubli']],
        ['BH-14', 'riffa', 'city', 'الرفاع', 'Riffa', ['riffa', 'rifa', 'east riffa', 'west riffa']],
        ['BH-14', 'isa-town', 'city', 'مدينة عيسى', 'Isa Town', ['isa town', 'madinat isa']],
        ['BH-14', 'awali', 'city', 'عوالي', 'Awali', ['awali']],
        ['BH-14', 'zallaq', 'area', 'الزلاق', 'Zallaq', ['zallaq', 'zallaq']],
        ['BH-14', 'askar', 'area', 'عسكر', 'Askar', ['askar']],
        ['BH-15', 'muharraq', 'city', 'المحرق', 'Muharraq', ['muharraq', 'al muharraq']],
        ['BH-15', 'busaiteen', 'area', 'البسيتين', 'Busaiteen', ['busaiteen', 'busaiten']],
        ['BH-15', 'hidd', 'city', 'الحد', 'Hidd', ['hidd', 'al hidd']],
        ['BH-15', 'amwaj', 'area', 'جزر أمواج', 'Amwaj Islands', ['amwaj', 'amwaj islands']],
        ['BH-15', 'arad', 'area', 'عراد', 'Arad', ['arad']],
        ['BH-15', 'diyar', 'area', 'ديار المحرق', 'Diyar Al Muharraq', ['diyar', 'diyar al muharraq']],
        ['BH-17', 'hamad-town', 'city', 'مدينة حمد', 'Hamad Town', ['hamad town', 'madinat hamad']],
        ['BH-17', 'budaiya', 'area', 'البديع', 'Budaiya', ['budaiya', 'budaiyah']],
        ['BH-17', 'saar', 'area', 'سار', 'Saar', ['saar']],
        ['BH-17', 'janabiyah', 'area', 'الجنبية', 'Janabiyah', ['janabiyah', 'janabiya', 'الجنبيه']],
        ['BH-17', 'aali', 'area', 'عالي', 'A\'ali', ['aali', 'aali village']],
        ['BH-17', 'salmabad', 'area', 'سلماباد', 'Salmabad', ['salmabad']],
        ['BH-17', 'madinat-salman', 'city', 'مدينة سلمان', 'Salman City', ['salman city', 'madinat salman']],
    ],
];
