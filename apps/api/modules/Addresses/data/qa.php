<?php

declare(strict_types=1);

/*
 * Qatar's 8 municipalities (ISO 3166-2:QA, with the country prefix: "QA-DA") and their main areas (#296). Same format
 * and rules as data/sa.php. Qatari addresses are often written as zone, street and building numbers (the blue plate).
 *
 * Coverage (version 2026.12.1): every municipality and the best-known areas of Doha, Al Rayyan and Al Wakrah.
 */
return [
    'country' => 'QA',
    'version' => '2026.12.1',
    'regions' => [
        ['QA-DA', 'الدوحة', 'Doha', ['doha', 'ad dawhah', 'الدوحه']],
        ['QA-RA', 'الريان', 'Al Rayyan', ['rayyan', 'al rayyan', 'al rayan']],
        ['QA-WA', 'الوكرة', 'Al Wakrah', ['wakrah', 'al wakra', 'الوكره']],
        ['QA-KH', 'الخور والذخيرة', 'Al Khor and Al Thakhira', ['khor', 'al khor', 'thakhira', 'الخور']],
        ['QA-MS', 'الشمال', 'Al Shamal', ['shamal', 'al shamal', 'madinat ash shamal']],
        ['QA-US', 'أم صلال', 'Umm Salal', ['umm salal', 'ام صلال']],
        ['QA-ZA', 'الضعاين', 'Al Daayen', ['daayen', 'al daayen', 'al daayan']],
        ['QA-SH', 'الشحانية', 'Al Shahaniya', ['shahaniya', 'al shahaniya', 'الشحانيه']],
    ],
    'districts' => [
        ['QA-DA', 'doha', 'city', 'الدوحة', 'Doha', ['doha', 'الدوحه']],
        ['QA-DA', 'west-bay', 'area', 'الخليج الغربي', 'West Bay', ['west bay', 'dafna', 'الدفنه']],
        ['QA-DA', 'the-pearl', 'area', 'اللؤلؤة', 'The Pearl', ['pearl', 'the pearl', 'اللؤلؤه']],
        ['QA-DA', 'msheireb', 'area', 'مشيرب', 'Msheireb', ['msheireb', 'mushayrib']],
        ['QA-DA', 'al-sadd', 'area', 'السد', 'Al Sadd', ['sadd', 'al sadd']],
        ['QA-DA', 'bin-mahmoud', 'area', 'فريج بن محمود', 'Fereej Bin Mahmoud', ['bin mahmoud', 'fereej bin mahmoud']],
        ['QA-DA', 'al-hilal', 'area', 'الهلال', 'Al Hilal', ['hilal', 'al hilal']],
        ['QA-DA', 'old-airport', 'area', 'المطار القديم', 'Old Airport', ['old airport', 'matar qadeem']],
        ['QA-DA', 'al-waab', 'area', 'الوعب', 'Al Waab', ['waab', 'al waab']],
        ['QA-DA', 'madinat-khalifa', 'area', 'مدينة خليفة', 'Madinat Khalifa', ['madinat khalifa', 'khalifa city']],
        ['QA-RA', 'al-rayyan', 'city', 'الريان', 'Al Rayyan', ['rayyan', 'al rayyan']],
        ['QA-RA', 'education-city', 'area', 'المدينة التعليمية', 'Education City', ['education city']],
        ['QA-RA', 'al-gharrafa', 'area', 'الغرافة', 'Al Gharrafa', ['gharrafa', 'al gharafa', 'الغرافه']],
        ['QA-RA', 'muaither', 'area', 'معيذر', 'Muaither', ['muaither', 'muaither']],
        ['QA-RA', 'aspire-zone', 'area', 'أسباير', 'Aspire Zone', ['aspire', 'aspire zone', 'baaya']],
        ['QA-RA', 'industrial-area', 'area', 'المنطقة الصناعية', 'Industrial Area', ['industrial area', 'sanaiya']],
        ['QA-WA', 'al-wakrah', 'city', 'الوكرة', 'Al Wakrah', ['wakrah', 'al wakra']],
        ['QA-WA', 'mesaieed', 'city', 'مسيعيد', 'Mesaieed', ['mesaieed', 'mesaieed city', 'umm said']],
        ['QA-WA', 'al-wukair', 'area', 'الوكير', 'Al Wukair', ['wukair', 'al wukair']],
        ['QA-KH', 'al-khor', 'city', 'الخور', 'Al Khor', ['khor', 'al khor']],
        ['QA-KH', 'ras-laffan', 'area', 'راس لفان', 'Ras Laffan', ['ras laffan']],
        ['QA-MS', 'madinat-ash-shamal', 'city', 'مدينة الشمال', 'Madinat ash Shamal', ['madinat ash shamal', 'shamal city']],
        ['QA-US', 'umm-salal-mohammed', 'city', 'أم صلال محمد', 'Umm Salal Mohammed', ['umm salal mohammed']],
        ['QA-US', 'umm-salal-ali', 'city', 'أم صلال علي', 'Umm Salal Ali', ['umm salal ali']],
        ['QA-ZA', 'al-daayen', 'area', 'الضعاين', 'Al Daayen', ['daayen']],
        ['QA-ZA', 'simaisma', 'area', 'سميسمة', 'Simaisma', ['simaisma', 'سميسمه']],
        // Lusail is in Al Daayen municipality, not Doha
        ['QA-ZA', 'lusail', 'city', 'لوسيل', 'Lusail', ['lusail', 'losail']],
        ['QA-SH', 'al-shahaniya', 'city', 'الشحانية', 'Al Shahaniya', ['shahaniya']],
        ['QA-SH', 'dukhan', 'city', 'دخان', 'Dukhan', ['dukhan']],
    ],
];
