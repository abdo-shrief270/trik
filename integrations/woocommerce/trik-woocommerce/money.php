<?php
/** A price as Trik's store API takes it: an integer in the currency's minor unit (piastres, halalas; fils of a dinar). */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/** 950.50 EGP is 95050, and 12.345 KWD is 12345: dinars and the Omani rial have three decimals. */
function trik_wc_minor(float $amount, string $currency): int
{
    $three = ['KWD', 'BHD', 'OMR', 'JOD', 'TND', 'LYD', 'IQD'];

    return (int) round($amount * (in_array(strtoupper($currency), $three, true) ? 1000 : 100));
}
